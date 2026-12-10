export type * from './auth';
export type * from './navigation';
export type * from './ui';

import type { Auth } from './auth';

export type CloudSyncState = {
    enabled: boolean;
    pendingCount: number;
};

export type SharedData = {
    name: string;
    auth: Auth;
    sidebarOpen: boolean;
    cloudSync?: CloudSyncState;
    [key: string]: unknown;
};
