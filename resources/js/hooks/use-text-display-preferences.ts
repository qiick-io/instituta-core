import { useState } from 'react';
import { applyTextPreferences } from '@/components/settings/text-preferences';
import type { TextDisplayPreferences } from '@/components/settings/text-preferences';

const sizeKey = 'qiick.text-size';
const fontKey = 'qiick.reading-font';
const defaultPreferences: TextDisplayPreferences = {
    size: 'default',
    font: 'default',
};

function readTextPreferences(): TextDisplayPreferences {
    if (typeof window === 'undefined') {
        return defaultPreferences;
    }

    try {
        const size = window.localStorage.getItem(sizeKey);
        const font = window.localStorage.getItem(fontKey);

        // Both prior enlarged settings map to the fleet's enlarged size.
        // Preserve the choice of an alternative font as the fleet Verdana setting.
        return {
            size:
                size === 'larger' || size === 'largest' ? 'larger' : 'default',
            font:
                font === 'verdana' || font === 'openDyslexic'
                    ? 'verdana'
                    : 'default',
        };
    } catch {
        return defaultPreferences;
    }
}

/** Restores the device's reading preferences before Inertia mounts. */
export function initializeTextPreferences(): void {
    applyTextPreferences(readTextPreferences());
}

/** Binds the shared controls to Instituta's device-local settings. */
export function useTextDisplayPreferences() {
    const [preferences, setPreferences] = useState(readTextPreferences);

    function updateTextPreferences(
        nextPreferences: TextDisplayPreferences,
    ): void {
        setPreferences(nextPreferences);
        applyTextPreferences(nextPreferences);

        try {
            window.localStorage.setItem(sizeKey, nextPreferences.size);
            window.localStorage.setItem(fontKey, nextPreferences.font);
        } catch {
            // The controls remain usable during this visit if storage is unavailable.
        }
    }

    return { preferences, updateTextPreferences };
}
