<?php

namespace App\Services;

use App\Models\OfflineDbChange;
use App\Models\OfflineRfidScan;
use App\Support\OfflineSyncTracker;
use App\Support\RfidCaptureCache;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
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
     * Total unsynced items waiting to be pushed (both database changes and offline RFID scans).
     */
    public function totalPendingCount(): int
    {
        return $this->pendingScanCount() + OfflineDbChange::pendingCount();
    }

    /**
     * Pending offline RFID scans waiting to be pushed.
     */
    public function pendingScanCount(): int
    {
        if (! Schema::hasTable('offline_rfid_scans')) {
            return 0;
        }

        return OfflineRfidScan::query()->whereNull('synced_at')->count();
    }

    /**
     * Pull reference data (students, teachers, sections, subjects, schedules, etc.)
     * from Supabase into the local database without re-queueing local change triggers.
     *
     * @return array{tables: array<string, int>, total_rows: int}
     */
    public function pullFromSupabase(?string $sourceConnection = null, ?string $targetConnection = null): array
    {
        $source = $sourceConnection ?? 'supabase';
        $target = $targetConnection ?? config('database.default');

        $this->assertDistinctConnections($source, $target);

        return OfflineSyncTracker::withoutTracking(function () use ($source, $target): array {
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
                    $targetDriver = DB::connection($target)->getDriverName();
                    $tableCount = 0;

                    DB::connection($source)
                        ->table($table)
                        ->orderBy($primaryKey)
                        ->chunk(200, function ($rows) use ($target, $targetDriver, $table, $primaryKey, $targetColumns, &$tableCount): void {
                            $payload = [];

                            foreach ($rows as $row) {
                                $filtered = array_intersect_key((array) $row, array_flip($targetColumns));
                                $record = [];

                                foreach ($filtered as $column => $value) {
                                    $record[$column] = $this->normalizeRowValueForDriver($value, $targetDriver, false);
                                }

                                if ($record !== []) {
                                    $payload[] = $record;
                                }
                            }

                            if ($payload === []) {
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
        }, $target);
    }

    /**
     * Push both pending local database changes (to Supabase) and queued offline
     * RFID scans (to the cloud API). Database changes run first so newly created
     * students, teachers, or schedules exist online before RFID scans replay.
     *
     * @return array{
     *     online: bool,
     *     pending: int,
     *     synced: int,
     *     failed: int,
     *     dbSynced: int,
     *     scanSynced: int,
     *     message: string,
     *     busy?: bool
     * }
     */
    public function pushAll(?string $sourceConnection = null, ?string $targetConnection = null): array
    {
        $dbResult = $this->pushDatabaseChanges($sourceConnection, $targetConnection);
        $scanResult = $this->pushOfflineScans();

        $pending = $dbResult['pending'] + $scanResult['pending'];
        $synced = $dbResult['synced'] + $scanResult['synced'];
        $failed = $dbResult['failed'] + $scanResult['failed'];
        $busy = ($dbResult['busy'] ?? false) || ($scanResult['busy'] ?? false);

        $online = true;
        if (($dbResult['pending'] > 0 && ! $dbResult['online']) || ($scanResult['pending'] > 0 && ! $scanResult['online'])) {
            $online = false;
        }

        if ($busy) {
            $message = 'Cloud sync is already in progress.';
        } elseif ($pending === 0) {
            $message = 'Everything is already synced with the cloud.';
        } elseif (! $online && $synced === 0) {
            $message = $dbResult['pending'] > 0 && ! $dbResult['online']
                ? $dbResult['message']
                : $scanResult['message'];
        } else {
            $parts = [];
            if ($dbResult['synced'] > 0) {
                $parts[] = "{$dbResult['synced']} database change(s)";
            }
            if ($scanResult['synced'] > 0) {
                $parts[] = "{$scanResult['synced']} RFID scan(s)";
            }

            $summary = $parts !== [] ? 'Synced '.implode(' and ', $parts) : "Synced 0 of {$pending} pending item(s)";
            $message = $summary.($failed > 0 ? " ({$failed} failed)." : '.');
        }

        return [
            'online' => $online,
            'pending' => $pending,
            'synced' => $synced,
            'failed' => $failed,
            'dbSynced' => $dbResult['synced'],
            'scanSynced' => $scanResult['synced'],
            'message' => $message,
            ...($busy ? ['busy' => true] : []),
        ];
    }

    /**
     * Push queued local database changes (`offline_db_changes`) to Supabase in
     * foreign-key order (parent -> child for upserts, child -> parent for deletes).
     *
     * @return array{online: bool, pending: int, synced: int, failed: int, message: string, busy?: bool}
     */
    public function pushDatabaseChanges(?string $sourceConnection = null, ?string $targetConnection = null): array
    {
        $source = $sourceConnection ?? config('database.default');
        $target = $targetConnection ?? 'supabase';

        if (! Schema::connection($source)->hasTable('offline_db_changes')) {
            return [
                'online' => true,
                'pending' => 0,
                'synced' => 0,
                'failed' => 0,
                'message' => 'No pending database changes to sync.',
            ];
        }

        $lock = Cache::lock('cloud_sync.db_push_lock', 30);

        if (! $lock->get()) {
            $pendingCount = OfflineDbChange::pendingCount();

            return [
                'online' => true,
                'busy' => true,
                'pending' => $pendingCount,
                'synced' => 0,
                'failed' => 0,
                'message' => 'Cloud database sync is already in progress.',
            ];
        }

        try {
            return $this->runPushDatabaseChanges($source, $target);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{online: bool, pending: int, synced: int, failed: int, message: string}
     */
    private function runPushDatabaseChanges(string $source, string $target): array
    {
        $pendingRows = DB::connection($source)
            ->table('offline_db_changes')
            ->whereNull('synced_at')
            ->orderBy('id')
            ->get();

        if ($pendingRows->isEmpty()) {
            return [
                'online' => true,
                'pending' => 0,
                'synced' => 0,
                'failed' => 0,
                'message' => 'No pending database changes to sync.',
            ];
        }

        /** @var array<string, array{table: string, record_id: string, operation: string, change_ids: list<int>, old_keys: list<array<string, mixed>>, delete_key: array<string, mixed>|null}> $grouped */
        $grouped = [];

        foreach ($pendingRows as $row) {
            $table = (string) $row->table_name;
            if (! isset(OfflineSyncTracker::SYNCED_TABLES[$table])) {
                continue;
            }

            $recordId = (string) $row->record_id;
            $key = "{$table}|{$recordId}";
            $payload = $this->decodePayload($row->payload);

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'table' => $table,
                    'record_id' => $recordId,
                    'operation' => (string) $row->operation,
                    'change_ids' => [],
                    'old_keys' => [],
                    'delete_key' => null,
                ];
            }

            $grouped[$key]['change_ids'][] = (int) $row->id;
            $grouped[$key]['operation'] = (string) $row->operation;

            if ($row->operation === 'upsert' && $payload !== null) {
                $grouped[$key]['old_keys'][] = $payload;
            }

            if ($row->operation === 'delete' && $payload !== null) {
                $grouped[$key]['delete_key'] = $payload;
            }
        }

        $pendingCount = count($grouped);

        if ($pendingCount === 0) {
            return [
                'online' => true,
                'pending' => 0,
                'synced' => 0,
                'failed' => 0,
                'message' => 'No pending database changes to sync.',
            ];
        }

        try {
            $this->assertDistinctConnections($source, $target);
        } catch (Throwable $exception) {
            return [
                'online' => false,
                'pending' => $pendingCount,
                'synced' => 0,
                'failed' => 0,
                'message' => $exception->getMessage(),
            ];
        }

        if (! $this->canReachTargetDatabase($target)) {
            return [
                'online' => false,
                'pending' => $pendingCount,
                'synced' => 0,
                'failed' => 0,
                'message' => 'Supabase is unreachable (offline). Changes remain queued locally.',
            ];
        }

        /** @var array<string, list<array{table: string, record_id: string, operation: string, change_ids: list<int>, old_keys: list<array<string, mixed>>, delete_key: array<string, mixed>|null}>> $upsertsByTable */
        $upsertsByTable = [];
        /** @var array<string, list<array{table: string, record_id: string, operation: string, change_ids: list<int>, old_keys: list<array<string, mixed>>, delete_key: array<string, mixed>|null}>> $deletesByTable */
        $deletesByTable = [];

        foreach ($grouped as $group) {
            if ($group['operation'] === 'delete') {
                $deletesByTable[$group['table']][] = $group;
            } else {
                $upsertsByTable[$group['table']][] = $group;
            }
        }

        $targetDriver = DB::connection($target)->getDriverName();
        $boolColumnsByTable = $targetDriver === 'pgsql' ? $this->loadPostgresBooleanColumns($target) : [];
        /** @var array<string, list<string>> $targetColumnsCache */
        $targetColumnsCache = [];
        /** @var array<string, string> $tablesNeedingSequenceSync */
        $tablesNeedingSequenceSync = [];

        $synced = 0;
        $failed = 0;

        // Phase 1: Upserts in parent -> child FK order
        foreach (OfflineSyncTracker::tableOrder() as $table) {
            if (empty($upsertsByTable[$table])) {
                continue;
            }

            if (! Schema::connection($source)->hasTable($table) || ! Schema::connection($target)->hasTable($table)) {
                continue;
            }

            $config = OfflineSyncTracker::SYNCED_TABLES[$table];
            $pk = $config['pk'];
            $naturalKey = $config['natural_key'] ?? null;
            $targetColumns = $targetColumnsCache[$table] ??= Schema::connection($target)->getColumnListing($table);
            $boolCols = $boolColumnsByTable[$table] ?? [];

            foreach ($upsertsByTable[$table] as $group) {
                try {
                    $row = DB::connection($source)
                        ->table($table)
                        ->where($pk, $group['record_id'])
                        ->first();

                    if ($row === null) {
                        $this->markChangesSynced($source, $group['change_ids']);
                        $synced++;

                        continue;
                    }

                    $filtered = array_intersect_key((array) $row, array_flip($targetColumns));
                    $record = [];

                    foreach ($filtered as $column => $value) {
                        $record[$column] = $this->normalizeRowValueForDriver(
                            $value,
                            $targetDriver,
                            isset($boolCols[$column]),
                        );
                    }

                    if ($naturalKey !== null) {
                        $this->upsertByNaturalKey($target, $table, $pk, $naturalKey, $record, $group['old_keys']);
                    } else {
                        $updateColumns = array_values(array_diff(array_keys($record), [$pk]));
                        DB::connection($target)->table($table)->upsert([$record], [$pk], $updateColumns);
                        $tablesNeedingSequenceSync[$table] = $pk;
                    }

                    $this->markChangesSynced($source, $group['change_ids']);
                    $synced++;
                } catch (Throwable $exception) {
                    $this->markChangesFailed($source, $group['change_ids'], $exception->getMessage());
                    $failed++;
                }
            }
        }

        // Phase 2: Deletes in child -> parent reverse FK order
        foreach (OfflineSyncTracker::reverseTableOrder() as $table) {
            if (empty($deletesByTable[$table])) {
                continue;
            }

            if (! Schema::connection($target)->hasTable($table)) {
                continue;
            }

            $config = OfflineSyncTracker::SYNCED_TABLES[$table];
            $pk = $config['pk'];
            $naturalKey = $config['natural_key'] ?? null;

            foreach ($deletesByTable[$table] as $group) {
                try {
                    if ($naturalKey !== null) {
                        if ($group['delete_key'] !== null) {
                            $query = DB::connection($target)->table($table);
                            $this->applyNaturalKeyWhere($query, $naturalKey, $group['delete_key']);
                            $query->delete();
                        }
                    } else {
                        DB::connection($target)
                            ->table($table)
                            ->where($pk, $group['record_id'])
                            ->delete();
                    }

                    $this->markChangesSynced($source, $group['change_ids']);
                    $synced++;
                } catch (Throwable $exception) {
                    $this->markChangesFailed($source, $group['change_ids'], $exception->getMessage());
                    $failed++;
                }
            }
        }

        // Phase 3: Advance PostgreSQL sequences on Supabase so future online inserts never collide
        if ($targetDriver === 'pgsql') {
            foreach ($tablesNeedingSequenceSync as $table => $pk) {
                $this->syncPostgresSequence($target, $table, $pk);
            }
        }

        return [
            'online' => true,
            'pending' => $pendingCount,
            'synced' => $synced,
            'failed' => $failed,
            'message' => "Synced {$synced} of {$pendingCount} database change(s)"
                .($failed > 0 ? " ({$failed} failed)." : '.'),
        ];
    }

    /**
     * Push queued offline RFID scans to the online cloud API in chronological order.
     *
     * @return array{online: bool, pending: int, synced: int, failed: int, message: string, busy?: bool}
     */
    public function pushOfflineScans(): array
    {
        if (! Schema::hasTable('offline_rfid_scans')) {
            return [
                'online' => true,
                'pending' => 0,
                'synced' => 0,
                'failed' => 0,
                'message' => 'No pending offline scans to sync.',
            ];
        }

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

    private function assertDistinctConnections(string $source, string $target): void
    {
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
            throw new RuntimeException('Cannot sync when source and target connections point to the same database.');
        }
    }

    private function canReachTargetDatabase(string $target): bool
    {
        $config = config("database.connections.{$target}");
        if (! is_array($config)) {
            return false;
        }

        $driver = (string) ($config['driver'] ?? '');

        if ($driver !== 'sqlite') {
            $host = (string) ($config['host'] ?? '');
            $port = (int) ($config['port'] ?? ($driver === 'pgsql' ? 5432 : 3306));

            if ($host === '') {
                return false;
            }

            $socket = @fsockopen($host, $port, $errno, $errstr, 3.0);
            if ($socket === false) {
                return false;
            }
            fclose($socket);
        }

        try {
            DB::connection($target)->select('SELECT 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array<string, array<string, true>>
     */
    private function loadPostgresBooleanColumns(string $target): array
    {
        $rows = DB::connection($target)
            ->table('information_schema.columns')
            ->where('table_schema', 'public')
            ->where('data_type', 'boolean')
            ->get(['table_name', 'column_name']);

        $result = [];

        foreach ($rows as $row) {
            $result[(string) $row->table_name][(string) $row->column_name] = true;
        }

        return $result;
    }

    /**
     * @param  list<string>  $naturalKey
     * @param  array<string, mixed>  $record
     * @param  list<array<string, mixed>>  $oldKeys
     */
    private function upsertByNaturalKey(
        string $target,
        string $table,
        string $pk,
        array $naturalKey,
        array $record,
        array $oldKeys,
    ): void {
        // If an update changed the natural key (e.g. moving a student to a new section),
        // remove the superseded natural-key row on target before upserting the new one.
        foreach ($oldKeys as $oldKey) {
            if (! $this->naturalKeysEqual($naturalKey, $oldKey, $record)) {
                $deleteQuery = DB::connection($target)->table($table);
                $this->applyNaturalKeyWhere($deleteQuery, $naturalKey, $oldKey);
                $deleteQuery->delete();
            }
        }

        $payload = $record;
        unset($payload[$pk]);

        $lookup = DB::connection($target)->table($table);
        $this->applyNaturalKeyWhere($lookup, $naturalKey, $record);

        if ($lookup->exists()) {
            $updateQuery = DB::connection($target)->table($table);
            $this->applyNaturalKeyWhere($updateQuery, $naturalKey, $record);
            $updateQuery->update($payload);
        } else {
            DB::connection($target)->table($table)->insert($payload);
        }
    }

    /**
     * @param  list<string>  $naturalKey
     * @param  array<string, mixed>  $values
     */
    private function applyNaturalKeyWhere(Builder $query, array $naturalKey, array $values): void
    {
        foreach ($naturalKey as $col) {
            $val = $values[$col] ?? null;

            if ($val === null) {
                $query->whereNull($col);
            } else {
                $query->where($col, $val);
            }
        }
    }

    /**
     * @param  list<string>  $naturalKey
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    private function naturalKeysEqual(array $naturalKey, array $left, array $right): bool
    {
        foreach ($naturalKey as $col) {
            $l = $left[$col] ?? null;
            $r = $right[$col] ?? null;

            if ($l === null && $r === null) {
                continue;
            }

            if ($l === null || $r === null || (string) $l !== (string) $r) {
                return false;
            }
        }

        return true;
    }

    private function syncPostgresSequence(string $target, string $table, string $pk): void
    {
        try {
            DB::connection($target)->statement(
                "SELECT setval(pg_get_serial_sequence(?, ?), GREATEST(COALESCE((SELECT MAX(\"{$pk}\") FROM \"{$table}\"), 1), 1), true)",
                [$table, $pk],
            );
        } catch (Throwable) {
            // Non-serial primary keys can safely ignore sequence sync
        }
    }

    /**
     * @param  list<int>  $changeIds
     */
    private function markChangesSynced(string $source, array $changeIds): void
    {
        if ($changeIds === []) {
            return;
        }

        DB::connection($source)
            ->table('offline_db_changes')
            ->whereIn('id', $changeIds)
            ->update([
                'synced_at' => now(),
                'attempts' => DB::raw('attempts + 1'),
                'last_error' => null,
                'updated_at' => now(),
            ]);
    }

    /**
     * @param  list<int>  $changeIds
     */
    private function markChangesFailed(string $source, array $changeIds, string $error): void
    {
        if ($changeIds === []) {
            return;
        }

        DB::connection($source)
            ->table('offline_db_changes')
            ->whereIn('id', $changeIds)
            ->update([
                'attempts' => DB::raw('attempts + 1'),
                'last_error' => mb_substr($error, 0, 500),
                'updated_at' => now(),
            ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodePayload(mixed $payload): ?array
    {
        if (is_array($payload)) {
            return $payload;
        }

        if (! is_string($payload) || trim($payload) === '') {
            return null;
        }

        $decoded = json_decode($payload, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function normalizeRowValueForDriver(mixed $value, string $targetDriver, bool $isTargetBoolean): mixed
    {
        if ($targetDriver === 'pgsql' && $isTargetBoolean) {
            if ($value === null) {
                return null;
            }

            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        if ($targetDriver !== 'pgsql' && is_bool($value)) {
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
