<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Shopify\Sync;

use Illuminate\Support\Collection;
use Inventoros\Plugins\Shopify\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Shopify\Kit\Mapping\MappingStore;
use Inventoros\Plugins\Shopify\Kit\Models\Connection;
use Inventoros\Plugins\Shopify\Kit\Models\Mapping;
use Inventoros\Plugins\Shopify\Kit\Models\OutboxEntry;
use Inventoros\Plugins\Shopify\Kit\Models\SyncLog;
use Inventoros\Plugins\Shopify\Kit\Models\SyncRun;
use Inventoros\Plugins\Shopify\Kit\Outbox\Outbox;
use Inventoros\Plugins\Shopify\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\Shopify\Shopify\ClientFactory;
use Inventoros\Plugins\Shopify\Shopify\ShopifyClient;
use Inventoros\Plugins\Shopify\Support\Core;

/**
 * Pushes Inventoros stock to Shopify as absolute "available" quantities.
 *
 * The outbox holds one row per changed item ("p{product id}" or
 * "v{variant id}"), however many times it changed. A push reads the
 * CURRENT quantities (never a stale delta), sends them in batches of 250,
 * and clears the rows it pushed. Absolute values make a retried or
 * duplicated push harmless.
 *
 * Quantity per mapped location:
 *   product, warehouse location   the product's bins in that warehouse
 *   product, "all stock" location the product's total stock
 *   product without any bins      its total, at the primary location only
 *   variant                       its own bins per warehouse on capable cores;
 *                                 primary only on older releases
 *   kit (core 2.7+)               how many its components can make, at the
 *                                 primary or "all stock" location; 0 at
 *                                 every other mapped location, and 0 for a
 *                                 variant of a kit (see KitStock). The
 *                                 zeros that only clear another location
 *                                 go last, and one Shopify refuses (the
 *                                 item is not stocked there) is skipped
 * Reservations reduce availability. Negative stock is pushed as 0.
 */
final class InventoryPush
{
    public const KIND = 'inventory';

    private const BATCH = 250;

    public function __construct(
        private readonly ClientFactory $clients,
        private readonly MappingStore $mappings,
        private readonly Outbox $outbox,
        private readonly Locations $locations,
        private readonly SyncRecorder $recorder,
    ) {}

    public static function subject(string $internalType, int $internalId): string
    {
        return ($internalType === 'variant' ? 'v' : 'p').$internalId;
    }

    /**
     * Queue every mapped item for a full push (initial or manual resync).
     */
    public function queueAll(Connection $connection): int
    {
        $count = 0;

        foreach ($this->mappings->mapped($connection, Catalog::ENTITY) as $mapping) {
            $this->outbox->put($connection, self::KIND, self::subject((string) $mapping->internal_type, (int) $mapping->internal_id));
            $count++;
        }

        return $count;
    }

    /**
     * Push the given outbox rows.
     *
     * @param  Collection<int, OutboxEntry>  $entries
     */
    public function push(Connection $connection, Collection $entries, SyncRun $run): void
    {
        $locations = $this->locations->mapped($connection);
        $primary = $this->locations->primary($connection->id);
        $lines = [];
        $clearing = [];
        $sent = [];

        foreach ($entries as $entry) {
            $rows = $this->quantitiesFor($connection, $entry->subject, $locations, $primary);

            foreach (KitStock::toSend($entry, $rows) as $row) {
                if ($row['clears']) {
                    $clearing[] = $row;
                } else {
                    $lines[] = $row;
                }
            }

            if ($rows === []) {
                $this->recorder->count($run, 'skipped');
            } else {
                $sent[$entry->subject] = array_column($rows, 'quantity', 'location_id');
            }
        }

        $client = $lines === [] && $clearing === [] ? null : $this->clients->make($connection);
        $signature = $entries->map(fn (OutboxEntry $entry) => $entry->id.':'.$entry->coalesced)->sort()->implode(',');

        foreach (array_chunk($lines, self::BATCH) as $batch) {
            $this->send($client, $connection, $batch, $signature);
        }

        $refused = [];
        foreach (array_chunk($clearing, self::BATCH) as $batch) {
            [$applied, $rejected] = $this->clear($client, $connection, $batch, $signature);
            $lines = array_merge($lines, $applied);
            $refused = array_merge($refused, $rejected);
        }

        // A refused zero counts as sent, so the scheduled sync does not
        // repeat it; the next push for another reason does.
        KitStock::rememberSent($connection, $sent);

        foreach ($lines as $line) {
            $this->recorder->count($run, 'processed');
            $this->recorder->count($run, 'updated');
            $this->recorder->log($connection, $run, 'info', "Set {$line['label']} to {$line['quantity']} at {$line['location_label']}.", [
                'entity' => Catalog::ENTITY,
                'external_id' => $line['variant_id'],
                'internal_id' => $line['internal_id'],
                'action' => 'push_inventory',
                'context' => ['location_id' => $line['location_id'], 'quantity' => $line['quantity']],
            ]);
        }

        foreach ($refused as $row) {
            $this->recorder->count($run, 'processed');
            $this->recorder->count($run, 'skipped');
            $this->recorder->log($connection, $run, SyncLog::WARNING, "Shopify refused to set {$row['label']} to 0 at {$row['location_label']}; it may not be stocked there. {$row['error']}", [
                'entity' => Catalog::ENTITY,
                'external_id' => $row['variant_id'],
                'internal_id' => $row['internal_id'],
                'action' => 'skip_push',
                'context' => ['location_id' => $row['location_id'], 'quantity' => 0],
            ]);
        }

        foreach ($entries as $entry) {
            $this->outbox->done($entry);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function send(ShopifyClient $client, Connection $connection, array $rows, string $signature): void
    {
        $batch = array_map(fn (array $row) => ['inventory_item_id' => $row['inventory_item_id'], 'location_id' => $row['location_id'], 'quantity' => $row['quantity']], $rows);

        $client->setInventoryQuantities($batch, $this->idempotencyKey($connection, $batch, $signature));
    }

    /**
     * Send zeros that only clear a location. Shopify refuses a whole call
     * for one item it does not stock at the location, so a refused call is
     * repeated row by row. Any other failure is thrown as usual.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>} the rows applied, and those refused (with Shopify's error)
     */
    private function clear(ShopifyClient $client, Connection $connection, array $rows, string $signature): array
    {
        try {
            $this->send($client, $connection, $rows, $signature);

            return [$rows, []];
        } catch (PermanentError $error) {
            if (! $error->refused) {
                throw $error;
            }
            if (count($rows) === 1) {
                return [[], [$rows[0] + ['error' => $error->getMessage()]]];
            }
        }

        $results = array_map(fn (array $row) => $this->clear($client, $connection, [$row], $signature), $rows);

        return [array_merge(...array_column($results, 0)), array_merge(...array_column($results, 1))];
    }

    /**
     * @param  Collection<int, Mapping>  $locations
     * @return array<int, array{inventory_item_id: string, location_id: string, quantity: int, label: string, location_label: string, variant_id: string, internal_id: int, sent: int|null, clears: bool}>
     */
    public function quantitiesFor(Connection $connection, string $subject, Collection $locations, ?Mapping $primary): array
    {
        $type = str_starts_with($subject, 'v') ? 'variant' : 'product';
        $id = (int) substr($subject, 1);
        $mapping = $this->mappings->forInternal($connection, Catalog::ENTITY, $type, $id);

        if ($mapping === null || $mapping->meta('inventory_item_id') === null || $locations->isEmpty()) {
            return [];
        }

        $rows = [];
        $base = [
            'inventory_item_id' => (string) $mapping->meta('inventory_item_id'),
            'label' => (string) ($mapping->external_label ?? $mapping->sku ?? $mapping->external_id),
            'variant_id' => $mapping->external_id,
            'internal_id' => $id,
        ];

        $target = $type === 'variant'
            ? Core::variants($connection->organization_id)->find($id)
            : Core::products($connection->organization_id)->find($id);
        if ($target === null) {
            return [];
        }
        $stock = app(InventoryStock::class);
        // A kit sold from its components has no stock or bins of its own: its
        // availability is placed like an unbinned product's, and every other
        // location is set to 0, so none keeps a count pushed before.
        $kit = KitStock::isKit($target);
        $sent = $kit ? (array) $mapping->meta(KitStock::SENT, []) : [];
        $budget = $kit ? KitStock::available($target) : max(0, (int) $target->stock - $stock->held($target));
        if ($type === 'variant' && ! $kit && ! InventoryStock::supportsVariantBins()) {
            return $primary === null ? [] : [$base + ['location_id' => $primary->external_id, 'location_label' => (string) $primary->external_label, 'quantity' => $budget, 'sent' => null, 'clears' => false]];
        }
        $free = $kit ? collect() : $stock->freeByWarehouse($target);
        // Unassigned stock retains the historic primary-location fallback.
        $unassigned = $kit || $stock->rows($target)->isEmpty();
        foreach ($locations->sortBy(fn ($location) => [$location->id === $primary?->id ? 0 : 1, $location->id]) as $location) {
            $clears = false;
            if ($location->internal_type === Locations::ALL_STOCK) {
                $quantity = $budget;
            } elseif ($unassigned) {
                $isPrimary = $location->id === $primary?->id;
                if (! $isPrimary && ! $kit) {
                    continue;
                }
                $quantity = $isPrimary ? $budget : 0;
                $clears = ! $isPrimary;
            } else {
                $quantity = min($budget, max(0, (int) $free->get((int) $location->internal_id, 0)));
            }
            // A global hold cannot be advertised as available in several locations.
            $budget -= $quantity;
            $rows[] = $base + ['location_id' => $location->external_id, 'location_label' => (string) $location->external_label, 'quantity' => $quantity, 'sent' => $sent[$location->external_id] ?? null, 'clears' => $clears];
        }

        return $rows;
    }

    /**
     * The same for a retry of the same push (same outbox rows, same
     * quantities), so Shopify applies it once; different for any later push,
     * so a repeated quantity is still applied after Shopify drifted.
     *
     * @param  array<int, array{inventory_item_id: string, location_id: string, quantity: int}>  $batch
     */
    private function idempotencyKey(Connection $connection, array $batch, string $signature): string
    {
        usort($batch, fn ($a, $b) => [$a['inventory_item_id'], $a['location_id']] <=> [$b['inventory_item_id'], $b['location_id']]);

        return 'inventoros-'.$connection->id.'-'.substr(hash('sha256', $signature.'|'.json_encode($batch)), 0, 40);
    }
}
