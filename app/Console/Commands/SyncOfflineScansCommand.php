<?php

namespace App\Console\Commands;

use App\Services\CloudSyncService;
use Illuminate\Console\Command;

class SyncOfflineScansCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'cloud:push';

    /**
     * @var string
     */
    protected $description = 'Push queued local database changes to Supabase and offline RFID scans to the cloud API';

    public function handle(CloudSyncService $cloudSync): int
    {
        $result = $cloudSync->pushAll();

        if (! $result['online']) {
            $this->warn($result['message']);

            return self::FAILURE;
        }

        $this->info($result['message']);

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
