<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class OfflineRfidScan extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'rfid_uid',
        'device_token',
        'scan_type',
        'action',
        'scanned_at',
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
            'scanned_at' => 'datetime',
            'synced_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    /**
     * Determine whether incoming RFID scans should be queued locally for cloud sync.
     */
    public static function shouldQueue(): bool
    {
        $configured = config('rfid.offline_queue_enabled');

        if ($configured !== null) {
            return filter_var($configured, FILTER_VALIDATE_BOOLEAN);
        }

        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
}
