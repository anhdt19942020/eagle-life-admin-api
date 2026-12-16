<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * orders.ebay_created_at was created as timestamp() NOT NULL with no default. With
 * explicit_defaults_for_timestamp=0 (MariaDB default), MySQL/MariaDB silently gives the
 * first such column ON UPDATE CURRENT_TIMESTAMP, so every UPDATE on orders (Printify
 * sync backfill, CSV re-import, seller assignment) overwrote the eBay sale date with
 * the current time. An explicit DEFAULT stops the server from adding ON UPDATE.
 *
 * Idempotent: production was already altered by hand, so this only acts where the
 * column still carries ON UPDATE.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $extra = DB::table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', DB::getTablePrefix().'orders')
            ->where('COLUMN_NAME', 'ebay_created_at')
            ->value('EXTRA');

        if (stripos((string) $extra, 'on update') === false) {
            return;
        }

        DB::statement(sprintf(
            'ALTER TABLE %s MODIFY `ebay_created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP',
            DB::connection()->getQueryGrammar()->wrapTable('orders'),
        ));
    }

    public function down(): void
    {
        // Restoring ON UPDATE would reintroduce the date-overwrite bug.
    }
};
