<?php

namespace App\Console\Commands;

use App\Services\CloudSyncService;
use Illuminate\Console\Command;
use Throwable;

class SyncFromCloudCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'cloud:pull';

    /**
     * @var string
     */
    protected $description = 'Pull students, teachers, sections, subjects, and schedules from Supabase into the local database';

    public function handle(CloudSyncService $cloudSync): int
    {
        $this->info('Pulling reference data from Supabase into local database...');

        try {
            $result = $cloudSync->pullFromSupabase();
        } catch (Throwable $exception) {
            $this->error('Pull failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        foreach ($result['tables'] as $table => $count) {
            $this->line(" - {$table}: {$count} row(s)");
        }

        $this->info("Done! Synced {$result['total_rows']} total row(s) from Supabase.");

        return self::SUCCESS;
    }
}
