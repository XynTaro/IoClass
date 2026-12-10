<?php

namespace App\Http\Controllers;

use App\Models\OfflineRfidScan;
use App\Services\CloudSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class CloudSyncController extends Controller
{
    public function status(): JsonResponse
    {
        if (! $this->isAuthorized()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $enabled = OfflineRfidScan::shouldQueue();
        $pendingCount = $enabled
            ? OfflineRfidScan::query()->whereNull('synced_at')->count()
            : 0;

        return response()->json([
            'enabled' => $enabled,
            'pendingCount' => $pendingCount,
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
                'pendingCount' => 0,
                'message' => 'Offline sync queue is disabled.',
            ]);
        }

        $result = $cloudSync->pushOfflineScans();
        $pendingCount = OfflineRfidScan::query()->whereNull('synced_at')->count();

        return response()->json([
            ...$result,
            'pendingCount' => $pendingCount,
        ]);
    }

    private function isAuthorized(): bool
    {
        return Auth::guard('admin')->check() || Auth::guard('teacher')->check();
    }
}
