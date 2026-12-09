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
    protected $description = 'Push queued offline RFID scans from local database to the online cloud API';

    public function handle(CloudSyncService $cloudSync): int
    {
        $result = $cloudSync->pushOfflineScans();

        if (! $result['online']) {
            $this->warn($result['message']);

            return self::FAILURE;
        }

        $this->info($result['message']);

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
