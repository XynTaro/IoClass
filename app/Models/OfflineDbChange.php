<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OfflineDbChange extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'table_name',
        'record_id',
        'operation',
        'payload',
        'synced_at',
        'attempts',
        'last_error',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'synced_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    /**
     * Determine whether local database changes should be tracked and synced to Supabase.
     */
    public static function shouldTrack(): bool
    {
        return OfflineRfidScan::shouldQueue();
    }

    /**
     * Count distinct unsynced (table_name, record_id) items waiting to be pushed.
     */
    public static function pendingCount(): int
    {
        if (! Schema::hasTable('offline_db_changes')) {
            return 0;
        }

        return (int) DB::table(function ($query): void {
            $query->from('offline_db_changes')
                ->whereNull('synced_at')
                ->select('table_name', 'record_id')
                ->distinct();
        }, 'pending_changes')->count();
    }
}
