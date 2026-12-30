<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('countries') || ! Schema::hasColumn('countries', 'iso_code')) {
            return;
        }

        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql'], true)) {
            $table = DB::getTablePrefix() . 'countries';
            $column = DB::selectOne("SHOW COLUMNS FROM `{$table}` WHERE Field = 'iso_code'");
            $type = $column?->Type ?: 'varchar(3)';

            DB::statement("ALTER TABLE `{$table}` MODIFY COLUMN `iso_code` {$type} NULL DEFAULT NULL");
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('countries') || ! Schema::hasColumn('countries', 'iso_code')) {
            return;
        }

        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql'], true)) {
            $hasNull = DB::table('countries')->whereNull('iso_code')->exists();
            if (! $hasNull) {
                $table = DB::getTablePrefix() . 'countries';
                $column = DB::selectOne("SHOW COLUMNS FROM `{$table}` WHERE Field = 'iso_code'");
                $type = $column?->Type ?: 'varchar(3)';

                DB::statement("ALTER TABLE `{$table}` MODIFY COLUMN `iso_code` {$type} NOT NULL");
            }
        }
    }
};
