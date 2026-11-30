<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Shopify\Sync;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductComponent;
use App\Models\Inventory\ProductVariant;
use App\Services\Inventory\KitSaleService;
use Illuminate\Support\Collection;
use Inventoros\Plugins\Shopify\Kit\Models\Connection;
use Inventoros\Plugins\Shopify\Kit\Models\Mapping;
use Inventoros\Plugins\Shopify\Kit\Models\OutboxEntry;
use Inventoros\Plugins\Shopify\Kit\Outbox\Outbox;
use Inventoros\Plugins\Shopify\Support\Core;

/**
 * Kits on cores that sell them from their components (Inventoros 2.7+).
 *
 * There a kit holds no stock of its own: selling one takes its components,
 * so Shopify is told how many kits the components can make (on hand less
 * reservations, the number core itself sells against), and a kit is pushed
 * again whenever one of its components moves or its component list changes.
 * Older cores sell a kit from its own stock, so it is pushed like any other
 * product.
 */
final class KitStock
{
    /** Mapping meta: what a kit was last sent, location id => quantity. Only kits and their variants have it. */
    public const SENT = 'sent_quantities';

    public static function supported(): bool
    {
        return class_exists(KitSaleService::class) && method_exists(KitSaleService::class, 'available');
    }

    /**
     * Whether $target is a kit, or a variant of one.
     */
    public static function isKit(mixed $target): bool
    {
        if (! self::supported()) {
            return false;
        }

        $product = $target instanceof ProductVariant ? $target->product()->withoutGlobalScopes()->first() : $target;

        return $product instanceof Product && $product->type === 'kit';
    }

    /**
     * Whole kits the components can make now; 0 for a kit core cannot sell,
     * and for a variant of a kit (core never sells a kit by variant).
     */
    public static function available(Product|ProductVariant $kit): int
    {
        return $kit instanceof Product ? max(0, app(KitSaleService::class)->available($kit)) : 0;
    }

    /**
     * Ids of this organization's kits that have any of these products as a
     * component, in ascending order.
     *
     * @param  list<int>  $productIds
     * @return list<int>
     */
    public static function kitsUsing(int $organizationId, array $productIds): array
    {
        if ($productIds === [] || ! self::supported()) {
            return [];
        }

        return ProductComponent::query()
            ->whereIn('component_product_id', $productIds)
            ->whereIn('parent_product_id', Core::products($organizationId)->where('type', 'kit')->select('products.id'))
            ->distinct()
            ->orderBy('parent_product_id')
            ->pluck('parent_product_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Queue a push for every mapped kit, or variant of one, whose count at
     * any location differs from the last one sent, and for everything sent
     * as a kit that no longer is one. The scheduled sync calls this for
     * changes no hook reports (a component deleted or no longer sellable, a
     * product turned into a kit or back, an upgrade to a core that sells
     * kits from components, another primary location).
     *
     * Unchanged counts are not sent again (see toSend): that would put back
     * on sale what Shopify has sold but Inventoros has not imported yet.
     */
    public static function queueChanged(Connection $connection): void
    {
        $push = app(InventoryPush::class);
        $locations = app(Locations::class)->mapped($connection);
        $primary = app(Locations::class)->primary($connection->id);

        foreach ([true, false] as $kits) {
            foreach (self::mappings($connection, $kits) as $mapping) {
                $subject = InventoryPush::subject((string) $mapping->internal_type, (int) $mapping->internal_id);
                $quantities = array_column($push->quantitiesFor($connection, $subject, $locations, $primary), 'quantity', 'location_id');

                if ($quantities === [] || ($kits && $quantities == $mapping->meta(self::SENT))) {
                    continue;
                }

                // A row already waiting sends this change too.
                if (! OutboxEntry::query()->where('connection_id', $connection->id)->where('kind', InventoryPush::KIND)->where('subject', $subject)->exists()) {
                    app(Outbox::class)->put($connection, InventoryPush::KIND, $subject, ['changed_only' => true]);
                }
            }
        }
    }

    /**
     * The quantities an outbox row sends: all of them, or only the changed
     * ones when nothing but the scheduled sync asked for the push.
     *
     * @param  array<int, array<string, mixed>>  $rows  from InventoryPush::quantitiesFor
     * @return array<int, array<string, mixed>>
     */
    public static function toSend(OutboxEntry $entry, array $rows): array
    {
        return ($entry->payload['changed_only'] ?? false) && $entry->coalesced === 0
            ? array_filter($rows, fn (array $row) => $row['quantity'] !== $row['sent'])
            : $rows;
    }

    /**
     * Remember the counts just sent for the kits among these items, and
     * forget those of items that are no longer kits.
     *
     * @param  array<string, array<int|string, int>>  $sent  outbox subject => location id => quantity
     */
    public static function rememberSent(Connection $connection, array $sent): void
    {
        $ids = array_map(fn (string $subject) => (int) substr($subject, 1), array_keys($sent));

        foreach ([true, false] as $kits) {
            foreach (self::mappings($connection, $kits, $ids) as $mapping) {
                $subject = InventoryPush::subject((string) $mapping->internal_type, (int) $mapping->internal_id);

                if (isset($sent[$subject])) {
                    $meta = $mapping->meta ?? [];
                    unset($meta[self::SENT]);
                    $mapping->meta = $kits ? $meta + [self::SENT => $sent[$subject]] : $meta;
                    $mapping->save();
                }
            }
        }
    }

    /**
     * Mapped kits and variants of kits; or, with $kits false, what was last
     * sent as one and is not one any more.
     *
     * @param  list<int>|null  $ids  Only these internal ids; null for all.
     * @return Collection<int, Mapping>
     */
    private static function mappings(Connection $connection, bool $kits, ?array $ids = null): Collection
    {
        if (! self::supported() || $ids === []) {
            return collect();
        }

        $products = Core::products($connection->organization_id)->where('type', $kits ? '=' : '!=', 'kit')->select('products.id');
        $variants = Core::variants($connection->organization_id)->whereIn('product_id', clone $products)->select('product_variants.id');

        return Mapping::query()
            ->where('connection_id', $connection->id)
            ->where('entity', Catalog::ENTITY)
            ->where('status', Mapping::MAPPED)
            ->when($ids !== null, fn ($query) => $query->whereIn('internal_id', $ids))
            ->when(! $kits, fn ($query) => $query->whereNotNull('meta->'.self::SENT))
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('internal_type', 'product')->whereIn('internal_id', $products))
                ->orWhere(fn ($query) => $query->where('internal_type', 'variant')->whereIn('internal_id', $variants)))
            ->orderBy('id')
            ->get();
    }
}
