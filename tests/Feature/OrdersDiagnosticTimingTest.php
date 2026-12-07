<?php

// db-refresh-allow: fail-closed sqlite :memory: schema DDL under DatabaseTransactions

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderLineItem;
use App\Models\PrintifyAccount;
use App\Models\PrintifyOrder;
use App\Models\PrintifyShop;
use App\Models\SalesGroup;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrdersDiagnosticTimingTest extends TestCase
{
    use DatabaseTransactions;

    private const EXPECTED_CONTEXT_KEYS = [
        'request_id',
        'route',
        'status',
        'middleware_to_response_ms',
        'controller_total_ms',
        'filter_setup_ms',
        'q1_seller_stats_agg_ms',
        'q2_seller_stats_users_ms',
        'q3_summary_totals_ms',
        'q4_summary_orders_today_ms',
        'q5_summary_printify_status_ms',
        'q6_q7_paginate_eager_ms',
        'payload_to_array_ms',
        'response_json_build_ms',
        'role_bucket',
        'has_search',
        'has_seller_filter',
        'has_buyer_filter',
        'has_date_filter',
        'has_printify_date_filter',
        'has_no_printify_filter',
        'has_trashed_filter',
        'page',
        'per_page',
        'result_count',
    ];

    private const TIMING_KEYS = [
        'middleware_to_response_ms',
        'controller_total_ms',
        'filter_setup_ms',
        'q1_seller_stats_agg_ms',
        'q2_seller_stats_users_ms',
        'q3_summary_totals_ms',
        'q4_summary_orders_today_ms',
        'q5_summary_printify_status_ms',
        'q6_q7_paginate_eager_ms',
        'payload_to_array_ms',
        'response_json_build_ms',
    ];

    private string $logBasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureSqliteSchema();

        foreach (['admin', 'group_leader', 'seller'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'api']);
        }

        $this->logBasePath = sys_get_temp_dir().'/orders-diag-feature-'.uniqid('', true).'.log';
        config([
            'orders.diagnostic_timing.enabled' => false,
            'orders.diagnostic_timing.min_duration_ms' => 0,
            'orders.diagnostic_timing.channel' => 'orders_diagnostic',
            'logging.channels.orders_diagnostic.path' => $this->logBasePath,
            'logging.channels.orders_diagnostic.days' => 7,
            'logging.channels.orders_diagnostic.permission' => 0640,
        ]);
        Log::forgetChannel('orders_diagnostic');
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('orders_diagnostic');
        foreach ($this->diagnosticLogFiles() as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function ensureSqliteSchema(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            throw new \LogicException('OrdersDiagnosticTimingTest DDL only runs on sqlite.');
        }

        if (! Schema::hasTable('sales_groups')) {
            Schema::create('sales_groups', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('platform');
                $table->string('code')->nullable()->unique();
                $table->boolean('status')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table) {
                $table->id();
                $table->string('employee_code')->unique()->nullable();
                $table->string('username')->unique()->nullable();
                $table->string('name');
                $table->string('email')->unique();
                $table->timestamp('email_verified_at')->nullable();
                $table->string('password');
                $table->string('phone')->nullable();
                $table->string('avatar')->nullable();
                $table->boolean('status')->default(true);
                $table->foreignId('sales_group_id')->nullable()->constrained('sales_groups')->nullOnDelete();
                $table->rememberToken();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('personal_access_tokens')) {
            Schema::create('personal_access_tokens', function (Blueprint $table) {
                $table->id();
                $table->morphs('tokenable');
                $table->text('name');
                $table->string('token', 64)->unique();
                $table->text('abilities')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('permissions')) {
            Schema::create('permissions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('name');
                $table->string('guard_name');
                $table->timestamps();
                $table->unique(['name', 'guard_name']);
            });
        }

        if (! Schema::hasTable('roles')) {
            Schema::create('roles', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('name');
                $table->string('guard_name');
                $table->timestamps();
                $table->unique(['name', 'guard_name']);
            });
        }

        if (! Schema::hasTable('model_has_permissions')) {
            Schema::create('model_has_permissions', function (Blueprint $table) {
                $table->unsignedBigInteger('permission_id');
                $table->string('model_type');
                $table->unsignedBigInteger('model_id');
                $table->primary(['permission_id', 'model_id', 'model_type']);
            });
        }

        if (! Schema::hasTable('model_has_roles')) {
            Schema::create('model_has_roles', function (Blueprint $table) {
                $table->unsignedBigInteger('role_id');
                $table->string('model_type');
                $table->unsignedBigInteger('model_id');
                $table->primary(['role_id', 'model_id', 'model_type']);
            });
        }

        if (! Schema::hasTable('role_has_permissions')) {
            Schema::create('role_has_permissions', function (Blueprint $table) {
                $table->unsignedBigInteger('permission_id');
                $table->unsignedBigInteger('role_id');
                $table->primary(['permission_id', 'role_id']);
            });
        }

        if (! Schema::hasTable('printify_accounts')) {
            Schema::create('printify_accounts', function (Blueprint $table) {
                $table->id();
                $table->string('email')->unique();
                $table->text('api_key');
                $table->boolean('is_active')->default(true);
                $table->foreignId('key_rotated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('key_rotated_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('printify_shops')) {
            Schema::create('printify_shops', function (Blueprint $table) {
                $table->id();
                $table->foreignId('printify_account_id')->nullable()->constrained('printify_accounts')->nullOnDelete();
                $table->unsignedBigInteger('printify_shop_id')->unique();
                $table->string('title');
                $table->boolean('is_active')->default(true);
                $table->boolean('is_open')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('printify_shop_user')) {
            Schema::create('printify_shop_user', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('printify_shop_id')->constrained()->cascadeOnDelete();
                $table->boolean('is_default')->default(false);
                $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('assigned_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('orders')) {
            Schema::create('orders', function (Blueprint $table) {
                $table->id();
                $table->string('ebay_order_id')->unique();
                $table->string('ebay_order_number')->nullable()->unique();
                $table->json('ebay_export_rows')->nullable();
                $table->string('ebay_buyer_username')->nullable();
                $table->string('ebay_buyer_name')->nullable();
                $table->string('ebay_buyer_email')->nullable();
                $table->foreignId('buyer_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('seller_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('synced_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('ebay_created_at');
                $table->timestamp('printify_created_at')->nullable();
                $table->string('printify_order_id')->nullable();
                $table->softDeletes();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('order_line_items')) {
            Schema::create('order_line_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('order_id')->constrained()->cascadeOnDelete();
                $table->string('transaction_id')->nullable();
                $table->string('fallback_identity')->nullable();
                $table->string('item_number')->nullable();
                $table->string('title')->nullable();
                $table->string('custom_label')->nullable();
                $table->text('variation')->nullable();
                $table->unsignedInteger('quantity');
                $table->decimal('unit_price', 12, 2)->nullable();
                $table->string('currency', 3)->default('USD');
                $table->json('ebay_raw')->nullable();
                $table->decimal('shipping_amount', 12, 2)->nullable();
                $table->decimal('total_amount', 12, 2)->nullable();
                $table->string('shipping_service')->nullable();
                $table->string('tracking_number')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('printify_orders')) {
            Schema::create('printify_orders', function (Blueprint $table) {
                $table->id();
                $table->foreignId('order_id')->nullable()->unique()->constrained()->nullOnDelete();
                $table->foreignId('printify_shop_id')->constrained()->cascadeOnDelete();
                $table->string('printify_order_id')->nullable();
                $table->string('ebay_order_number')->nullable();
                $table->string('status')->nullable();
                $table->string('intent_state')->default('synced');
                $table->boolean('has_conflict')->default(false);
                $table->string('last_error', 500)->nullable();
                $table->string('attempt_key')->nullable();
                $table->timestamp('synced_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function test_group_1_flag_off_default_is_strict_noop(): void
    {
        $this->assertFalse(config('orders.diagnostic_timing.enabled'));

        $admin = $this->createUserWithRole('admin');
        $this->seedOrderGraph($admin->id, 'ORD-OFF-1', 'created');
        Sanctum::actingAs($admin);

        $baseline = $this->getJson('/api/orders')->assertOk();
        $withSpoofedHeader = $this->withHeaders([
            'X-Request-Id' => 'client-spoofed-off',
        ])->getJson('/api/orders')->assertOk();

        $this->assertSame($baseline->json(), $withSpoofedHeader->json());
        $this->assertFalse($baseline->headers->has('X-Request-Id'));
        $this->assertFalse($withSpoofedHeader->headers->has('X-Request-Id'));
        $this->assertSame([], $this->diagnosticLogFiles());
    }

    public function test_group_2_flag_on_logs_valid_json_timings_allowlist_and_permissions(): void
    {
        config(['orders.diagnostic_timing.enabled' => true]);
        Log::forgetChannel('orders_diagnostic');

        $admin = $this->createUserWithRole('admin');
        $this->seedOrderGraph($admin->id, 'ORD-ON-1', 'on_hold');
        $this->seedOrderGraph($admin->id, 'ORD-ON-2', 'fulfilled');
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/orders?page=1&per_page=1')->assertOk();
        $this->assertUuidV4($response->headers->get('X-Request-Id'));

        $files = $this->diagnosticLogFiles();
        $this->assertCount(1, $files);
        $this->assertSame(0640, fileperms($files[0]) & 0777);

        $records = $this->readDiagnosticRecords();
        $this->assertCount(1, $records);
        $record = $records[0];

        $this->assertSame('orders.index.timing', $record['message']);
        $this->assertSame('orders_diagnostic', $record['channel']);

        $context = $record['context'];
        $this->assertEqualsCanonicalizing(self::EXPECTED_CONTEXT_KEYS, array_keys($context));
        $this->assertUuidV4($context['request_id']);
        $this->assertSame('/api/orders', $context['route']);
        $this->assertSame(200, $context['status']);
        $this->assertSame('admin', $context['role_bucket']);
        $this->assertSame(1, $context['page']);
        $this->assertSame(1, $context['per_page']);
        $this->assertSame(1, $context['result_count']);

        foreach (self::TIMING_KEYS as $timingKey) {
            $this->assertTrue(is_int($context[$timingKey]) || is_float($context[$timingKey]), "{$timingKey} must be numeric");
            $this->assertGreaterThanOrEqual(0.0, (float) $context[$timingKey], "{$timingKey} must be >= 0");
        }
        $this->assertGreaterThanOrEqual($context['controller_total_ms'], $context['middleware_to_response_ms']);

        // min_duration_ms gate suppresses fast requests when raised high.
        config(['orders.diagnostic_timing.min_duration_ms' => 999999]);
        $this->getJson('/api/orders')->assertOk();
        $this->assertCount(1, $this->readDiagnosticRecords());

        // 403 early return on trashed=only by seller still emits valid diagnostic log at min_duration_ms=0.
        config(['orders.diagnostic_timing.min_duration_ms' => 0]);
        $seller = $this->createUserWithRole('seller');
        Sanctum::actingAs($seller);
        $this->getJson('/api/orders?trashed=only')->assertForbidden();

        $records = $this->readDiagnosticRecords();
        $this->assertCount(2, $records);
        $this->assertSame(403, $records[1]['context']['status']);
        $this->assertSame('seller', $records[1]['context']['role_bucket']);
        $this->assertTrue($records[1]['context']['has_trashed_filter']);
        $this->assertSame(0, $records[1]['context']['result_count']);
    }

    public function test_group_3_output_contract_parity_between_flag_off_and_flag_on_across_roles(): void
    {
        $groupA = SalesGroup::create(['name' => 'Group A', 'platform' => 'ebay', 'status' => true]);
        $groupB = SalesGroup::create(['name' => 'Group B', 'platform' => 'ebay', 'status' => true]);

        $admin = $this->createUserWithRole('admin');
        $leader = $this->createUserWithRole('group_leader', ['sales_group_id' => $groupA->id]);
        $sellerInA = $this->createUserWithRole('seller', ['sales_group_id' => $groupA->id]);
        $sellerInB = $this->createUserWithRole('seller', ['sales_group_id' => $groupB->id]);

        $this->seedOrderGraph($leader->id, 'ORD-PARITY-L', 'created');
        $this->seedOrderGraph($sellerInA->id, 'ORD-PARITY-A1', 'on_hold');
        $this->seedOrderGraph($sellerInA->id, 'ORD-PARITY-A2', null);
        $this->seedOrderGraph($sellerInB->id, 'ORD-PARITY-B', 'fulfilled');
        $this->seedOrderGraph(null, 'ORD-PARITY-NULL', null);
        $trashed = $this->seedOrderGraph($admin->id, 'ORD-PARITY-TRASH', null);
        $trashed->forceFill(['deleted_at' => now()])->save();

        $cases = [
            ['user' => $admin, 'uri' => '/api/orders?per_page=2&page=1'],
            ['user' => $admin, 'uri' => '/api/orders?trashed=only'],
            ['user' => $leader, 'uri' => '/api/orders?per_page=2&page=1'],
            ['user' => $sellerInA, 'uri' => '/api/orders?per_page=2&page=1'],
            ['user' => $sellerInA, 'uri' => '/api/orders?trashed=only'],
        ];

        foreach ($cases as $case) {
            Sanctum::actingAs($case['user']);

            config(['orders.diagnostic_timing.enabled' => false]);
            $offResponse = $this->getJson($case['uri']);

            config(['orders.diagnostic_timing.enabled' => true]);
            $onResponse = $this->getJson($case['uri']);

            $this->assertSame($offResponse->status(), $onResponse->status());
            $this->assertSame($offResponse->json(), $onResponse->json());
        }
    }

    public function test_group_4_privacy_and_anti_spoofing(): void
    {
        config(['orders.diagnostic_timing.enabled' => true]);
        Log::forgetChannel('orders_diagnostic');

        Role::firstOrCreate(['name' => 'vip_secret_custom_role', 'guard_name' => 'api']);
        $customUser = User::factory()->create([
            'name' => 'Sensitive User Name',
            'email' => 'secret-user@private.test',
        ]);
        $customUser->assignRole('vip_secret_custom_role');
        $plainTextToken = $customUser->createToken('diag-test')->plainTextToken;

        $this->seedOrderGraph($customUser->id, 'SECRET-EBAY-ORDER-999', 'created', [
            'ebay_buyer_name' => 'Secret Buyer Person',
            'ebay_buyer_email' => 'secret-buyer@private.test',
            'ebay_export_rows' => [['Item Title' => 'Ultra Private Item Title']],
        ]);

        $customResponse = $this->withHeaders([
            'Authorization' => 'Bearer '.$plainTextToken,
            'Cookie' => 'session_secret=super-secret-cookie',
            'X-Request-Id' => 'client-spoofed-id',
        ])->getJson('/api/orders?buyer_id=999&seller_id=999&from_date=2026-08-01&no_printify=1');

        $customResponse->assertOk();
        $customHeaderId = $customResponse->headers->get('X-Request-Id');
        $this->assertUuidV4($customHeaderId);
        $this->assertNotSame('client-spoofed-id', $customHeaderId);

        // Pre-existing unqualified printify_order_id in OrderController::applyOrderFilters fails with 500 when
        // summaryStatsFor joins printify_orders; keep query semantics untouched and prove ?search= never leaks.
        $searchResponse = $this->withHeaders([
            'Authorization' => 'Bearer '.$plainTextToken,
            'Cookie' => 'session_secret=super-secret-cookie',
            'X-Request-Id' => 'client-spoofed-search',
        ])->getJson('/api/orders?search=pii-secret-term');

        $searchResponse->assertStatus(500);
        $searchHeaderId = $searchResponse->headers->get('X-Request-Id');
        $this->assertUuidV4($searchHeaderId);
        $this->assertNotSame('client-spoofed-search', $searchHeaderId);

        $admin = $this->createUserWithRole('admin');
        Sanctum::actingAs($admin);
        $this->getJson('/api/orders')->assertOk();

        $rawLog = $this->readRawDiagnosticLog();
        foreach ([
            $plainTextToken,
            'Bearer',
            'super-secret-cookie',
            'client-spoofed-id',
            'client-spoofed-search',
            'pii-secret-term',
            'secret-user@private.test',
            'Sensitive User Name',
            'vip_secret_custom_role',
            'SECRET-EBAY-ORDER-999',
            'Secret Buyer Person',
            'secret-buyer@private.test',
            'Ultra Private Item Title',
            'SELECT',
            'order_line_items',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $rawLog);
        }

        $records = $this->readDiagnosticRecords();
        $this->assertCount(3, $records);

        $customContext = $records[0]['context'];
        $this->assertSame($customHeaderId, $customContext['request_id']);
        $this->assertNotSame('client-spoofed-id', $customContext['request_id']);
        $this->assertSame('/api/orders', $customContext['route']);
        $this->assertSame(200, $customContext['status']);
        $this->assertSame('other', $customContext['role_bucket']);
        $this->assertFalse($customContext['has_search']);
        $this->assertTrue($customContext['has_seller_filter']);
        $this->assertTrue($customContext['has_buyer_filter']);
        $this->assertTrue($customContext['has_date_filter']);
        $this->assertTrue($customContext['has_no_printify_filter']);
        $this->assertFalse($customContext['has_printify_date_filter']);
        $this->assertFalse($customContext['has_trashed_filter']);

        $searchContext = $records[1]['context'];
        $this->assertSame($searchHeaderId, $searchContext['request_id']);
        $this->assertNotSame('client-spoofed-search', $searchContext['request_id']);
        $this->assertSame('/api/orders', $searchContext['route']);
        $this->assertSame(500, $searchContext['status']);
        $this->assertSame('other', $searchContext['role_bucket']);
        $this->assertTrue($searchContext['has_search']);
        $this->assertFalse($searchContext['has_seller_filter']);
        $this->assertFalse($searchContext['has_buyer_filter']);
        $this->assertFalse($searchContext['has_date_filter']);
        $this->assertFalse($searchContext['has_printify_date_filter']);
        $this->assertFalse($searchContext['has_no_printify_filter']);
        $this->assertFalse($searchContext['has_trashed_filter']);
    }

    public function test_group_5_logger_exception_never_breaks_orders_index(): void
    {
        config(['orders.diagnostic_timing.enabled' => true]);

        $admin = $this->createUserWithRole('admin');
        $order = $this->seedOrderGraph($admin->id, 'ORD-LOG-ERR-1', 'created');
        Sanctum::actingAs($admin);

        config(['orders.diagnostic_timing.enabled' => false]);
        $baselinePayload = $this->getJson('/api/orders')->assertOk()->json();

        config(['orders.diagnostic_timing.enabled' => true]);
        $failingLogger = Mockery::mock(LoggerInterface::class);
        $failingLogger->shouldReceive('info')->once()->andThrow(new RuntimeException('Disk full'));
        Log::extend('throwing_diag', fn () => $failingLogger);
        config(['logging.channels.orders_diagnostic' => ['driver' => 'throwing_diag']]);
        Log::forgetChannel('orders_diagnostic');

        $response = $this->getJson('/api/orders');

        $response->assertOk();
        $this->assertSame($baselinePayload, $response->json());
        $this->assertSame($order->id, $response->json('data.data.0.id'));
    }

    public function test_group_5_real_db_exception_propagates_without_leaking_sql_or_bindings(): void
    {
        config(['orders.diagnostic_timing.enabled' => true]);
        Log::forgetChannel('orders_diagnostic');

        $admin = $this->createUserWithRole('admin');
        Sanctum::actingAs($admin);

        // Drop a joined table on sqlite :memory: to trigger a real QueryException inside OrderController::index.
        Schema::drop('order_line_items');

        $handled = $this->getJson('/api/orders?search=secret-sql-bind-value');
        $handled->assertStatus(500);
        $handledHeaderId = $handled->headers->get('X-Request-Id');
        $this->assertUuidV4($handledHeaderId);

        $this->withoutExceptionHandling();
        try {
            $this->getJson('/api/orders?search=secret-sql-bind-value');
            $this->fail('Expected QueryException to propagate.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('order_line_items', $e->getMessage());
        }

        $rawLog = $this->readRawDiagnosticLog();
        foreach (['SQLSTATE', 'order_line_items', 'secret-sql-bind-value', 'SELECT'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $rawLog);
        }

        $records = $this->readDiagnosticRecords();
        $this->assertCount(2, $records);
        $this->assertSame($handledHeaderId, $records[0]['context']['request_id']);
        $this->assertSame(500, $records[0]['context']['status']);
        $this->assertSame(500, $records[1]['context']['status']);
        $this->assertUuidV4($records[1]['context']['request_id']);
        $this->assertEqualsCanonicalizing(self::EXPECTED_CONTEXT_KEYS, array_keys($records[1]['context']));
    }

    public function test_group_6_id_correlation_matches_response_header_one_to_one(): void
    {
        config(['orders.diagnostic_timing.enabled' => true]);
        Log::forgetChannel('orders_diagnostic');

        $admin = $this->createUserWithRole('admin');
        $this->seedOrderGraph($admin->id, 'ORD-CORR-1', 'created');
        Sanctum::actingAs($admin);

        $firstResponse = $this->getJson('/api/orders')->assertOk();
        $secondResponse = $this->withHeaders([
            'X-Request-Id' => 'spoofed-header-val',
        ])->getJson('/api/orders')->assertOk();

        $firstHeaderId = $firstResponse->headers->get('X-Request-Id');
        $secondHeaderId = $secondResponse->headers->get('X-Request-Id');

        $this->assertUuidV4($firstHeaderId);
        $this->assertUuidV4($secondHeaderId);
        $this->assertNotSame($firstHeaderId, $secondHeaderId);
        $this->assertNotSame('spoofed-header-val', $secondHeaderId);

        $records = $this->readDiagnosticRecords();
        $this->assertCount(2, $records);
        $this->assertSame($firstHeaderId, $records[0]['context']['request_id']);
        $this->assertSame($secondHeaderId, $records[1]['context']['request_id']);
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function seedOrderGraph(?int $sellerId, string $ebayNumber, ?string $printifyStatus, array $overrides = []): Order
    {
        $order = Order::create(array_merge([
            'ebay_order_id' => $ebayNumber,
            'ebay_order_number' => $ebayNumber,
            'seller_id' => $sellerId,
            'ebay_created_at' => now(),
            'printify_order_id' => $printifyStatus !== null ? 'pfy-'.$ebayNumber : null,
            'printify_created_at' => $printifyStatus !== null ? now() : null,
        ], $overrides));

        OrderLineItem::create([
            'order_id' => $order->id,
            'transaction_id' => 'TX-'.$ebayNumber,
            'title' => 'Item '.$ebayNumber,
            'quantity' => 2,
            'total_amount' => 45.50,
            'shipping_amount' => 5.50,
        ]);

        if ($printifyStatus !== null) {
            $account = PrintifyAccount::firstOrCreate(
                ['email' => 'diag-printify@example.test'],
                ['api_key' => 'test-key', 'is_active' => true],
            );
            $shop = PrintifyShop::firstOrCreate(
                ['printify_account_id' => $account->id, 'printify_shop_id' => 777],
                ['title' => 'Diag Shop', 'is_active' => true, 'is_open' => true],
            );

            PrintifyOrder::create([
                'order_id' => $order->id,
                'printify_shop_id' => $shop->id,
                'printify_order_id' => 'pfy-'.$ebayNumber,
                'ebay_order_number' => $ebayNumber,
                'status' => $printifyStatus,
                'intent_state' => 'synced',
            ]);
        }

        return $order;
    }

    /**
     * @return list<string>
     */
    private function diagnosticLogFiles(): array
    {
        $info = pathinfo($this->logBasePath);
        $pattern = $info['dirname'].'/'.$info['filename'].'*';
        $matches = glob($pattern);

        return is_array($matches) ? array_values($matches) : [];
    }

    private function readRawDiagnosticLog(): string
    {
        $content = '';
        foreach ($this->diagnosticLogFiles() as $file) {
            $content .= (string) file_get_contents($file);
        }

        return $content;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readDiagnosticRecords(): array
    {
        $records = [];
        foreach ($this->diagnosticLogFiles() as $file) {
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (! is_array($lines)) {
                continue;
            }
            foreach ($lines as $line) {
                $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                $this->assertIsArray($decoded);
                $records[] = $decoded;
            }
        }

        return $records;
    }

    private function assertUuidV4(?string $value): void
    {
        $this->assertIsString($value);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $value,
        );
    }
}
