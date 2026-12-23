import { usePage } from '@inertiajs/react';
import { useCallback } from 'react';
import { useTranslation } from 'react-i18next';

/** Names an owner gave to areas, by key. An area without one keeps its translated or raw key. */
export type AreaNames = Record<string, string>;

/** Labels an area. Names come from the page's `areaNames` prop unless they are passed. */
export function useAreaLabel(names?: AreaNames): (area: string) => string {
    const { t } = useTranslation();
    const pageNames = usePage<{ areaNames?: AreaNames }>().props.areaNames;
    const areaNames = names ?? pageNames;

    return useCallback(
        (area: string) =>
            areaNames?.[area] ??
            t(`brain.areas.${area}`, { defaultValue: area }),
        [areaNames, t],
    );
}
