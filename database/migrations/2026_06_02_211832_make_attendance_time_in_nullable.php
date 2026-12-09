<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('attendance')) {
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        // Allows advisers to set "absent/excused" without requiring a time_in.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE attendance ALTER COLUMN time_in DROP NOT NULL');
        } elseif (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE attendance MODIFY COLUMN time_in DATETIME NULL');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('attendance')) {
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        // Best-effort revert. Will fail if nulls exist in production.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE attendance ALTER COLUMN time_in SET NOT NULL');
        } elseif (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE attendance MODIFY COLUMN time_in DATETIME NOT NULL');
        }
    }
};
