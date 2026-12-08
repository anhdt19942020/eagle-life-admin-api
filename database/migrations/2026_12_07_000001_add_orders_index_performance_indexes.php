<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ORDERS_DELETED_CREATED_INDEX = 'orders_deleted_ebay_created_idx';

    private const ORDERS_SELLER_DELETED_CREATED_INDEX = 'orders_seller_deleted_ebay_created_idx';

    private const OLI_COVERING_INDEX = 'oli_order_qty_total_ship_idx';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if ($this->supportsOnlineDdl()) {
            $grammar = DB::connection()->getQueryGrammar();
            $ordersTable = $grammar->wrapTable('orders');
            $lineItemsTable = $grammar->wrapTable('order_line_items');

            DB::statement(sprintf(
                'ALTER TABLE %s ADD INDEX %s (`deleted_at`, `ebay_created_at`), ALGORITHM=INPLACE, LOCK=NONE',
                $ordersTable,
                self::ORDERS_DELETED_CREATED_INDEX,
            ));

            DB::statement(sprintf(
                'ALTER TABLE %s ADD INDEX %s (`seller_id`, `deleted_at`, `ebay_created_at`), ALGORITHM=INPLACE, LOCK=NONE',
                $ordersTable,
                self::ORDERS_SELLER_DELETED_CREATED_INDEX,
            ));

            DB::statement(sprintf(
                'ALTER TABLE %s ADD INDEX %s (`order_id`, `quantity`, `total_amount`, `shipping_amount`), ALGORITHM=INPLACE, LOCK=NONE',
                $lineItemsTable,
                self::OLI_COVERING_INDEX,
            ));

            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->index(['deleted_at', 'ebay_created_at'], self::ORDERS_DELETED_CREATED_INDEX);
            $table->index(['seller_id', 'deleted_at', 'ebay_created_at'], self::ORDERS_SELLER_DELETED_CREATED_INDEX);
        });

        Schema::table('order_line_items', function (Blueprint $table) {
            $table->index(['order_id', 'quantity', 'total_amount', 'shipping_amount'], self::OLI_COVERING_INDEX);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if ($this->supportsOnlineDdl()) {
            $grammar = DB::connection()->getQueryGrammar();
            $ordersTable = $grammar->wrapTable('orders');
            $lineItemsTable = $grammar->wrapTable('order_line_items');

            DB::statement(sprintf(
                'ALTER TABLE %s DROP INDEX %s, ALGORITHM=INPLACE, LOCK=NONE',
                $lineItemsTable,
                self::OLI_COVERING_INDEX,
            ));

            // MariaDB InnoDB drops an implicit FK backing index (orders_seller_id_foreign) when a
            // prefix-compatible composite index is added; restore an explicit seller_id index before
            // dropping the composite index so Error 1553 cannot block rollback.
            $this->ensureSellerForeignKeyBackingIndex($ordersTable);

            DB::statement(sprintf(
                'ALTER TABLE %s DROP INDEX %s, ALGORITHM=INPLACE, LOCK=NONE',
                $ordersTable,
                self::ORDERS_SELLER_DELETED_CREATED_INDEX,
            ));

            DB::statement(sprintf(
                'ALTER TABLE %s DROP INDEX %s, ALGORITHM=INPLACE, LOCK=NONE',
                $ordersTable,
                self::ORDERS_DELETED_CREATED_INDEX,
            ));

            return;
        }

        Schema::table('order_line_items', function (Blueprint $table) {
            $table->dropIndex(self::OLI_COVERING_INDEX);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(self::ORDERS_SELLER_DELETED_CREATED_INDEX);
            $table->dropIndex(self::ORDERS_DELETED_CREATED_INDEX);
        });
    }

    private function ensureSellerForeignKeyBackingIndex(string $wrappedOrdersTable): void
    {
        $rawTableName = DB::connection()->getTablePrefix().'orders';
        $hasAlternateSellerIndex = DB::selectOne(
            'SELECT 1 AS found FROM information_schema.STATISTICS '
            .'WHERE TABLE_SCHEMA = DATABASE() '
            .'AND TABLE_NAME = ? '
            .'AND COLUMN_NAME = ? '
            .'AND SEQ_IN_INDEX = 1 '
            .'AND INDEX_NAME <> ? '
            .'LIMIT 1',
            [$rawTableName, 'seller_id', self::ORDERS_SELLER_DELETED_CREATED_INDEX],
        );

        if ($hasAlternateSellerIndex !== null) {
            return;
        }

        DB::statement(sprintf(
            'ALTER TABLE %s ADD INDEX orders_seller_id_foreign (`seller_id`), ALGORITHM=INPLACE, LOCK=NONE',
            $wrappedOrdersTable,
        ));
    }

    private function supportsOnlineDdl(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
