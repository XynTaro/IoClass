<?php

namespace App\Http\Controllers;

use App\Models\OfflineDbChange;
use App\Models\OfflineRfidScan;
use App\Services\CloudSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class CloudSyncController extends Controller
{
    public function status(CloudSyncService $cloudSync): JsonResponse
    {
        if (! $this->isAuthorized()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $enabled = OfflineRfidScan::shouldQueue();
        $pendingScans = $enabled ? $cloudSync->pendingScanCount() : 0;
        $pendingChanges = $enabled ? OfflineDbChange::pendingCount() : 0;

        return response()->json([
            'enabled' => $enabled,
            'pendingCount' => $pendingScans + $pendingChanges,
            'pendingScans' => $pendingScans,
            'pendingChanges' => $pendingChanges,
        ]);
    }

    public function push(CloudSyncService $cloudSync): JsonResponse
    {
        if (! $this->isAuthorized()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (! OfflineRfidScan::shouldQueue()) {
            return response()->json([
                'online' => true,
                'pending' => 0,
                'synced' => 0,
                'failed' => 0,
                'dbSynced' => 0,
                'scanSynced' => 0,
                'pendingCount' => 0,
                'pendingScans' => 0,
                'pendingChanges' => 0,
                'message' => 'Offline sync queue is disabled.',
            ]);
        }

        $result = $cloudSync->pushAll();
        $pendingScans = $cloudSync->pendingScanCount();
        $pendingChanges = OfflineDbChange::pendingCount();

        return response()->json([
            ...$result,
            'pendingCount' => $pendingScans + $pendingChanges,
            'pendingScans' => $pendingScans,
            'pendingChanges' => $pendingChanges,
        ]);
    }

    private function isAuthorized(): bool
    {
        return Auth::guard('admin')->check() || Auth::guard('teacher')->check();
    }
}
