<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OfflineSyncTracker
{
    /**
     * All application tables tracked for local -> Supabase automatic sync,
     * ordered in foreign-key parent-to-child dependency order.
     *
     * Tables with `natural_key` sync by their business unique key rather than
     * local surrogate primary keys so sequence drift between local MySQL and
     * Supabase never overwrites unrelated records.
     *
     * @var array<string, array{pk: string, natural_key?: list<string>}>
     */
    public const SYNCED_TABLES = [
        'address' => ['pk' => 'add_id'],
        'school_year' => ['pk' => 'sy_id'],
        'building' => ['pk' => 'building_id'],
        'room' => ['pk' => 'room_id'],
        'section' => ['pk' => 'sect_id'],
        'subject' => ['pk' => 'subj_id'],
        'admin' => ['pk' => 'admin_id'],
        'teacher' => ['pk' => 'tch_id'],
        'student' => ['pk' => 'stu_id'],
        'father' => ['pk' => 'f_id'],
        'mother' => ['pk' => 'mother_id'],
        'parentguardian' => ['pk' => 'guardian_id'],
        'parent' => ['pk' => 'parent_id'],
        'adviser' => ['pk' => 'adviser_id'],
        'class_schedule' => ['pk' => 'schedule_id'],
        'calendar_events' => ['pk' => 'id'],
        'student_section' => ['pk' => 'stu_sect_id', 'natural_key' => ['stu_id', 'sect_id', 'sy_id']],
        'student_subject' => ['pk' => 'stu_subj_id', 'natural_key' => ['stu_id', 'subj_id', 'sy_id']],
        'attendance' => ['pk' => 'att_id', 'natural_key' => ['stu_id', 'att_date', 'subj_id']],
        'teacher_attendance' => ['pk' => 'id', 'natural_key' => ['tch_id', 'att_date']],
    ];

    public const STATE_TRACKING_KEY = 'tracking_enabled';

    /**
     * Nesting depth counter per connection so nested withoutTracking() calls
     * only re-enable change tracking when the outermost scope exits.
     *
     * @var array<string, int>
     */
    private static array $pauseDepth = [];

    /**
     * Ordered list of table names (parent -> child).
     *
     * @return list<string>
     */
    public static function tableOrder(): array
    {
        return array_keys(self::SYNCED_TABLES);
    }

    /**
     * Reverse-ordered list of table names (child -> parent) for deletes.
     *
     * @return list<string>
     */
    public static function reverseTableOrder(): array
    {
        return array_reverse(self::tableOrder());
    }

    /**
     * Execute a callback while temporarily pausing local change-tracking triggers
     * on the given connection (e.g., during cloud:pull or RFID scan queueing).
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function withoutTracking(callable $callback, ?string $connection = null): mixed
    {
        $connName = $connection ?? config('database.default');
        $db = DB::connection($connName);
        $driver = $db->getDriverName();

        $depth = self::$pauseDepth[$connName] ?? 0;
        self::$pauseDepth[$connName] = $depth + 1;

        $previousSqliteState = null;

        if ($depth === 0) {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $db->statement('SET @ioclass_skip_sync = 1');
            } elseif ($driver === 'sqlite' && Schema::connection($connName)->hasTable('cloud_sync_state')) {
                $previousSqliteState = $db->table('cloud_sync_state')
                    ->where('key', self::STATE_TRACKING_KEY)
                    ->value('value');

                $db->table('cloud_sync_state')->updateOrInsert(
                    ['key' => self::STATE_TRACKING_KEY],
                    ['value' => '0'],
                );
            }
        }

        try {
            return $callback();
        } finally {
            self::$pauseDepth[$connName] = max(0, (self::$pauseDepth[$connName] ?? 1) - 1);

            if (self::$pauseDepth[$connName] === 0) {
                if (in_array($driver, ['mysql', 'mariadb'], true)) {
                    $db->statement('SET @ioclass_skip_sync = 0');
                } elseif ($driver === 'sqlite' && Schema::connection($connName)->hasTable('cloud_sync_state')) {
                    if ($previousSqliteState === null) {
                        $db->table('cloud_sync_state')
                            ->where('key', self::STATE_TRACKING_KEY)
                            ->delete();
                    } else {
                        $db->table('cloud_sync_state')->updateOrInsert(
                            ['key' => self::STATE_TRACKING_KEY],
                            ['value' => $previousSqliteState],
                        );
                    }
                }
            }
        }
    }

    /**
     * Explicitly enable trigger tracking (used by SQLite tests; MySQL/MariaDB
     * tracks automatically unless paused via withoutTracking()).
     */
    public static function enableTracking(?string $connection = null): void
    {
        $connName = $connection ?? config('database.default');
        $db = DB::connection($connName);
        $driver = $db->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $db->statement('SET @ioclass_skip_sync = 0');
        } elseif ($driver === 'sqlite' && Schema::connection($connName)->hasTable('cloud_sync_state')) {
            $db->table('cloud_sync_state')->updateOrInsert(
                ['key' => self::STATE_TRACKING_KEY],
                ['value' => '1'],
            );
        }
    }

    /**
     * Explicitly disable trigger tracking on SQLite or the current MySQL session.
     */
    public static function disableTracking(?string $connection = null): void
    {
        $connName = $connection ?? config('database.default');
        $db = DB::connection($connName);
        $driver = $db->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $db->statement('SET @ioclass_skip_sync = 1');
        } elseif ($driver === 'sqlite' && Schema::connection($connName)->hasTable('cloud_sync_state')) {
            $db->table('cloud_sync_state')->updateOrInsert(
                ['key' => self::STATE_TRACKING_KEY],
                ['value' => '0'],
            );
        }
    }

    /**
     * Install AFTER INSERT / UPDATE / DELETE triggers on all synced tables for
     * local MySQL/MariaDB and SQLite databases. Production PostgreSQL is skipped.
     */
    public static function installTriggers(?string $connection = null): void
    {
        $connName = $connection ?? config('database.default');
        $db = DB::connection($connName);
        $driver = $db->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            return;
        }

        foreach (self::SYNCED_TABLES as $table => $config) {
            if (! Schema::connection($connName)->hasTable($table)) {
                continue;
            }

            $pk = $config['pk'];
            $naturalKey = $config['natural_key'] ?? null;

            self::dropTableTriggers($connName, $driver, $table);

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                self::createMysqlTriggers($connName, $table, $pk, $naturalKey);
            } else {
                self::createSqliteTriggers($connName, $table, $pk, $naturalKey);
            }
        }
    }

    /**
     * Drop all sync triggers across all tracked tables.
     */
    public static function dropTriggers(?string $connection = null): void
    {
        $connName = $connection ?? config('database.default');
        $db = DB::connection($connName);
        $driver = $db->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            return;
        }

        foreach (array_keys(self::SYNCED_TABLES) as $table) {
            self::dropTableTriggers($connName, $driver, $table);
        }
    }

    private static function dropTableTriggers(string $connName, string $driver, string $table): void
    {
        $db = DB::connection($connName);

        foreach (['ai', 'au', 'ad'] as $suffix) {
            $triggerName = "sync_{$table}_{$suffix}";

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $db->unprepared("DROP TRIGGER IF EXISTS `{$triggerName}`");
            } else {
                $db->unprepared("DROP TRIGGER IF EXISTS \"{$triggerName}\"");
            }
        }
    }

    /**
     * @param  list<string>|null  $naturalKey
     */
    private static function createMysqlTriggers(string $connName, string $table, string $pk, ?array $naturalKey): void
    {
        $db = DB::connection($connName);
        $oldKeyExpr = $naturalKey !== null ? self::mysqlJsonObjectExpr('OLD', $naturalKey) : 'NULL';

        $db->unprepared(<<<SQL
CREATE TRIGGER `sync_{$table}_ai`
AFTER INSERT ON `{$table}`
FOR EACH ROW
BEGIN
    IF COALESCE(@ioclass_skip_sync, 0) = 0 THEN
        INSERT INTO `offline_db_changes` (`table_name`, `record_id`, `operation`, `payload`, `created_at`, `updated_at`)
        VALUES ('{$table}', CAST(NEW.`{$pk}` AS CHAR), 'upsert', NULL, NOW(), NOW());
    END IF;
END
SQL);

        $db->unprepared(<<<SQL
CREATE TRIGGER `sync_{$table}_au`
AFTER UPDATE ON `{$table}`
FOR EACH ROW
BEGIN
    IF COALESCE(@ioclass_skip_sync, 0) = 0 THEN
        INSERT INTO `offline_db_changes` (`table_name`, `record_id`, `operation`, `payload`, `created_at`, `updated_at`)
        VALUES ('{$table}', CAST(NEW.`{$pk}` AS CHAR), 'upsert', {$oldKeyExpr}, NOW(), NOW());
    END IF;
END
SQL);

        $db->unprepared(<<<SQL
CREATE TRIGGER `sync_{$table}_ad`
AFTER DELETE ON `{$table}`
FOR EACH ROW
BEGIN
    IF COALESCE(@ioclass_skip_sync, 0) = 0 THEN
        INSERT INTO `offline_db_changes` (`table_name`, `record_id`, `operation`, `payload`, `created_at`, `updated_at`)
        VALUES ('{$table}', CAST(OLD.`{$pk}` AS CHAR), 'delete', {$oldKeyExpr}, NOW(), NOW());
    END IF;
END
SQL);
    }

    /**
     * @param  list<string>|null  $naturalKey
     */
    private static function createSqliteTriggers(string $connName, string $table, string $pk, ?array $naturalKey): void
    {
        $db = DB::connection($connName);
        $oldKeyExpr = $naturalKey !== null ? self::sqliteJsonObjectExpr('OLD', $naturalKey) : 'NULL';
        $guard = 'WHEN EXISTS (SELECT 1 FROM "cloud_sync_state" WHERE "key" = \''.self::STATE_TRACKING_KEY.'\' AND "value" = \'1\')';

        $db->unprepared(<<<SQL
CREATE TRIGGER "sync_{$table}_ai"
AFTER INSERT ON "{$table}"
FOR EACH ROW
{$guard}
BEGIN
    INSERT INTO "offline_db_changes" ("table_name", "record_id", "operation", "payload", "created_at", "updated_at")
    VALUES ('{$table}', CAST(NEW."{$pk}" AS TEXT), 'upsert', NULL, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
END
SQL);

        $db->unprepared(<<<SQL
CREATE TRIGGER "sync_{$table}_au"
AFTER UPDATE ON "{$table}"
FOR EACH ROW
{$guard}
BEGIN
    INSERT INTO "offline_db_changes" ("table_name", "record_id", "operation", "payload", "created_at", "updated_at")
    VALUES ('{$table}', CAST(NEW."{$pk}" AS TEXT), 'upsert', {$oldKeyExpr}, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
END
SQL);

        $db->unprepared(<<<SQL
CREATE TRIGGER "sync_{$table}_ad"
AFTER DELETE ON "{$table}"
FOR EACH ROW
{$guard}
BEGIN
    INSERT INTO "offline_db_changes" ("table_name", "record_id", "operation", "payload", "created_at", "updated_at")
    VALUES ('{$table}', CAST(OLD."{$pk}" AS TEXT), 'delete', {$oldKeyExpr}, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
END
SQL);
    }

    /**
     * @param  list<string>  $columns
     */
    private static function mysqlJsonObjectExpr(string $rowRef, array $columns): string
    {
        $pairs = [];

        foreach ($columns as $col) {
            $valueExpr = $col === 'att_date'
                ? "IF({$rowRef}.`{$col}` IS NULL, NULL, CAST({$rowRef}.`{$col}` AS CHAR))"
                : "{$rowRef}.`{$col}`";
            $pairs[] = "'{$col}', {$valueExpr}";
        }

        return 'JSON_OBJECT('.implode(', ', $pairs).')';
    }

    /**
     * @param  list<string>  $columns
     */
    private static function sqliteJsonObjectExpr(string $rowRef, array $columns): string
    {
        $pairs = [];

        foreach ($columns as $col) {
            $pairs[] = "'{$col}', {$rowRef}.\"{$col}\"";
        }

        return 'json_object('.implode(', ', $pairs).')';
    }
}
