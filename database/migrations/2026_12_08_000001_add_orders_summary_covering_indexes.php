<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ORDERS_DELETED_SELLER_INDEX = 'orders_deleted_seller_idx';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if ($this->supportsOnlineDdl()) {
            $ordersTable = DB::connection()->getQueryGrammar()->wrapTable('orders');

            DB::statement(sprintf(
                'ALTER TABLE %s ADD INDEX %s (`deleted_at`, `seller_id`), ALGORITHM=INPLACE, LOCK=NONE',
                $ordersTable,
                self::ORDERS_DELETED_SELLER_INDEX,
            ));

            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->index(['deleted_at', 'seller_id'], self::ORDERS_DELETED_SELLER_INDEX);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if ($this->supportsOnlineDdl()) {
            $ordersTable = DB::connection()->getQueryGrammar()->wrapTable('orders');

            DB::statement(sprintf(
                'ALTER TABLE %s DROP INDEX %s, ALGORITHM=INPLACE, LOCK=NONE',
                $ordersTable,
                self::ORDERS_DELETED_SELLER_INDEX,
            ));

            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(self::ORDERS_DELETED_SELLER_INDEX);
        });
    }

    private function supportsOnlineDdl(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
