<?php

namespace Tests\Feature;

use App\Jobs\EnsurePrintifyAccountDefaultSkusJob;
use App\Models\Order;
use App\Models\OrderLineItem;
use App\Models\PrintifyAccount;
use App\Models\SalesGroup;
use App\Models\User;
use App\Services\Orders\OrderIndexQueryService;
use App\Services\Orders\OrderIndexTimingTracker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PDOException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrderSummarySplitTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() === 'sqlite' && ! Schema::hasTable('orders')) {
            Artisan::call('migrate');
        }
    }

    private function createUserWithRole(?string $roleName, ?int $salesGroupId = null): User
    {
        $user = User::factory()->create([
            'sales_group_id' => $salesGroupId,
        ]);

        if ($roleName !== null) {
            Role::findOrCreate($roleName, 'api');
            $user->assignRole($roleName);
        }

        return $user;
    }

    private function seedOrder(
        ?User $seller,
        string $ebayOrderId,
        string $ebayCreatedAt,
        string $totalAmount = '10.00',
        int $quantity = 1,
        string $shippingAmount = '2.50',
        ?string $printifyOrderId = null,
    ): Order {
        $order = Order::create([
            'seller_id' => $seller?->id,
            'ebay_order_id' => $ebayOrderId,
            'ebay_order_number' => 'NUM-'.$ebayOrderId,
            'ebay_created_at' => $ebayCreatedAt,
            'printify_order_id' => $printifyOrderId,
        ]);

        OrderLineItem::create([
            'order_id' => $order->id,
            'title' => 'Item '.$ebayOrderId,
            'quantity' => $quantity,
            'total_amount' => $totalAmount,
            'shipping_amount' => $shippingAmount,
            'transaction_id' => 'TX-'.$ebayOrderId,
        ]);

        return $order;
    }

    public function test_default_orders_index_preserves_legacy_contract_with_summary(): void
    {
        $admin = $this->createUserWithRole('admin');
        $seller = $this->createUserWithRole('seller');
        $this->seedOrder($seller, 'EBAY-LEG-1', '2026-12-07 10:00:00', '25.50', 2, '3.00');

        Sanctum::actingAs($admin);

        $defaultRes = $this->getJson('/api/orders?page=1&per_page=10')->assertOk();
        $explicitRes = $this->getJson('/api/orders?page=1&per_page=10&with_summary=1')->assertOk();

        $defaultData = $defaultRes->json('data');
        $explicitData = $explicitRes->json('data');

        $this->assertArrayHasKey('data', $defaultData);
        $this->assertArrayHasKey('seller_stats', $defaultData);
        $this->assertArrayHasKey('summary', $defaultData);
        $this->assertArrayHasKey('total', $defaultData);
        $this->assertArrayHasKey('current_page', $defaultData);
        $this->assertArrayHasKey('last_page', $defaultData);
        $this->assertSame($defaultData['summary'], $explicitData['summary']);
        $this->assertSame($defaultData['seller_stats'], $explicitData['seller_stats']);
    }

    public function test_with_summary_zero_skips_q1_through_q5_and_returns_exact_paginator(): void
    {
        $admin = $this->createUserWithRole('admin');
        $sellerA = $this->createUserWithRole('seller');
        $sellerB = $this->createUserWithRole('seller');
        $this->seedOrder($sellerA, 'EBAY-WS-1', '2026-12-07 10:00:00', '15.00', 1, '2.00');
        $this->seedOrder($sellerB, 'EBAY-WS-2', '2026-12-07 11:00:00', '20.00', 2, '3.00');

        Sanctum::actingAs($admin);

        $fullRes = $this->getJson('/api/orders?page=1&per_page=1')->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $listOnlyRes = $this->getJson('/api/orders?page=1&per_page=1&with_summary=0')->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $listOnlyData = $listOnlyRes->json('data');
        $this->assertArrayHasKey('data', $listOnlyData);
        $this->assertArrayNotHasKey('seller_stats', $listOnlyData);
        $this->assertArrayNotHasKey('summary', $listOnlyData);
        $this->assertSame($fullRes->json('data.total'), $listOnlyData['total']);
        $this->assertSame($fullRes->json('data.data.0.id'), $listOnlyData['data'][0]['id']);

        foreach ($queries as $entry) {
            $sql = strtolower((string) ($entry['query'] ?? ''));
            if (str_contains($sql, 'group by')) {
                $this->fail('with_summary=0 must not execute aggregate GROUP BY queries: '.$sql);
            }
            if (str_contains($sql, 'join') && (str_contains($sql, 'order_line_items') || str_contains($sql, 'printify_orders'))) {
                $this->fail('with_summary=0 must not join order_line_items or printify_orders: '.$sql);
            }
        }
    }

    public function test_orders_summary_endpoint_matches_default_index_across_roles_and_filters(): void
    {
        $group = SalesGroup::create(['name' => 'Group A', 'platform' => 'ebay']);
        $admin = $this->createUserWithRole('admin');
        $leader = $this->createUserWithRole('group_leader', $group->id);
        $sellerInGroup = $this->createUserWithRole('seller', $group->id);
        $sellerOutside = $this->createUserWithRole('seller');
        $roleless = $this->createUserWithRole(null);

        $this->seedOrder($leader, 'EBAY-SUM-1', '2026-12-07 09:00:00', '10.00', 1, '1.00');
        $this->seedOrder($sellerInGroup, 'EBAY-SUM-2', '2026-12-07 10:00:00', '30.00', 3, '4.00');
        $this->seedOrder($sellerOutside, 'EBAY-SUM-3', '2026-12-06 10:00:00', '50.00', 2, '5.00');

        foreach ([$admin, $leader, $sellerInGroup, $roleless] as $actor) {
            Sanctum::actingAs($actor);

            $indexRes = $this->getJson('/api/orders?from_date=2026-12-06&to_date=2026-12-07')->assertOk();
            $summaryRes = $this->getJson('/api/orders/summary?from_date=2026-12-06&to_date=2026-12-07')->assertOk();

            $this->assertSame($indexRes->json('data.seller_stats'), $summaryRes->json('data.seller_stats'));
            $this->assertSame($indexRes->json('data.summary'), $summaryRes->json('data.summary'));
        }

        // Non-admin trashed=only must return 403 on /api/orders/summary as well.
        Sanctum::actingAs($sellerInGroup);
        $this->getJson('/api/orders/summary?trashed=only')->assertForbidden();

        Sanctum::actingAs($admin);
        $this->getJson('/api/orders/summary?trashed=only')->assertOk();
    }

    public function test_diagnostic_timing_logs_allowlisted_summary_route_and_zero_agg_for_with_summary_zero(): void
    {
        Config::set('orders.diagnostic_timing.enabled', true);
        Config::set('orders.diagnostic_timing.min_duration_ms', 0);

        $records = [];
        $loggerMock = Mockery::mock();
        $loggerMock->shouldReceive('info')->andReturnUsing(function (string $message, array $context) use (&$records): void {
            $records[] = ['message' => $message, 'context' => $context];
        });
        Log::shouldReceive('channel')->with('orders_diagnostic')->andReturn($loggerMock);

        $admin = $this->createUserWithRole('admin');
        $seller = $this->createUserWithRole('seller');
        $this->seedOrder($seller, 'EBAY-DIAG-1', '2026-12-07 10:00:00', '12.00', 1, '1.50');

        Sanctum::actingAs($admin);
        $this->getJson('/api/orders/summary')->assertOk();
        $this->getJson('/api/orders?with_summary=0')->assertOk();

        $this->assertCount(2, $records);
        $this->assertSame('/api/orders/summary', $records[0]['context']['route']);
        $this->assertSame('/api/orders', $records[1]['context']['route']);
        $this->assertSame(0.0, (float) $records[1]['context']['q1_seller_stats_agg_ms']);
        $this->assertSame(0.0, (float) $records[1]['context']['q3_summary_totals_ms']);
        $this->assertSame(0.0, (float) $records[1]['context']['q4_summary_orders_today_ms']);
        $this->assertSame(0.0, (float) $records[1]['context']['q5_summary_printify_status_ms']);

        foreach (OrderIndexTimingTracker::PHASE_KEYS as $phase) {
            $this->assertArrayHasKey($phase.'_ms', $records[0]['context']);
            $this->assertArrayHasKey($phase.'_ms', $records[1]['context']);
        }
    }

    public function test_statement_timeout_query_exception_returns_http_504_without_leaking_sql(): void
    {
        $admin = $this->createUserWithRole('admin');
        Sanctum::actingAs($admin);

        $pdoException = new PDOException('SQLSTATE[70100]: 1969 Query execution was interrupted (max_statement_time exceeded)', 70100);
        $pdoException->errorInfo = ['70100', 1969, 'Query execution was interrupted (max_statement_time exceeded)'];
        $timeoutException = new QueryException('mysql', 'SET STATEMENT max_statement_time=10 FOR SELECT secret_sql', ['secret_bind'], $pdoException);

        $serviceMock = Mockery::mock(OrderIndexQueryService::class)->makePartial();
        $serviceMock->shouldReceive('aggregateSellerRows')->andThrow($timeoutException);
        $this->app->instance(OrderIndexQueryService::class, $serviceMock);

        $res = $this->getJson('/api/orders/summary')->assertStatus(504);
        $res->assertJson([
            'status' => 'error',
            'message' => OrderIndexQueryService::STATEMENT_TIMEOUT_MESSAGE,
        ]);
        $this->assertStringNotContainsString('secret_sql', $res->getContent());
        $this->assertStringNotContainsString('secret_bind', $res->getContent());
    }

    public function test_query_service_helpers_build_timeout_sql_and_parse_with_summary_flag(): void
    {
        $service = new OrderIndexQueryService();

        $this->assertSame(
            'SET STATEMENT max_statement_time=10 FOR SELECT 1',
            $service->buildTimeoutSql('SELECT 1'),
        );

        $this->assertTrue($service->shouldIncludeSummary(Request::create('/api/orders', 'GET')));
        $this->assertTrue($service->shouldIncludeSummary(Request::create('/api/orders', 'GET', ['with_summary' => '1'])));
        $this->assertTrue($service->shouldIncludeSummary(Request::create('/api/orders', 'GET', ['with_summary' => 'true'])));
        $this->assertTrue($service->shouldIncludeSummary(Request::create('/api/orders', 'GET', ['with_summary' => ''])));
        $this->assertFalse($service->shouldIncludeSummary(Request::create('/api/orders', 'GET', ['with_summary' => '0'])));
        $this->assertFalse($service->shouldIncludeSummary(Request::create('/api/orders', 'GET', ['with_summary' => 'false'])));
    }

    public function test_summary_covering_indexes_migration_up_and_down_are_reversible(): void
    {
        $migration = require database_path('migrations/2026_12_08_000001_add_orders_summary_covering_indexes.php');

        $orderIndexes = array_column(DB::select("PRAGMA index_list('orders')"), 'name');
        $this->assertContains('orders_deleted_seller_idx', $orderIndexes);

        $migration->down();

        $orderIndexesAfterDown = array_column(DB::select("PRAGMA index_list('orders')"), 'name');
        $this->assertNotContains('orders_deleted_seller_idx', $orderIndexesAfterDown);

        $migration->up();

        $orderIndexesAfterUp = array_column(DB::select("PRAGMA index_list('orders')"), 'name');
        $this->assertContains('orders_deleted_seller_idx', $orderIndexesAfterUp);
    }

    public function test_printify_order_status_index_migration_and_1176_helper(): void
    {
        $migration = require database_path('migrations/2026_12_08_000002_add_printify_orders_order_status_index.php');

        $indexes = array_column(DB::select("PRAGMA index_list('printify_orders')"), 'name');
        $this->assertContains('printify_orders_order_status_idx', $indexes);

        $migration->down();
        $indexesAfterDown = array_column(DB::select("PRAGMA index_list('printify_orders')"), 'name');
        $this->assertNotContains('printify_orders_order_status_idx', $indexesAfterDown);

        $migration->up();
        $indexesAfterUp = array_column(DB::select("PRAGMA index_list('printify_orders')"), 'name');
        $this->assertContains('printify_orders_order_status_idx', $indexesAfterUp);

        $service = new OrderIndexQueryService();
        $pdo1176 = new PDOException('Key does not exist', 42000);
        $pdo1176->errorInfo = ['42000', 1176, "Key 'printify_orders_order_status_idx' doesn't exist"];
        $this->assertTrue($service->isMissingIndexException(new QueryException('mysql', 'SELECT 1', [], $pdo1176)));

        $pdo1969 = new PDOException('Timeout', 70100);
        $pdo1969->errorInfo = ['70100', 1969, 'Query execution was interrupted'];
        $this->assertFalse($service->isMissingIndexException(new QueryException('mysql', 'SELECT 1', [], $pdo1969)));
    }

    public function test_printify_sync_shops_command_does_not_dispatch_default_sku_job(): void
    {
        Bus::fake([EnsurePrintifyAccountDefaultSkusJob::class]);
        Config::set('services.printify.base_url', 'https://printify.test/v1');

        PrintifyAccount::create([
            'email' => 'sync-test@example.com',
            'api_token' => 'test-token',
            'is_active' => true,
        ]);

        Http::fake([
            'printify.test/v1/shops.json' => Http::response([
                ['id' => 90909, 'title' => 'Test Shop'],
            ]),
        ]);

        $this->artisan('printify:sync-shops')->assertSuccessful();
        Bus::assertNotDispatched(EnsurePrintifyAccountDefaultSkusJob::class);
    }
}
