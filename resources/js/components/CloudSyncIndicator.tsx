import { usePage } from '@inertiajs/react';
import { Cloud, CloudOff, RefreshCw } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import cloudSyncRoutes from '@/routes/cloud-sync';
import type { SharedData } from '@/types';

type CloudSyncStatusPayload = {
    enabled: boolean;
    pendingCount: number;
};

type CloudSyncPushPayload = {
    online: boolean;
    pending: number;
    synced: number;
    failed: number;
    pendingCount: number;
    message: string;
    busy?: boolean;
};

function getXsrfToken(): string | null {
    if (typeof document === 'undefined') {
        return null;
    }

    const match = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='));

    if (!match) {
        return null;
    }

    return decodeURIComponent(match.split('=')[1] ?? '');
}

const POLL_INTERVAL_MS = 10_000;
const AUTO_PUSH_COOLDOWN_MS = 20_000;

export function CloudSyncIndicator() {
    const { cloudSync } = usePage<SharedData>().props;
    const enabled = Boolean(cloudSync?.enabled);

    const [pendingCount, setPendingCount] = useState<number>(cloudSync?.pendingCount ?? 0);
    const [isSyncing, setIsSyncing] = useState(false);
    const [isOffline, setIsOffline] = useState(
        typeof navigator !== 'undefined' ? !navigator.onLine : false,
    );
    const [statusNote, setStatusNote] = useState<string | null>(null);

    const isSyncingRef = useRef(false);
    const lastAttemptRef = useRef(0);

    useEffect(() => {
        if (typeof cloudSync?.pendingCount === 'number') {
            setPendingCount(cloudSync.pendingCount);
        }
    }, [cloudSync?.pendingCount]);

    const pushNow = useCallback(async (force = false) => {
        if (!enabled || isSyncingRef.current) {
            return;
        }

        if (!force && typeof navigator !== 'undefined' && !navigator.onLine) {
            setIsOffline(true);
            return;
        }

        const now = Date.now();
        if (!force && now - lastAttemptRef.current < AUTO_PUSH_COOLDOWN_MS) {
            return;
        }

        lastAttemptRef.current = now;
        isSyncingRef.current = true;
        setIsSyncing(true);

        try {
            const xsrf = getXsrfToken();
            const res = await fetch(cloudSyncRoutes.push.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...(xsrf ? { 'X-XSRF-TOKEN': xsrf } : {}),
                },
            });

            if (!res.ok) {
                return;
            }

            const data: CloudSyncPushPayload = await res.json();
            setPendingCount(data.pendingCount ?? 0);
            setIsOffline(!data.online);

            if (data.online && data.failed === 0) {
                // Allow immediate sync on the next edit when online instead of waiting for backoff
                lastAttemptRef.current = 0;
            }

            if (data.synced > 0) {
                setStatusNote(`Synced ${data.synced}`);
                window.setTimeout(() => setStatusNote(null), 5000);
            } else if (!data.online && data.pendingCount > 0) {
                setStatusNote(null);
            }
        } catch {
            setIsOffline(true);
        } finally {
            isSyncingRef.current = false;
            setIsSyncing(false);
        }
    }, [enabled]);

    const refreshStatus = useCallback(async () => {
        if (!enabled) {
            return;
        }

        try {
            const res = await fetch(cloudSyncRoutes.status.url(), {
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            if (!res.ok) {
                return;
            }

            const data: CloudSyncStatusPayload = await res.json();
            setPendingCount(data.pendingCount ?? 0);

            if (data.pendingCount > 0 && (typeof navigator === 'undefined' || navigator.onLine)) {
                void pushNow(false);
            }
        } catch {
            // Keep silent if local server is briefly restarting
        }
    }, [enabled, pushNow]);

    useEffect(() => {
        if (!enabled) {
            return;
        }

        if (pendingCount > 0 && (typeof navigator === 'undefined' || navigator.onLine)) {
            void pushNow(false);
        }

        const interval = window.setInterval(() => {
            void refreshStatus();
        }, POLL_INTERVAL_MS);

        const handleOnline = () => {
            setIsOffline(false);
            void pushNow(true);
        };

        const handleOffline = () => {
            setIsOffline(true);
        };

        window.addEventListener('online', handleOnline);
        window.addEventListener('offline', handleOffline);

        return () => {
            window.clearInterval(interval);
            window.removeEventListener('online', handleOnline);
            window.removeEventListener('offline', handleOffline);
        };
    }, [enabled, pendingCount, pushNow, refreshStatus]);

    if (!enabled) {
        return null;
    }

    if (isSyncing) {
        return (
            <Button
                type="button"
                variant="outline"
                size="sm"
                disabled
                className="h-8 gap-1.5 rounded-full border-blue-200 bg-blue-50 px-2.5 text-xs font-medium text-blue-700 dark:border-blue-900 dark:bg-blue-950/50 dark:text-blue-300"
            >
                <RefreshCw className="size-3.5 animate-spin" />
                <span className="hidden sm:inline">Syncing ({pendingCount})...</span>
            </Button>
        );
    }

    if (pendingCount > 0) {
        return (
            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => void pushNow(true)}
                title="Click to sync queued offline changes and attendance scans to Supabase now"
                className="h-8 gap-1.5 rounded-full border-amber-300 bg-amber-50 px-2.5 text-xs font-medium text-amber-800 hover:bg-amber-100 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-300"
            >
                <CloudOff className="size-3.5" />
                <span>
                    {isOffline ? 'Offline' : 'Pending'} · {pendingCount}
                </span>
            </Button>
        );
    }

    return (
        <Button
            type="button"
            variant="ghost"
            size="sm"
            onClick={() => void refreshStatus()}
            title="All offline changes and attendance scans are synced with the cloud"
            className="h-8 gap-1.5 rounded-full px-2.5 text-xs font-medium text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/40"
        >
            <Cloud className="size-3.5" />
            <span className="hidden sm:inline">{statusNote ?? 'Cloud Synced'}</span>
        </Button>
    );
}
