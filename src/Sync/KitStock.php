<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Shopify\Sync;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductComponent;
use App\Services\Inventory\KitSaleService;
use Illuminate\Support\Collection;
use Inventoros\Plugins\Shopify\Kit\Models\Connection;
use Inventoros\Plugins\Shopify\Kit\Models\Mapping;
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
    public static function supported(): bool
    {
        return class_exists(KitSaleService::class) && method_exists(KitSaleService::class, 'available');
    }

    public static function isKit(mixed $target): bool
    {
        return $target instanceof Product && $target->type === 'kit' && self::supported();
    }

    /**
     * Whole kits the components can make now; 0 for a kit core cannot sell.
     */
    public static function available(Product $kit): int
    {
        return max(0, app(KitSaleService::class)->available($kit));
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
     * Queue a push for every mapped kit whose count differs from the last
     * one sent. The scheduled sync calls this for changes no hook reports
     * (a component deleted or no longer sellable, a product turned into a
     * kit, an upgrade to a core that sells kits from components).
     *
     * Unchanged kits are not sent again: that would put back on sale what
     * Shopify has sold but Inventoros has not imported yet.
     */
    public static function queueChanged(Connection $connection): void
    {
        foreach (self::mappedKits($connection) as $mapping) {
            $kit = Core::products($connection->organization_id)->find($mapping->internal_id);

            if ($kit instanceof Product && self::available($kit) !== $mapping->meta('sent_quantity')) {
                app(Outbox::class)->put($connection, InventoryPush::KIND, InventoryPush::subject('product', (int) $kit->id));
            }
        }
    }

    /**
     * Remember the counts just sent for the kits among these products.
     *
     * @param  array<int, int>  $sent  product id => quantity over all locations
     */
    public static function rememberSent(Connection $connection, array $sent): void
    {
        if ($sent === []) {
            return;
        }

        foreach (self::mappedKits($connection, array_keys($sent)) as $mapping) {
            $mapping->meta = array_merge($mapping->meta ?? [], ['sent_quantity' => $sent[(int) $mapping->internal_id]]);
            $mapping->save();
        }
    }

    /**
     * @param  list<int>|null  $ids  Only these products; null for all.
     * @return Collection<int, Mapping>
     */
    private static function mappedKits(Connection $connection, ?array $ids = null): Collection
    {
        if (! self::supported()) {
            return collect();
        }

        return Mapping::query()
            ->where('connection_id', $connection->id)
            ->where('entity', Catalog::ENTITY)
            ->where('status', Mapping::MAPPED)
            ->where('internal_type', 'product')
            ->when($ids !== null, fn ($query) => $query->whereIn('internal_id', $ids))
            ->whereIn('internal_id', Core::products($connection->organization_id)->where('type', 'kit')->select('products.id'))
            ->orderBy('internal_id')
            ->get();
    }
}
