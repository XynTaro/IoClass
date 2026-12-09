<?php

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
        Schema::create('offline_rfid_scans', function (Blueprint $table) {
            $table->id();
            $table->string('rfid_uid', 100);
            $table->string('device_token', 150)->nullable();
            $table->string('scan_type', 20)->nullable();
            $table->string('action', 40)->nullable();
            $table->dateTime('scanned_at');
            $table->dateTime('synced_at')->nullable()->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('offline_rfid_scans');
    }
};
