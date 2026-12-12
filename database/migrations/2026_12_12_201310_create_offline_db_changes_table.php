<?php

use App\Support\OfflineSyncTracker;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('offline_db_changes')) {
            Schema::create('offline_db_changes', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('table_name', 64);
                $table->string('record_id', 64);
                $table->string('operation', 16);
                $table->text('payload')->nullable();
                $table->timestamp('synced_at')->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->text('last_error')->nullable();
                $table->timestamps();

                $table->index(['synced_at', 'id']);
                $table->index(['table_name', 'record_id']);
            });
        }

        if (! Schema::hasTable('cloud_sync_state')) {
            Schema::create('cloud_sync_state', function (Blueprint $table) {
                $table->string('key', 64)->primary();
                $table->string('value', 255)->nullable();
            });
        }

        OfflineSyncTracker::installTriggers();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        OfflineSyncTracker::dropTriggers();
        Schema::dropIfExists('cloud_sync_state');
        Schema::dropIfExists('offline_db_changes');
    }
};
