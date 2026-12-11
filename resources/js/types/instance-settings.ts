/** Password policies accepted by Settings → Authentication & security. */
export type PasswordPolicy = 'weak' | 'medium' | 'strong';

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
    passwordPolicy: PasswordPolicy;
    passwordMinLength: number;
    sidebarModules: SharedSidebarModule[];
};

/**
 * Instance settings as edited on the settings pages (SettingsRepositoryService); each page
 * receives a subset. Copied from Signaculum, trimmed for Instituta.
 */
export type InstanceSettingsForm = {
    app_name: string | null;
    description: string | null;
    report_bug_url: string | null;
    activity_retention_days: number;
    default_language: string;
    default_appearance: DefaultAppearance;
    password_policy: PasswordPolicy;
    login_max_attempts: number;
    login_lockout_threshold: number;
    login_lockout_minutes: number;
    two_factor_required: boolean;
    password_reject_compromised: boolean;
};
