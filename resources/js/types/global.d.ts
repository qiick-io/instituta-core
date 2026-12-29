import type { ProjectAppearance } from '@/types/appearance';
import type { Auth } from '@/types/auth';
import type { SharedInstanceSettings } from '@/types/instance-settings';
import type { InstitutaShared } from '@/types/instituta';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            appVersion: string;
            appBuild: { id: string; url: string | null } | null;
            auth: Auth;
            locale: string;
            availableLocales: Record<string, string>;
            sidebarOpen: boolean;
            instituta: InstitutaShared;
            instanceSettings: SharedInstanceSettings;
            /** qiick/laravel-access guidance() for the instance policy, under every new-password field. */
            passwordGuidance: string;
            /** The minimum length of that policy, for the strength meter. */
            passwordMinLength: number;
            /** Deferred: absent on the first paint until the client loads the badge. */
            notifications?: {
                unread_count: number;
                sound_enabled: boolean;
                resolved_at: string;
            };
            /** What waits for review in the session scope (#255); deferred until the client asks. */
            review?: {
                open_proposals: number;
                open_lessons: number;
                open_gaps: number;
            };
            projectAppearance: ProjectAppearance;
            [key: string]: unknown;
        };
    }
}
