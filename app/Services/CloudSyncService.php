<?php

namespace App\Services;

use App\Models\OfflineRfidScan;
use App\Support\RfidCaptureCache;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class CloudSyncService
{
    /**
     * Reference tables copied from Supabase to local MySQL in foreign-key order.
     *
     * @var array<string, string>
     */
    private const REFERENCE_TABLES = [
        'address' => 'add_id',
        'school_year' => 'sy_id',
        'building' => 'building_id',
        'room' => 'room_id',
        'section' => 'sect_id',
        'subject' => 'subj_id',
        'admin' => 'admin_id',
        'teacher' => 'tch_id',
        'student' => 'stu_id',
        'father' => 'f_id',
        'mother' => 'mother_id',
        'parentguardian' => 'guardian_id',
        'parent' => 'parent_id',
        'adviser' => 'adviser_id',
        'student_section' => 'stu_sect_id',
        'student_subject' => 'stu_subj_id',
        'class_schedule' => 'schedule_id',
        'calendar_events' => 'id',
    ];

    /**
     * Pull reference data (students, teachers, schedules, etc.) from Supabase into the local database.
     *
     * @return array{tables: array<string, int>, total_rows: int}
     */
    public function pullFromSupabase(?string $sourceConnection = null, ?string $targetConnection = null): array
    {
        $source = $sourceConnection ?? 'supabase';
        $target = $targetConnection ?? config('database.default');

        if ($source === $target) {
            throw new RuntimeException('Source and target database connections must be different.');
        }

        $sourceConfig = config("database.connections.{$source}");
        $targetConfig = config("database.connections.{$target}");

        if (! is_array($sourceConfig) || ! is_array($targetConfig)) {
            throw new RuntimeException("Invalid database connection configured ({$source} -> {$target}).");
        }

        if (
            ($sourceConfig['database'] ?? null) !== ':memory:'
            && ($sourceConfig['driver'] ?? null) === ($targetConfig['driver'] ?? null)
            && ($sourceConfig['host'] ?? null) === ($targetConfig['host'] ?? null)
            && ($sourceConfig['database'] ?? null) === ($targetConfig['database'] ?? null)
        ) {
            throw new RuntimeException('Cannot pull from Supabase when the local connection already points to the same database.');
        }

        $counts = [];
        $totalRows = 0;

        Schema::connection($target)->disableForeignKeyConstraints();

        try {
            foreach (self::REFERENCE_TABLES as $table => $primaryKey) {
                if (! Schema::connection($source)->hasTable($table) || ! Schema::connection($target)->hasTable($table)) {
                    $counts[$table] = 0;

                    continue;
                }

                $targetColumns = Schema::connection($target)->getColumnListing($table);
                $tableCount = 0;

                DB::connection($source)
                    ->table($table)
                    ->orderBy($primaryKey)
                    ->chunk(200, function ($rows) use ($target, $table, $primaryKey, $targetColumns, &$tableCount): void {
                        $payload = [];

                        foreach ($rows as $row) {
                            $filtered = array_intersect_key((array) $row, array_flip($targetColumns));
                            $record = [];

                            foreach ($filtered as $column => $value) {
                                $record[$column] = $this->normalizeRowValue($value);
                            }

                            if (! empty($record)) {
                                $payload[] = $record;
                            }
                        }

                        if (empty($payload)) {
                            return;
                        }

                        $updateColumns = array_values(array_diff(array_keys($payload[0]), [$primaryKey]));
                        DB::connection($target)->table($table)->upsert($payload, [$primaryKey], $updateColumns);
                        $tableCount += count($payload);
                    });

                $counts[$table] = $tableCount;
                $totalRows += $tableCount;
            }
        } finally {
            Schema::connection($target)->enableForeignKeyConstraints();
        }

        return [
            'tables' => $counts,
            'total_rows' => $totalRows,
        ];
    }

    /**
     * Push queued offline RFID scans to the online cloud API in chronological order.
     *
     * @return array{online: bool, pending: int, synced: int, failed: int, message: string, busy?: bool}
     */
    public function pushOfflineScans(): array
    {
        $lock = Cache::lock('cloud_sync.push_lock', 30);

        if (! $lock->get()) {
            $pendingCount = OfflineRfidScan::query()->whereNull('synced_at')->count();

            return [
                'online' => true,
                'busy' => true,
                'pending' => $pendingCount,
                'synced' => 0,
                'failed' => 0,
                'message' => 'Cloud sync is already in progress.',
            ];
        }

        try {
            return $this->runPushOfflineScans();
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{online: bool, pending: int, synced: int, failed: int, message: string}
     */
    private function runPushOfflineScans(): array
    {
        $pendingScans = OfflineRfidScan::query()
            ->whereNull('synced_at')
            ->orderBy('scanned_at')
            ->orderBy('id')
            ->get();

        $pendingCount = $pendingScans->count();

        if ($pendingCount === 0) {
            return [
                'online' => true,
                'pending' => 0,
                'synced' => 0,
                'failed' => 0,
                'message' => 'No pending offline scans to sync.',
            ];
        }

        $cloudUrl = rtrim((string) config('rfid.cloud_url', ''), '/');

        if ($cloudUrl === '') {
            return [
                'online' => false,
                'pending' => $pendingCount,
                'synced' => 0,
                'failed' => $pendingCount,
                'message' => 'RFID_CLOUD_URL is not configured.',
            ];
        }

        try {
            $ping = Http::timeout(3)->acceptJson()->get("{$cloudUrl}/api/rfid/ping");

            if (! $ping->successful()) {
                return [
                    'online' => false,
                    'pending' => $pendingCount,
                    'synced' => 0,
                    'failed' => 0,
                    'message' => "Cloud ping returned HTTP {$ping->status()}.",
                ];
            }
        } catch (Throwable $exception) {
            return [
                'online' => false,
                'pending' => $pendingCount,
                'synced' => 0,
                'failed' => 0,
                'message' => 'Cloud server is unreachable: '.$exception->getMessage(),
            ];
        }

        $fallbackTokens = RfidCaptureCache::allowedDeviceTokens();
        $defaultToken = $fallbackTokens[0] ?? '';
        $synced = 0;
        $failed = 0;

        foreach ($pendingScans as $scan) {
            $token = is_string($scan->device_token) && $scan->device_token !== ''
                ? $scan->device_token
                : $defaultToken;

            try {
                $response = Http::timeout(15)
                    ->acceptJson()
                    ->withHeaders([
                        'X-Device-Token' => $token,
                        'X-Cloud-Sync' => '1',
                    ])
                    ->post("{$cloudUrl}/api/rfid/scan", [
                        'rfid_uid' => $scan->rfid_uid,
                        'scanned_at' => $scan->scanned_at->toIso8601String(),
                    ]);

                if ($response->successful()) {
                    $scan->forceFill([
                        'synced_at' => now(),
                        'attempts' => $scan->attempts + 1,
                        'last_error' => null,
                    ])->save();

                    $synced++;

                    continue;
                }

                $scan->forceFill([
                    'attempts' => $scan->attempts + 1,
                    'last_error' => "HTTP {$response->status()}: ".mb_substr($response->body(), 0, 500),
                ])->save();

                $failed++;

                // Stop on rate-limit or server outage to keep scan replay order intact.
                if ($response->status() === 429 || $response->status() >= 500) {
                    break;
                }
            } catch (Throwable $exception) {
                $scan->forceFill([
                    'attempts' => $scan->attempts + 1,
                    'last_error' => mb_substr($exception->getMessage(), 0, 500),
                ])->save();

                $failed++;

                break;
            }
        }

        return [
            'online' => true,
            'pending' => $pendingCount,
            'synced' => $synced,
            'failed' => $failed,
            'message' => "Synced {$synced} of {$pendingCount} offline scan(s)"
                .($failed > 0 ? " ({$failed} failed)." : '.'),
        ];
    }

    private function normalizeRowValue(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        if (
            is_string($value)
            && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}(?::?\d{2})?)$/', $value) === 1
        ) {
            return Carbon::parse($value)->timezone(config('app.timezone'))->format('Y-m-d H:i:s');
        }

        return $value;
    }
}
