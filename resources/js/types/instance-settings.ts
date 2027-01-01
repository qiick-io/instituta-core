/** Light/dark/system theme. */
export type DefaultAppearance = 'system' | 'light' | 'dark';

/** Instance settings shared with every page (HandleInertiaRequests). */
export type SharedSidebarModule = {
    id: string;
    enabled: boolean;
    locked: boolean;
};

export type SharedInstanceSettings = {
    reportBugUrl: string | null;
    sidebarModules: SharedSidebarModule[];
    isLessonIndexEnabled: boolean;
};

/**
 * Instance settings as edited on the settings pages (SettingsRepositoryService); each page
 * receives a subset. Copied from Signaculum, trimmed for Instituta.
 */
export type InstanceSettingsForm = {
    app_name: string | null;
    description: string | null;
    report_bug_url: string | null;
    activity_keep_latest: number;
    activity_retention_days: number;
    activity_max_rows: number | null;
    is_push_enabled: boolean;
    default_language: string;
    default_appearance: DefaultAppearance;
    login_max_attempts: number;
    login_lockout_threshold: number;
    login_lockout_minutes: number;
    two_factor_required: boolean;
    password_reject_compromised: boolean;
    ingest_denylist: string[];
};

/** The activity log purge as Settings → General shows it (ActivityRetentionService). */
export type ActivityRetention = {
    minimumAgeDays: number;
    securityMinimumAgeDays: number;
    securityLogNames: string[];
    lastPurge: {
        at: string | null;
        isSuccessful: boolean;
        deletedRows: number | null;
        /** Kept entries whose visitor details the purge removed; null in results from before audit rc.8. */
        clearedRows: number | null;
        isOverLimit: boolean;
    } | null;
};

/** The checks of `audit:check --quick`. */
export type ActivityRetentionReadiness = { isReady: boolean; message: string };
