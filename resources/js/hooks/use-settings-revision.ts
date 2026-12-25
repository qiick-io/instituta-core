import { useFormContext, usePage } from '@inertiajs/react';
import { useState } from 'react';

/**
 * The revision of the settings a form was opened with, sent as `settings_revision` so the server
 * refuses to overwrite a later change. Undefined on pages that do not check it.
 */
export function useSettingsRevision(): {
    revision: number | undefined;
    error: string | undefined;
} {
    const { settingsRevision, errors } = usePage<{
        settingsRevision?: number;
    }>().props;
    const form = useFormContext();
    const [revision, setRevision] = useState(settingsRevision);

    // A refused save returns the latest revision next to the values the user typed: keep the old one,
    // or the next save would overwrite the change they have not seen.
    if (settingsRevision !== revision && Object.keys(errors).length === 0) {
        setRevision(settingsRevision);
    }

    return {
        revision,
        error: (form?.errors ?? errors).settings_revision,
    };
}
