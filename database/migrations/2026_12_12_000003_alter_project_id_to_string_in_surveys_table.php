<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('surveys') || ! Schema::hasColumn('surveys', 'project_id')) {
            return;
        }

        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $table = DB::getTablePrefix() . 'surveys';
            $column = DB::selectOne("SHOW COLUMNS FROM `{$table}` WHERE Field = 'project_id'");
            $nullable = ($column && strtoupper((string) ($column->Null ?? 'YES')) === 'NO')
                ? 'NOT NULL'
                : 'NULL';

            DB::statement("ALTER TABLE `{$table}` MODIFY COLUMN `project_id` VARCHAR(255) {$nullable}");
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('surveys') || ! Schema::hasColumn('surveys', 'project_id')) {
            return;
        }

        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $table = DB::getTablePrefix() . 'surveys';
            $hasNonNumeric = DB::table('surveys')
                ->whereNotNull('project_id')
                ->whereRaw("project_id NOT REGEXP '^[0-9]+$'")
                ->exists();

            if (! $hasNonNumeric) {
                $column = DB::selectOne("SHOW COLUMNS FROM `{$table}` WHERE Field = 'project_id'");
                $nullable = ($column && strtoupper((string) ($column->Null ?? 'YES')) === 'NO')
                    ? 'NOT NULL'
                    : 'NULL';

                DB::statement("ALTER TABLE `{$table}` MODIFY COLUMN `project_id` BIGINT {$nullable}");
            }
        }
    }
};
