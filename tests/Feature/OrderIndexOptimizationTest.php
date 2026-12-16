<?php

// db-refresh-allow: fail-closed sqlite :memory: schema migration under DatabaseTransactions

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderLineItem;
use App\Models\PrintifyAccount;
use App\Models\PrintifyOrder;
use App\Models\PrintifyShop;
use App\Models\SalesGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrderIndexOptimizationTest extends TestCase
{
    use DatabaseTransactions;

    private string $originalTimezone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalTimezone = config('app.timezone');

        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \LogicException('OrderIndexOptimizationTest only runs on sqlite :memory:.');
        }

        if (! Schema::hasTable('orders')) {
            Artisan::call('migrate');
        }

        foreach (['admin', 'group_leader', 'seller'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'api']);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        config(['app.timezone' => $this->originalTimezone]);
        date_default_timezone_set($this->originalTimezone);

        parent::tearDown();
    }

    public function test_pagination_contract_and_deferred_join_order_parity(): void
    {
        $admin = $this->createUserWithRole('admin');
        $buyer = $this->createUserWithRole('seller');
        $shop = $this->createShop();
        $admin->printifyShops()->attach($shop->id, ['is_default' => true]);

        // Deliberately insert out-of-order timestamps + tie timestamps to prove the list ignores them and orders by id DESC.
        $oldest = $this->createOrderWithDetails($admin->id, 'ORD-1', '2026-08-01 10:00:00', $buyer->id, $shop->id, 'created', [
            ['Row' => 1, 'Item Title' => 'Oldest'],
        ]);
        $tieEarlierId = $this->createOrderWithDetails($admin->id, 'ORD-2', '2026-08-05 12:00:00', $buyer->id, $shop->id, 'on_hold', [
            ['Row' => 1, 'Item Title' => 'Tie First'],
        ]);
        $tieLaterId = $this->createOrderWithDetails($admin->id, 'ORD-3', '2026-08-05 12:00:00', $buyer->id, $shop->id, 'fulfilled', [
            ['Row' => 1, 'Item Title' => 'Tie Second'],
        ]);
        $newest = $this->createOrderWithDetails($admin->id, 'ORD-4', '2026-08-10 09:00:00', $buyer->id, $shop->id, null, [
            ['Row' => 1, 'Item Title' => 'Newest'],
        ]);

        Sanctum::actingAs($admin);

        // Page 1, per_page=2
        $page1 = $this->getJson('/api/orders?page=1&per_page=2')->assertOk()->json('data');
        $expectedPaginationKeys = [
            'current_page', 'data', 'first_page_url', 'from', 'last_page',
            'last_page_url', 'links', 'next_page_url', 'path', 'per_page',
            'prev_page_url', 'to', 'total', 'seller_stats', 'summary',
        ];
        foreach ($expectedPaginationKeys as $key) {
            $this->assertArrayHasKey($key, $page1);
        }
        $this->assertSame(1, $page1['current_page']);
        $this->assertSame(2, $page1['per_page']);
        $this->assertSame(1, $page1['from']);
        $this->assertSame(2, $page1['to']);
        $this->assertSame(2, $page1['last_page']);
        $this->assertSame(4, $page1['total']);
        $this->assertNotNull($page1['next_page_url']);
        $this->assertNull($page1['prev_page_url']);
        $this->assertSame([$newest->id, $tieLaterId->id], array_column($page1['data'], 'id'));

        // Verify ebay_export_rows and eager-loaded relations remain intact on hydrated rows.
        $firstItem = $page1['data'][0];
        $this->assertSame([['Row' => 1, 'Item Title' => 'Newest']], $firstItem['ebay_export_rows']);
        $this->assertSame($buyer->id, $firstItem['buyer']['id']);
        $this->assertSame($admin->id, $firstItem['seller']['id']);
        $this->assertCount(1, $firstItem['seller']['printify_shops']);
        $this->assertCount(1, $firstItem['line_items']);

        // Page 2, per_page=2
        $page2 = $this->getJson('/api/orders?page=2&per_page=2')->assertOk()->json('data');
        $this->assertSame(2, $page2['current_page']);
        $this->assertSame(3, $page2['from']);
        $this->assertSame(4, $page2['to']);
        $this->assertNull($page2['next_page_url']);
        $this->assertNotNull($page2['prev_page_url']);
        $this->assertSame([$tieEarlierId->id, $oldest->id], array_column($page2['data'], 'id'));
        $this->assertSame('on_hold', $page2['data'][0]['printify_order']['status']);

        // Out-of-range page preserves paginator contract with empty data.
        $pageOut = $this->getJson('/api/orders?page=99&per_page=2')->assertOk()->json('data');
        $this->assertSame(99, $pageOut['current_page']);
        $this->assertSame([], $pageOut['data']);
        $this->assertNull($pageOut['from']);
        $this->assertNull($pageOut['to']);
        $this->assertSame(4, $pageOut['total']);
        $this->assertSame(2, $pageOut['last_page']);
    }

    public function test_admin_totals_handle_null_seller_zero_line_items_multi_line_items_and_seller_filter_edge_cases(): void
    {
        $admin = $this->createUserWithRole('admin');
        $sellerA = $this->createUserWithRole('seller');
        $sellerB = $this->createUserWithRole('seller');

        // Seller A: 1 order with 2 line items.
        $orderA = Order::create([
            'ebay_order_id' => 'EDGE-A',
            'ebay_order_number' => 'EDGE-A',
            'seller_id' => $sellerA->id,
            'ebay_created_at' => '2026-08-10 10:00:00',
        ]);
        OrderLineItem::create([
            'order_id' => $orderA->id,
            'transaction_id' => 'TX-A1',
            'quantity' => 2,
            'total_amount' => 30.25,
            'shipping_amount' => 4.50,
        ]);
        OrderLineItem::create([
            'order_id' => $orderA->id,
            'transaction_id' => 'TX-A2',
            'quantity' => 3,
            'total_amount' => 19.75,
            'shipping_amount' => 1.50,
        ]);

        // Seller B: 1 order with 0 line items.
        Order::create([
            'ebay_order_id' => 'EDGE-B-NO-ITEMS',
            'ebay_order_number' => 'EDGE-B-NO-ITEMS',
            'seller_id' => $sellerB->id,
            'ebay_created_at' => '2026-08-10 11:00:00',
        ]);

        // NULL seller: 1 order with 1 line item.
        $orderNull = Order::create([
            'ebay_order_id' => 'EDGE-NULL',
            'ebay_order_number' => 'EDGE-NULL',
            'seller_id' => null,
            'ebay_created_at' => '2026-08-10 12:00:00',
        ]);
        OrderLineItem::create([
            'order_id' => $orderNull->id,
            'transaction_id' => 'TX-NULL',
            'quantity' => 4,
            'total_amount' => 100.00,
            'shipping_amount' => 10.00,
        ]);

        Sanctum::actingAs($admin);

        // Unfiltered admin must include seller_id IS NULL in summary AND seller_stats.
        $unfiltered = $this->getJson('/api/orders')->assertOk()->json('data');
        $this->assertSame(3, $unfiltered['total']);
        $this->assertSame(3, $unfiltered['summary']['total_orders']);
        $this->assertSame(3, $unfiltered['summary']['total_line_items']);
        $this->assertSame(9, $unfiltered['summary']['total_quantity']);
        $this->assertSame('150.00', $unfiltered['summary']['total_ebay_amount']);
        $this->assertSame('16.00', $unfiltered['summary']['total_shipping_amount']);

        $nullStat = collect($unfiltered['seller_stats'])->firstWhere('seller_id', null);
        $this->assertNotNull($nullStat);
        $this->assertSame(1, $nullStat['orders_count']);
        $this->assertSame('100.00', $nullStat['total_ebay_amount']);
        $this->assertNull($nullStat['seller']);

        // Filtered by Seller A: summary reflects only Seller A, seller_stats remains unfiltered.
        $filteredA = $this->getJson('/api/orders?seller_id='.$sellerA->id)->assertOk()->json('data');
        $this->assertSame(1, $filteredA['total']);
        $this->assertSame(1, $filteredA['summary']['total_orders']);
        $this->assertSame(2, $filteredA['summary']['total_line_items']);
        $this->assertSame(5, $filteredA['summary']['total_quantity']);
        $this->assertSame('50.00', $filteredA['summary']['total_ebay_amount']);
        $this->assertSame('6.00', $filteredA['summary']['total_shipping_amount']);
        $this->assertCount(3, $filteredA['seller_stats']);

        // Missing seller_id=999999 yields zero totals + empty list.
        $missing = $this->getJson('/api/orders?seller_id=999999')->assertOk()->json('data');
        $this->assertSame([], $missing['data']);
        $this->assertSame(0, $missing['total']);
        $this->assertSame(0, $missing['summary']['total_orders']);
        $this->assertSame('0.00', $missing['summary']['total_ebay_amount']);

        // Critical regression guard: seller_id=0 must NOT match seller_id IS NULL rows via (int) null === 0.
        $zeroSeller = $this->getJson('/api/orders?seller_id=0')->assertOk()->json('data');
        $this->assertSame([], $zeroSeller['data']);
        $this->assertSame(0, $zeroSeller['total']);
        $this->assertSame(0, $zeroSeller['summary']['total_orders']);
        $this->assertSame(0, $zeroSeller['summary']['total_line_items']);
        $this->assertSame('0.00', $zeroSeller['summary']['total_ebay_amount']);
    }

    public function test_group_leader_visibility_matches_legacy_or_where_has_semantics_across_all_edge_cases(): void
    {
        $groupA = SalesGroup::create(['name' => 'Group A', 'platform' => 'ebay', 'status' => true]);
        $groupB = SalesGroup::create(['name' => 'Group B', 'platform' => 'ebay', 'status' => true]);
        $groupC = SalesGroup::create(['name' => 'Group Solo', 'platform' => 'ebay', 'status' => true]);

        $leaderMulti = $this->createUserWithRole('group_leader', ['sales_group_id' => $groupA->id]);
        $sellerActiveA = $this->createUserWithRole('seller', ['sales_group_id' => $groupA->id, 'status' => true]);
        $sellerInactiveA = $this->createUserWithRole('seller', ['sales_group_id' => $groupA->id, 'status' => false]);
        $sellerOutside = $this->createUserWithRole('seller', ['sales_group_id' => $groupB->id]);
        $soloLeader = $this->createUserWithRole('group_leader', ['sales_group_id' => $groupC->id]);
        $nullGroupLeader = $this->createUserWithRole('group_leader', ['sales_group_id' => null]);

        $shop = $this->createShop();

        $this->createOrderWithDetails($leaderMulti->id, 'GL-OWN', '2026-08-15 09:00:00', null, $shop->id, 'created');
        $this->createOrderWithDetails($sellerActiveA->id, 'GL-ACT', '2026-08-15 10:00:00', null, $shop->id, 'on_hold');
        $this->createOrderWithDetails($sellerInactiveA->id, 'GL-INACT', '2026-08-15 11:00:00', null, null, null);
        $this->createOrderWithDetails($sellerOutside->id, 'GL-OUT', '2026-08-15 12:00:00', null, $shop->id, 'fulfilled');
        $this->createOrderWithDetails($soloLeader->id, 'GL-SOLO', '2026-08-15 13:00:00', null, null, null);
        $this->createOrderWithDetails($nullGroupLeader->id, 'GL-NULL-GROUP', '2026-08-15 14:00:00', null, null, null);
        $this->createOrderWithDetails(null, 'GL-NULL-SELLER', '2026-08-15 15:00:00', null, null, null);

        foreach ([$leaderMulti, $soloLeader, $nullGroupLeader] as $leader) {
            $expectedIds = Order::query()
                ->where(function ($q) use ($leader) {
                    $q->where('seller_id', $leader->id);
                    if ($leader->sales_group_id !== null) {
                        $q->orWhereHas('seller', fn ($s) => $s->where('sales_group_id', $leader->sales_group_id));
                    }
                })
                ->orderByDesc('ebay_created_at')
                ->orderByDesc('id')
                ->pluck('id')
                ->all();

            Sanctum::actingAs($leader);
            $actualIds = array_column(
                $this->getJson('/api/orders')->assertOk()->json('data.data'),
                'id',
            );

            $this->assertSame($expectedIds, $actualIds);
        }

        // Conflicting filters: group_leader + seller_id outside group returns 0 orders, while seller_stats keeps group scope.
        Sanctum::actingAs($leaderMulti);
        $outsideFilter = $this->getJson('/api/orders?seller_id='.$sellerOutside->id.'&no_printify=1')
            ->assertOk()
            ->json('data');
        $this->assertSame([], $outsideFilter['data']);
        $this->assertSame(0, $outsideFilter['summary']['total_orders']);
        $this->assertCount(1, $outsideFilter['seller_stats']); // only sellerInactiveA has no_printify=1 in groupA

        // group_leader + seller_id inside group narrows data + summary to that member.
        $insideFilter = $this->getJson('/api/orders?seller_id='.$sellerActiveA->id.'&from_date=2026-08-15&to_date=2026-08-15')
            ->assertOk()
            ->json('data');
        $this->assertSame(1, $insideFilter['total']);
        $this->assertSame('GL-ACT', $insideFilter['data'][0]['ebay_order_id']);
        $this->assertSame(['on_hold' => 1], $insideFilter['summary']['printify_status_counts']);
    }

    public function test_roleless_user_receives_empty_list_and_zero_summary_and_admin_trashed_works_with_deferred_join(): void
    {
        $admin = $this->createUserWithRole('admin');
        $roleless = User::factory()->create();

        $active = Order::create([
            'ebay_order_id' => 'TRASH-ACTIVE',
            'ebay_order_number' => 'TRASH-ACTIVE',
            'seller_id' => $admin->id,
            'ebay_created_at' => '2026-08-15 09:00:00',
        ]);
        $trashed = Order::create([
            'ebay_order_id' => 'TRASH-GONE',
            'ebay_order_number' => 'TRASH-GONE',
            'seller_id' => $admin->id,
            'ebay_created_at' => '2026-08-15 10:00:00',
        ]);
        OrderLineItem::create([
            'order_id' => $trashed->id,
            'transaction_id' => 'TX-TRASH',
            'quantity' => 2,
            'total_amount' => 70.00,
            'shipping_amount' => 7.00,
        ]);
        $trashed->forceFill(['deleted_by' => $admin->id])->save();
        $trashed->delete();

        Sanctum::actingAs($roleless);
        $rolelessRes = $this->getJson('/api/orders')->assertOk()->json('data');
        $this->assertSame([], $rolelessRes['data']);
        $this->assertSame(0, $rolelessRes['total']);
        $this->assertSame(0, $rolelessRes['summary']['total_orders']);
        $this->assertSame([], $rolelessRes['seller_stats']);

        Sanctum::actingAs($admin);
        $trashedRes = $this->getJson('/api/orders?trashed=only')->assertOk()->json('data');
        $this->assertSame(1, $trashedRes['total']);
        $this->assertSame($trashed->id, $trashedRes['data'][0]['id']);
        $this->assertNotSame($active->id, $trashedRes['data'][0]['id']);
        $this->assertSame($admin->id, $trashedRes['data'][0]['deleted_by']['id']);
        $this->assertSame(1, $trashedRes['summary']['total_orders']);
        $this->assertSame('70.00', $trashedRes['summary']['total_ebay_amount']);
    }

    public function test_sargable_date_boundaries_and_timezone_consistency(): void
    {
        config(['app.timezone' => 'Asia/Ho_Chi_Minh']);
        date_default_timezone_set('Asia/Ho_Chi_Minh');
        Carbon::setTestNow('2026-08-15 14:30:00');

        $admin = $this->createUserWithRole('admin');
        Sanctum::actingAs($admin);

        $beforeStart = $this->createOrderAt('BND-BEFORE', '2026-08-14 23:59:59', '2026-08-14 23:59:59', 10.00);
        $atStart = $this->createOrderAt('BND-START', '2026-08-15 00:00:00', '2026-08-15 00:00:00', 20.00);
        $atEnd = $this->createOrderAt('BND-END', '2026-08-15 23:59:59', '2026-08-15 23:59:59', 30.00);
        $afterEnd = $this->createOrderAt('BND-AFTER', '2026-08-16 00:00:00', '2026-08-16 00:00:00', 40.00);
        $nullPrintify = $this->createOrderAt('BND-NULL-PFY', '2026-08-15 12:00:00', null, 50.00);

        // Unfiltered orders_today must count exactly [2026-08-15 00:00:00, 2026-08-16 00:00:00).
        $todayPayload = $this->getJson('/api/orders')->assertOk()->json('data');
        $this->assertSame(5, $todayPayload['summary']['total_orders']);
        $this->assertSame(3, $todayPayload['summary']['orders_today']);

        // eBay date filter [2026-08-15, 2026-08-15]
        $ebayFiltered = $this->getJson('/api/orders?from_date=2026-08-15&to_date=2026-08-15')->assertOk()->json('data');
        $ebayIds = array_column($ebayFiltered['data'], 'id');
        $this->assertEqualsCanonicalizing([$atStart->id, $atEnd->id, $nullPrintify->id], $ebayIds);
        $this->assertNotContains($beforeStart->id, $ebayIds);
        $this->assertNotContains($afterEnd->id, $ebayIds);

        // Printify date filter [2026-08-15, 2026-08-15] excludes null + boundaries outside day.
        $printifyFiltered = $this->getJson('/api/orders?printify_from_date=2026-08-15&printify_to_date=2026-08-15')
            ->assertOk()
            ->json('data');
        $printifyIds = array_column($printifyFiltered['data'], 'id');
        $this->assertEqualsCanonicalizing([$atStart->id, $atEnd->id], $printifyIds);

        // daily-summary matches exact calendar day totals across boundaries.
        $daily = $this->getJson('/api/orders/daily-summary?from_date=2026-08-14&to_date=2026-08-16')
            ->assertOk()
            ->json('data');
        $this->assertSame([
            ['date' => '2026-08-14', 'orders_count' => 1, 'ebay_amount' => '10.00'],
            ['date' => '2026-08-15', 'orders_count' => 3, 'ebay_amount' => '100.00'],
            ['date' => '2026-08-16', 'orders_count' => 1, 'ebay_amount' => '40.00'],
        ], $daily);
    }

    public function test_search_filter_regression_with_joined_printify_orders(): void
    {
        $admin = $this->createUserWithRole('admin');
        $shop = $this->createShop();

        $matchByEbay = $this->createOrderWithDetails($admin->id, 'EBAY-MATCH-42', '2026-08-15 09:00:00', null, $shop->id, 'created');
        $matchByPrintify = $this->createOrderWithDetails($admin->id, 'EBAY-OTHER-99', '2026-08-15 10:00:00', null, $shop->id, 'fulfilled');
        $matchByPrintify->forceFill(['printify_order_id' => 'PFY-NEEDLE-777'])->save();
        $this->createOrderWithDetails($admin->id, 'EBAY-NO-MATCH', '2026-08-15 11:00:00', null, $shop->id, 'on_hold');

        Sanctum::actingAs($admin);

        $ebaySearch = $this->getJson('/api/orders?search=MATCH-42')->assertOk()->json('data');
        $this->assertSame([$matchByEbay->id], array_column($ebaySearch['data'], 'id'));
        $this->assertSame(['created' => 1], $ebaySearch['summary']['printify_status_counts']);

        $pfySearch = $this->getJson('/api/orders?search=NEEDLE-777')->assertOk()->json('data');
        $this->assertSame([$matchByPrintify->id], array_column($pfySearch['data'], 'id'));
        $this->assertSame(['fulfilled' => 1], $pfySearch['summary']['printify_status_counts']);
    }

    public function test_query_count_and_sql_shapes_confirm_optimizations(): void
    {
        $group = SalesGroup::create(['name' => 'Perf Group', 'platform' => 'ebay', 'status' => true]);
        $leader = $this->createUserWithRole('group_leader', ['sales_group_id' => $group->id]);
        $seller = $this->createUserWithRole('seller', ['sales_group_id' => $group->id]);
        $shop = $this->createShop();

        $this->createOrderWithDetails($leader->id, 'SQL-1', now()->toDateTimeString(), null, $shop->id, 'created');
        $this->createOrderWithDetails($seller->id, 'SQL-2', now()->toDateTimeString(), null, $shop->id, 'fulfilled');

        Sanctum::actingAs($leader);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson('/api/orders?from_date=2020-01-01&to_date=2030-01-01')->assertOk();

        $queries = array_map(
            static fn (array $entry): string => $entry['query'],
            DB::getQueryLog(),
        );
        DB::disableQueryLog();

        // Q3 duplicate line-item scan eliminated -> only 1 query touches order_line_items aggregate + 1 eager load.
        $lineItemAggQueries = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => str_contains($sql, 'order_line_items') && str_contains(strtolower($sql), 'sum('),
        ));
        $this->assertCount(1, $lineItemAggQueries);

        // Q6 duplicate COUNT(*) eliminated -> only 1 count(*) query (Q4 orders_today).
        $countQueries = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => str_contains(strtolower($sql), 'count(*) as aggregate'),
        ));
        $this->assertCount(1, $countQueries);

        // No non-SARGable strftime/DATE() in any WHERE clause.
        foreach ($queries as $sql) {
            $this->assertStringNotContainsStringIgnoringCase('strftime(', $sql);
        }

        // Group leader must not run correlated EXISTS subquery on users.
        $orderQueries = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => str_contains($sql, 'from "orders"'),
        ));
        foreach ($orderQueries as $sql) {
            $this->assertStringNotContainsStringIgnoringCase('exists (select', $sql);
        }

        // Deferred join: Step 1 selects orders.id with limit/offset, Step 2 fetches by orders.id in (...).
        $idPluckQueries = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => str_contains($sql, 'select "orders"."id"') && str_contains(strtolower($sql), 'limit '),
        ));
        $this->assertCount(1, $idPluckQueries);

        // Q5 locks printify_orders.order_id IS NOT NULL.
        $q5Queries = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => str_contains($sql, 'printify_orders') && str_contains(strtolower($sql), 'group by'),
        ));
        $this->assertCount(1, $q5Queries);
        $this->assertStringContainsString('"printify_orders"."order_id" is not null', strtolower($q5Queries[0]));

        // Empty match short-circuits Q2, Q4, Q5, Q7.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/orders?search=NO-MATCH-ANYWHERE')->assertOk();
        $emptyQueries = DB::getQueryLog();
        DB::disableQueryLog();

        // Only Sanctum/user auth + group_leader users + Q1 agg (no Q2/Q4/Q5/Q7).
        $emptyOrderQueries = array_values(array_filter(
            $emptyQueries,
            static fn (array $entry): bool => str_contains($entry['query'], '"orders"'),
        ));
        $this->assertCount(1, $emptyOrderQueries);
    }

    public function test_migration_rollback_reapply_and_sqlite_explain_uses_new_indexes(): void
    {
        $migration = require database_path('migrations/2026_12_07_000001_add_orders_index_performance_indexes.php');

        // Confirm clean rollback and clean reapply on SQLite.
        $migration->down();
        $migration->up();

        $ordersIndexes = collect(DB::select("PRAGMA index_list('orders')"))->pluck('name')->all();
        $oliIndexes = collect(DB::select("PRAGMA index_list('order_line_items')"))->pluck('name')->all();

        $this->assertContains('orders_deleted_ebay_created_idx', $ordersIndexes);
        $this->assertContains('orders_seller_deleted_ebay_created_idx', $ordersIndexes);
        $this->assertContains('oli_order_qty_total_ship_idx', $oliIndexes);

        $planLatest = collect(DB::select(
            'EXPLAIN QUERY PLAN SELECT orders.id FROM orders WHERE orders.deleted_at IS NULL ORDER BY orders.ebay_created_at DESC, orders.id DESC LIMIT 25'
        ))->pluck('detail')->implode(' | ');
        $this->assertStringContainsString('orders_deleted_ebay_created_idx', $planLatest);

        $planSeller = collect(DB::select(
            'EXPLAIN QUERY PLAN SELECT orders.id FROM orders WHERE orders.seller_id = 1 AND orders.deleted_at IS NULL AND orders.ebay_created_at >= "2026-08-01 00:00:00" ORDER BY orders.ebay_created_at DESC, orders.id DESC LIMIT 25'
        ))->pluck('detail')->implode(' | ');
        $this->assertStringContainsString('orders_seller_deleted_ebay_created_idx', $planSeller);

        $planLineItems = collect(DB::select(
            'EXPLAIN QUERY PLAN SELECT orders.seller_id, COUNT(DISTINCT orders.id), SUM(order_line_items.total_amount), SUM(order_line_items.shipping_amount), SUM(order_line_items.quantity) FROM orders LEFT JOIN order_line_items ON order_line_items.order_id = orders.id WHERE orders.deleted_at IS NULL GROUP BY orders.seller_id'
        ))->pluck('detail')->implode(' | ');
        $this->assertStringContainsString('oli_order_qty_total_ship_idx', $planLineItems);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createUserWithRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    private function createShop(): PrintifyShop
    {
        $account = PrintifyAccount::firstOrCreate(
            ['email' => 'opt-test@example.test'],
            ['api_key' => 'test-key', 'is_active' => true],
        );

        return PrintifyShop::firstOrCreate(
            ['printify_account_id' => $account->id, 'printify_shop_id' => 9001],
            ['title' => 'Opt Shop', 'is_active' => true, 'is_open' => true],
        );
    }

    /**
     * @param  list<array<string, mixed>>|null  $exportRows
     */
    public function test_orders_list_puts_latest_created_order_first_regardless_of_sale_date(): void
    {
        $admin = $this->createUserWithRole('admin');

        $importedFirst = $this->createOrderWithDetails($admin->id, 'SAME-DAY-A', '2026-12-15 16:11:21', null, null, null);
        $importedLater = $this->createOrderWithDetails($admin->id, 'SAME-DAY-B', '2026-12-15 01:42:26', null, null, null);
        $olderSaleImportedLast = $this->createOrderWithDetails($admin->id, 'PREV-DAY', '2026-12-14 23:59:59', null, null, null);

        Sanctum::actingAs($admin);

        $ids = array_column($this->getJson('/api/orders?per_page=25')->assertOk()->json('data.data'), 'id');

        $this->assertSame([$olderSaleImportedLast->id, $importedLater->id, $importedFirst->id], $ids);
    }

    public function test_queue_tabs_split_orders_by_printify_progress_and_report_counts(): void
    {
        $admin = $this->createUserWithRole('admin');
        $shop = $this->createShop();

        $neverPushed = $this->createOrderWithDetails($admin->id, 'Q-TODO', '2026-12-15 10:00:00', null, $shop->id, null);
        $pushFailed = $this->createOrderWithDetails($admin->id, 'Q-FAILED', '2026-12-14 10:00:00', null, $shop->id, null);
        $pushConflict = $this->createOrderWithDetails($admin->id, 'Q-CONFLICT', '2026-12-13 10:00:00', null, $shop->id, null);
        $pushQueued = $this->createOrderWithDetails($admin->id, 'Q-RUNNING', '2026-12-12 10:00:00', null, $shop->id, null);
        $this->createOrderWithDetails($admin->id, 'Q-DONE', '2026-12-11 10:00:00', null, $shop->id, 'pending');

        foreach ([[$pushFailed, 'failed'], [$pushConflict, 'conflict'], [$pushQueued, 'queued']] as [$order, $state]) {
            PrintifyOrder::create([
                'order_id' => $order->id,
                'printify_shop_id' => $shop->id,
                'ebay_order_number' => $order->ebay_order_number,
                'intent_state' => $state,
                'last_error' => $state === 'failed' ? 'Variant missing' : null,
            ]);
        }

        Sanctum::actingAs($admin);

        $idsFor = fn (string $queue) => array_column(
            $this->getJson('/api/orders?with_summary=0&queue='.$queue)->assertOk()->json('data.data'),
            'id',
        );

        $this->assertSame([$neverPushed->id], $idsFor('todo'));
        $this->assertSame([$pushConflict->id, $pushFailed->id], $idsFor('failed'));
        $this->assertSame([$pushQueued->id], $idsFor('running'));
        $this->assertCount(5, $idsFor('unknown-queue'));

        $this->getJson('/api/orders/queue-counts')
            ->assertOk()
            ->assertJsonPath('data', ['all' => 5, 'todo' => 1, 'failed' => 2, 'running' => 1]);

        $this->getJson('/api/orders/queue-counts?from_date=2026-12-14&to_date=2026-12-15')
            ->assertOk()
            ->assertJsonPath('data', ['all' => 2, 'todo' => 1, 'failed' => 1, 'running' => 0]);
    }

    public function test_import_batch_filter_lists_only_orders_from_that_upload(): void
    {
        $admin = $this->createUserWithRole('admin');
        $inUpload = $this->createOrderWithDetails($admin->id, 'B-IN', '2026-12-14 10:00:00', null, null, null);
        $this->createOrderWithDetails($admin->id, 'B-OUT', '2026-12-15 10:00:00', null, null, null);

        $batchId = DB::table('order_import_batches')->insertGetId([
            'created_by' => $admin->id,
            'source_filename' => 'upload.csv',
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('order_import_batch_items')->insert([
            'order_import_batch_id' => $batchId,
            'order_id' => $inUpload->id,
            'ebay_order_number' => 'B-IN',
            'outcome' => 'updated',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($admin);

        $ids = array_column(
            $this->getJson('/api/orders?with_summary=0&import_batch_id='.$batchId)->assertOk()->json('data.data'),
            'id',
        );

        $this->assertSame([$inUpload->id], $ids);
    }

    private function createOrderWithDetails(
        ?int $sellerId,
        string $ebayNumber,
        string $ebayCreatedAt,
        ?int $buyerId,
        ?int $shopId,
        ?string $printifyStatus,
        ?array $exportRows = null,
    ): Order {
        $order = Order::create([
            'ebay_order_id' => $ebayNumber,
            'ebay_order_number' => $ebayNumber,
            'buyer_id' => $buyerId,
            'seller_id' => $sellerId,
            'ebay_export_rows' => $exportRows,
            'ebay_created_at' => $ebayCreatedAt,
            'printify_created_at' => $printifyStatus !== null ? $ebayCreatedAt : null,
        ]);

        if ($printifyStatus !== null) {
            $order->forceFill(['printify_order_id' => 'pfy-'.$ebayNumber])->save();
        }

        OrderLineItem::create([
            'order_id' => $order->id,
            'transaction_id' => 'TX-'.$ebayNumber,
            'title' => 'Item '.$ebayNumber,
            'quantity' => 1,
            'total_amount' => 25.00,
            'shipping_amount' => 3.50,
        ]);

        if ($printifyStatus !== null && $shopId !== null) {
            PrintifyOrder::create([
                'order_id' => $order->id,
                'printify_shop_id' => $shopId,
                'printify_order_id' => 'pfy-'.$ebayNumber,
                'ebay_order_number' => $ebayNumber,
                'status' => $printifyStatus,
                'intent_state' => 'synced',
            ]);
        }

        return $order;
    }

    private function createOrderAt(
        string $ebayNumber,
        string $ebayCreatedAt,
        ?string $printifyCreatedAt,
        float $totalAmount,
    ): Order {
        $order = Order::create([
            'ebay_order_id' => $ebayNumber,
            'ebay_order_number' => $ebayNumber,
            'ebay_created_at' => $ebayCreatedAt,
            'printify_created_at' => $printifyCreatedAt,
        ]);

        OrderLineItem::create([
            'order_id' => $order->id,
            'transaction_id' => 'TX-'.$ebayNumber,
            'quantity' => 1,
            'total_amount' => $totalAmount,
            'shipping_amount' => 0,
        ]);

        return $order;
    }
}
