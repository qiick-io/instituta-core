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
            notifications: {
                unread_count: number;
                sound_enabled: boolean;
            };
            /** What waits for review in the session scope (#255); gaps count for owners only. */
            review: {
                open_proposals: number;
                open_gaps: number;
            };
            projectAppearance: ProjectAppearance;
            [key: string]: unknown;
        };
    }
}
