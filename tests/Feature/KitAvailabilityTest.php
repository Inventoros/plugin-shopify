<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Shopify\Tests\Feature;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductComponent;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use App\Services\StockReservationService;
use Illuminate\Support\Facades\Queue;
use Inventoros\Plugins\Shopify\Jobs\PushInventory;
use Inventoros\Plugins\Shopify\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Shopify\Kit\Exceptions\RateLimited;
use Inventoros\Plugins\Shopify\Kit\Exceptions\TransientError;
use Inventoros\Plugins\Shopify\Kit\Mapping\MappingStore;
use Inventoros\Plugins\Shopify\Kit\Models\Connection;
use Inventoros\Plugins\Shopify\Kit\Models\DeadLetter;
use Inventoros\Plugins\Shopify\Kit\Models\Mapping;
use Inventoros\Plugins\Shopify\Kit\Models\OutboxEntry;
use Inventoros\Plugins\Shopify\Kit\Models\SyncLog;
use Inventoros\Plugins\Shopify\Kit\Outbox\Outbox;
use Inventoros\Plugins\Shopify\Sync\Catalog;
use Inventoros\Plugins\Shopify\Sync\InventoryPush;
use Inventoros\Plugins\Shopify\Sync\KitStock;
use Inventoros\Plugins\Shopify\Sync\Locations;
use Inventoros\Plugins\Shopify\Tests\Concerns\ShopifyWorld;
use Inventoros\Plugins\Shopify\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * On cores that sell kits from their components, a kit mapped to a Shopify
 * variant shows how many its components can make, follows its components'
 * stock and reservations, and a Shopify order for it takes the components.
 *
 * The recorded catalog's BOLT-1 variant (inventory item 4001) is mapped to
 * a kit of 2 x Part A (7 on hand) and 1 x Part B (20 on hand): 3 kits.
 */
final class KitAvailabilityTest extends TestCase
{
    use ShopifyWorld;

    private Product $partA;

    private Product $partB;

    private Product $kit;

    protected function setUp(): void
    {
        parent::setUp();

        if (! KitStock::supported()) {
            $this->markTestSkipped('This Inventoros release sells kits from their own stock.');
        }

        $this->setUpWorld();
        $this->mapLocations();
        $this->mapCatalog();

        $this->partA = $this->product('PART-A', 'Part A', 7, $this->binA);
        $this->partB = $this->product('PART-B', 'Part B', 20, $this->binA);
        $this->kit = Product::create([
            'organization_id' => $this->organization->id,
            'sku' => 'KIT-1',
            'name' => 'Bolt kit',
            'type' => 'kit',
            'price' => 12,
            'currency' => 'USD',
            'stock' => 0,
            'min_stock' => 0,
            'is_active' => true,
        ]);
        ProductComponent::create(['parent_product_id' => $this->kit->id, 'component_product_id' => $this->partA->id, 'quantity' => 2, 'sort_order' => 0]);
        ProductComponent::create(['parent_product_id' => $this->kit->id, 'component_product_id' => $this->partB->id, 'quantity' => 1, 'sort_order' => 1]);

        Mapping::query()
            ->where('connection_id', $this->store->id)
            ->where('entity', Catalog::ENTITY)
            ->where('internal_type', 'product')
            ->where('internal_id', $this->bolt->id)
            ->update(['internal_id' => $this->kit->id]);

        $this->shopify->pushes = [];
        $this->shopify->calls = [];
    }

    /**
     * @return array<string, int> "item@location" => quantity
     */
    private function pushed(): array
    {
        $out = [];
        foreach ($this->shopify->pushedQuantities() as $row) {
            $out[$row['inventory_item_id'].'@'.$row['location_id']] = $row['quantity'];
        }

        return $out;
    }

    public function test_a_component_stock_change_pushes_how_many_kits_can_be_made_at_the_primary_location(): void
    {
        StockAdjustment::adjust($this->partA->fresh(), -1, 'manual', 'test', null, null, true, $this->admin, $this->binA->id);

        // 6 of Part A make 3 kits; the kit has no bins, so they are all at
        // the primary location, and none at the other mapped warehouse.
        $this->assertSame(['4001@1001' => 3, '4001@1002' => 0], $this->pushed());
    }

    public function test_reserving_a_component_lowers_the_pushed_kit_count(): void
    {
        app(StockReservationService::class)->reserve($this->partB->fresh(), null, 19, 'shop', 'CART-1');

        $this->assertSame(['4001@1001' => 1, '4001@1002' => 0], $this->pushed());
    }

    public function test_a_change_to_an_unrelated_product_does_not_push_the_kit(): void
    {
        Queue::fake();
        $loose = $this->product('LOOSE-1', 'Loose part', 5, $this->binA);

        StockAdjustment::adjust($loose->fresh(), 1, 'manual', 'test', null, null, true, $this->admin, $this->binA->id);

        $this->assertSame(0, OutboxEntry::query()->count());
        Queue::assertNotPushed(PushInventory::class);
    }

    /** Run the scheduled sync, then whatever it queued. */
    private function scheduledSync(): void
    {
        Queue::fake();
        $this->shopify->pushes = [];
        $this->artisan('shopify:sync')->assertSuccessful();
        (new PushInventory($this->store->id))->handle();
    }

    public function test_the_scheduled_sync_pushes_a_kit_whose_count_changed_without_a_hook(): void
    {
        ProductComponent::query()->where('parent_product_id', $this->kit->id)->where('component_product_id', $this->partA->id)->update(['quantity' => 1]);

        $this->scheduledSync();

        $this->assertSame(['4001@1001' => 7, '4001@1002' => 0], $this->pushed());
    }

    public function test_the_scheduled_sync_does_not_send_an_unchanged_kit_again(): void
    {
        $this->scheduledSync();
        $this->assertSame(['4001@1001' => 3, '4001@1002' => 0], $this->pushed());

        // Shopify may have sold some of those 3 since, in orders Inventoros
        // has not imported. Sending 3 again would put them back on sale.
        $this->scheduledSync();

        $this->assertSame([], $this->pushed());
    }

    public function test_a_location_left_with_an_older_count_is_set_to_zero(): void
    {
        // Sold from its own stock, 5 of it at the Annex, until it became a kit.
        $this->kit->forceFill(['type' => 'standard', 'stock' => 5])->saveQuietly();
        ProductLocationStock::create(['organization_id' => $this->organization->id, 'product_id' => $this->kit->id, 'location_id' => $this->annexBin->id, 'quantity' => 5]);
        app(Outbox::class)->put($this->store, InventoryPush::KIND, InventoryPush::subject('product', (int) $this->kit->id));
        (new PushInventory($this->store->id))->handle();
        $this->assertSame(['4001@1001' => 0, '4001@1002' => 5], $this->pushed());

        $this->kit->forceFill(['type' => 'kit'])->saveQuietly();
        $this->scheduledSync();

        $this->assertSame(['4001@1001' => 3, '4001@1002' => 0], $this->pushed());
    }

    public function test_the_scheduled_sync_moves_the_count_when_the_primary_location_changes(): void
    {
        $this->scheduledSync();

        app(Locations::class)->setPrimary($this->mapping(Locations::ENTITY, '1002'));
        $this->scheduledSync();
        $this->assertEquals(['4001@1001' => 0, '4001@1002' => 3], $this->pushed());

        $this->scheduledSync();
        $this->assertSame([], $this->pushed());
    }

    public function test_the_scheduled_sync_sends_only_the_locations_whose_count_changed(): void
    {
        $annex = $this->mapping(Locations::ENTITY, '1002');
        app(MappingStore::class)->unlink($annex);
        $this->scheduledSync();
        $this->assertSame(['4001@1001' => 3], $this->pushed());

        app(Locations::class)->map($annex, Locations::WAREHOUSE, (int) $this->annex->id, false);
        $this->scheduledSync();
        $this->assertSame(['4001@1002' => 0], $this->pushed(), 'the 3 at the primary location are not put back on sale');

        $this->scheduledSync();
        $this->assertSame([], $this->pushed());
    }

    public function test_a_scheduled_push_that_waits_stays_limited_to_what_changed(): void
    {
        $annex = $this->mapping(Locations::ENTITY, '1002');
        app(MappingStore::class)->unlink($annex);
        $this->scheduledSync();

        app(Locations::class)->map($annex, Locations::WAREHOUSE, (int) $this->annex->id, false);
        $this->artisan('shopify:sync')->assertSuccessful();
        $this->scheduledSync();

        $this->assertSame(['4001@1002' => 0], $this->pushed());
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function orders(): array
    {
        return ['before the scheduled sync' => [true], 'after the scheduled sync' => [false]];
    }

    #[DataProvider('orders')]
    public function test_a_kit_queued_for_another_reason_is_sent_in_full(bool $before): void
    {
        $annex = $this->mapping(Locations::ENTITY, '1002');
        app(MappingStore::class)->unlink($annex);
        $this->scheduledSync();
        app(Locations::class)->map($annex, Locations::WAREHOUSE, (int) $this->annex->id, false);
        $this->shopify->pushes = [];
        $resync = fn () => app(Outbox::class)->put($this->store, InventoryPush::KIND, InventoryPush::subject('product', (int) $this->kit->id));

        if ($before) {
            $resync();
        }
        $this->artisan('shopify:sync')->assertSuccessful();
        if (! $before) {
            $resync();
        }
        (new PushInventory($this->store->id))->handle();

        $this->assertSame(['4001@1001' => 3, '4001@1002' => 0], $this->pushed());
    }

    public function test_a_kit_turned_into_another_type_is_pushed_once_with_its_own_stock(): void
    {
        $this->scheduledSync();

        $this->kit->forceFill(['type' => 'standard', 'stock' => 2])->saveQuietly();
        $this->scheduledSync();
        $this->assertSame(['4001@1001' => 2], $this->pushed());

        $this->scheduledSync();
        $this->assertSame([], $this->pushed());

        // A kit again, with the count sent before the change.
        $this->kit->forceFill(['type' => 'kit'])->saveQuietly();
        $this->scheduledSync();
        $this->assertSame(['4001@1001' => 3, '4001@1002' => 0], $this->pushed());
    }

    public function test_the_variants_of_a_product_that_became_a_kit_are_pushed_once_as_zero(): void
    {
        $this->scheduledSync();

        $this->tee->forceFill(['type' => 'kit'])->saveQuietly();
        $this->scheduledSync();
        $this->assertEquals(['4002@1001' => 0, '4002@1002' => 0, '4003@1001' => 0, '4003@1002' => 0], $this->pushed());

        $this->scheduledSync();
        $this->assertSame([], $this->pushed());

        $this->tee->forceFill(['type' => 'standard'])->saveQuietly();
        $this->scheduledSync();
        $this->assertEquals(['4002@1001' => 5, '4003@1001' => 4], $this->pushed());

        $this->scheduledSync();
        $this->assertSame([], $this->pushed());
    }

    public function test_a_stock_change_of_a_kits_variant_pushes_zero(): void
    {
        $this->tee->forceFill(['type' => 'kit'])->saveQuietly();

        StockAdjustment::adjustVariant($this->teeS->fresh(), 2, 'manual', 'test', null, null, true, $this->admin);

        $this->assertSame(['4002@1001' => 0, '4002@1002' => 0], $this->pushed(), 'core never sells a kit by variant');
    }

    public function test_the_scheduled_sync_leaves_products_that_never_were_kits_alone(): void
    {
        StockAdjustment::adjustVariant($this->teeS->fresh(), 2, 'manual', 'test', null, null, true, $this->admin);
        $this->scheduledSync();

        $this->scheduledSync();

        $this->assertSame([], $this->pushed());
    }

    private function queuePush(string ...$subjects): void
    {
        foreach ($subjects as $subject) {
            app(Outbox::class)->put($this->store, InventoryPush::KIND, $subject);
        }
    }

    private function refused(): PermanentError
    {
        return new PermanentError('Shopify rejected the change: not stocked at the location', refused: true);
    }

    /**
     * @return array<int, string>
     */
    private function idempotencyKeys(): array
    {
        return array_column(array_column(array_filter($this->shopify->calls, fn (array $call) => $call[0] === 'setInventoryQuantities'), 1), 1);
    }

    public function test_a_refused_zero_at_another_location_holds_nothing_back(): void
    {
        Queue::fake();
        $this->tee->forceFill(['type' => 'kit'])->saveQuietly();
        $loose = $this->product('LOOSE-1', 'Loose part', 6, $this->binA);
        Mapping::query()->where('connection_id', $this->store->id)->where('internal_type', 'variant')->where('internal_id', $this->teeM->id)->sole()->forceFill(['internal_type' => 'product', 'internal_id' => $loose->id])->save();
        $this->shopify->refuseQuantities['4001@1002'] = $this->refused();
        $this->queuePush(InventoryPush::subject('product', (int) $this->kit->id), InventoryPush::subject('product', (int) $loose->id), InventoryPush::subject('variant', (int) $this->teeS->id));

        (new PushInventory($this->store->id))->handle();

        $this->assertEquals([
            '4001@1001' => 3,
            '4002@1001' => 0, '4002@1002' => 0,
            '4003@1001' => 6, '4003@1002' => 0,
        ], $this->pushed());
        $this->assertSame(0, OutboxEntry::query()->count());
        $this->assertSame(0, DeadLetter::query()->count());

        $warning = SyncLog::query()->where('level', SyncLog::WARNING)->sole();
        $this->assertSame('1002', $warning->context['location_id']);
        $this->assertSame((int) $this->kit->id, (int) $warning->internal_id);
        $this->assertSame(0, SyncLog::query()->where('action', 'push_inventory')->where('internal_id', $this->kit->id)->where('message', 'like', 'Set % to 0%')->count());

        $keys = $this->idempotencyKeys();
        $this->assertCount(4, $keys, 'the counts, the zeros, then each zero alone');
        $this->assertSame($keys, array_values(array_unique($keys)));

        $this->scheduledSync();
        $this->assertSame([], $this->pushed());
    }

    public function test_a_single_refused_zero_is_not_sent_twice(): void
    {
        Queue::fake();
        $this->shopify->refuseQuantities['4001@1002'] = $this->refused();

        $this->scheduledSync();
        $this->assertSame(['4001@1001' => 3], $this->pushed());
        $this->assertCount(2, $this->idempotencyKeys());

        $this->scheduledSync();
        $this->assertCount(2, $this->idempotencyKeys(), 'nothing is sent again');
        $this->assertSame(0, OutboxEntry::query()->count());
    }

    public function test_a_refused_count_still_fails_the_push(): void
    {
        Queue::fake();
        $this->shopify->refuseQuantities['4001@1001'] = $this->refused();
        $this->queuePush(InventoryPush::subject('product', (int) $this->kit->id));

        (new PushInventory($this->store->id))->handle();

        $this->assertSame([], $this->pushed(), 'the zero waits until the count is applied');
        $this->assertSame(1, OutboxEntry::query()->count());
        $this->assertSame(1, DeadLetter::query()->count());
    }

    public function test_a_refused_zero_at_the_primary_location_still_fails_the_push(): void
    {
        Queue::fake();
        $this->tee->forceFill(['type' => 'kit'])->saveQuietly();
        $this->shopify->refuseQuantities['4002@1001'] = $this->refused();
        $this->queuePush(InventoryPush::subject('variant', (int) $this->teeS->id));

        (new PushInventory($this->store->id))->handle();

        $this->assertSame(1, OutboxEntry::query()->count());
        $this->assertSame(1, DeadLetter::query()->count());
    }

    /**
     * @return array<string, array{0: Throwable}>
     */
    public static function otherFailures(): array
    {
        return [
            'rate limit' => [new RateLimited('Slow down', 5)],
            'network' => [new TransientError('Could not reach Shopify')],
            'credentials' => [new PermanentError('Token refused', authentication: true)],
            'frozen store' => [new PermanentError('The Shopify store is frozen or unpaid (HTTP 402).')],
        ];
    }

    #[DataProvider('otherFailures')]
    public function test_any_other_failure_of_a_zero_still_fails_the_push(Throwable $error): void
    {
        Queue::fake();
        $this->shopify->refuseQuantities['4001@1002'] = $error;
        $this->queuePush(InventoryPush::subject('product', (int) $this->kit->id));

        (new PushInventory($this->store->id))->handle();

        $this->assertSame(['4001@1001' => 3], $this->pushed());
        $this->assertSame(1, OutboxEntry::query()->count());

        // The retry repeats the same calls under the same keys.
        $this->shopify->refuseQuantities = [];
        $this->store->fresh()->forceFill(['status' => Connection::CONNECTED])->save();
        (new PushInventory($this->store->id))->handle();

        $this->assertSame(['4001@1001' => 3, '4001@1002' => 0], $this->pushed());
        $this->assertSame(0, OutboxEntry::query()->count());
        $keys = $this->idempotencyKeys();
        $this->assertCount(4, $keys);
        $this->assertSame(array_slice($keys, 0, 2), array_slice($keys, 2));
    }

    public function test_a_transient_failure_of_a_zero_sent_alone_still_fails_the_push(): void
    {
        Queue::fake();
        $this->tee->forceFill(['type' => 'kit'])->saveQuietly();
        $this->shopify->refuseQuantities['4001@1002'] = $this->refused();
        $this->shopify->refuseQuantities['4002@1002'] = new RateLimited('Slow down', 5);
        $this->queuePush(InventoryPush::subject('product', (int) $this->kit->id), InventoryPush::subject('variant', (int) $this->teeS->id));

        (new PushInventory($this->store->id))->handle();

        $this->assertEquals(['4001@1001' => 3, '4002@1001' => 0], $this->pushed());
        $this->assertSame(2, OutboxEntry::query()->count());
    }

    public function test_editing_the_component_list_pushes_the_kit_at_once(): void
    {
        ProductComponent::query()->where('parent_product_id', $this->kit->id)->where('component_product_id', $this->partA->id)->sole()->update(['quantity' => 1]);
        $this->assertSame(['4001@1001' => 7, '4001@1002' => 0], $this->pushed());

        ProductComponent::query()->where('parent_product_id', $this->kit->id)->where('component_product_id', $this->partA->id)->sole()->delete();
        $this->assertSame(['4001@1001' => 20, '4001@1002' => 0], $this->pushed());
    }

    public function test_a_kit_core_cannot_sell_is_pushed_as_zero(): void
    {
        ProductComponent::query()->where('parent_product_id', $this->kit->id)->where('component_product_id', $this->partA->id)->update(['quantity' => 1.5]);

        $this->scheduledSync();

        $this->assertSame(['4001@1001' => 0, '4001@1002' => 0], $this->pushed());
    }

    public function test_a_shopify_order_for_the_kit_takes_its_components(): void
    {
        $this->webhook('orders/create', $this->payload('orders_create'))->assertOk();

        $order = Order::withoutGlobalScopes()->where('organization_id', $this->organization->id)->where('source', 'shopify')->with('items')->sole();
        $this->assertSame(2, (int) $order->items->firstWhere('product_id', $this->kit->id)->quantity);
        $this->assertSame(3, $this->partA->fresh()->stock, '2 kits take 4 of Part A');
        $this->assertSame(18, $this->partB->fresh()->stock, '2 kits take 2 of Part B');
        $this->assertSame(0, $this->kit->fresh()->stock, 'the kit itself holds no stock');
    }

    public function test_a_shopify_order_for_more_kits_than_can_be_made_is_held_back_naming_the_component(): void
    {
        StockAdjustment::adjust($this->partA->fresh(), -6, 'manual', 'test', null, null, true, $this->admin, $this->binA->id);

        $this->webhook('orders/create', $this->payload('orders_create'))->assertOk();

        $this->assertSame(0, Order::withoutGlobalScopes()->where('organization_id', $this->organization->id)->where('source', 'shopify')->count());
        $this->assertSame(1, $this->partA->fresh()->stock);
        $this->assertSame(20, $this->partB->fresh()->stock);
        $error = DeadLetter::query()->sole()->error;
        $this->assertStringContainsString('not enough stock', $error);
        $this->assertStringContainsString('Part A', $error);
    }

    public function test_a_shopify_level_for_the_kit_is_never_written_back_to_inventoros(): void
    {
        $this->store->forceFill(['settings' => array_merge($this->store->settings, ['stock_source' => 'shopify'])])->saveQuietly();

        $this->webhook('inventory_levels/update', $this->payload('inventory_levels_update'))->assertOk();

        $this->assertSame(0, $this->kit->fresh()->stock);
        $this->assertSame(0, StockAdjustment::query()->where('product_id', $this->kit->id)->count());
    }
}
