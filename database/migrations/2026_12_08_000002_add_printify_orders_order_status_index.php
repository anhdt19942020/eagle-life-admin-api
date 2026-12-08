<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PRINTIFY_ORDER_STATUS_INDEX = 'printify_orders_order_status_idx';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if ($this->supportsOnlineDdl()) {
            $printifyOrdersTable = DB::connection()->getQueryGrammar()->wrapTable('printify_orders');

            DB::statement(sprintf(
                'ALTER TABLE %s ADD INDEX %s (`order_id`, `status`), ALGORITHM=INPLACE, LOCK=NONE',
                $printifyOrdersTable,
                self::PRINTIFY_ORDER_STATUS_INDEX,
            ));

            return;
        }

        Schema::table('printify_orders', function (Blueprint $table) {
            $table->index(['order_id', 'status'], self::PRINTIFY_ORDER_STATUS_INDEX);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if ($this->supportsOnlineDdl()) {
            $printifyOrdersTable = DB::connection()->getQueryGrammar()->wrapTable('printify_orders');

            DB::statement(sprintf(
                'ALTER TABLE %s DROP INDEX %s, ALGORITHM=INPLACE, LOCK=NONE',
                $printifyOrdersTable,
                self::PRINTIFY_ORDER_STATUS_INDEX,
            ));

            return;
        }

        Schema::table('printify_orders', function (Blueprint $table) {
            $table->dropIndex(self::PRINTIFY_ORDER_STATUS_INDEX);
        });
    }

    private function supportsOnlineDdl(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
