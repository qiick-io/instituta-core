import { useEffect, useEffectEvent, useRef } from 'react';

type DrawerDeepLinkOptions = {
    editParam?: string;
    newParam?: string;
    onEdit: (id: string) => void;
    onNew?: () => void;
};

/** Preserve existing query filters, fragments and Inertia-managed history state. */
function replaceDrawerQuery(updates: Record<string, string | null>) {
    const url = new URL(window.location.href);

    for (const [parameter, value] of Object.entries(updates)) {
        if (value) {
            url.searchParams.set(parameter, value);
        } else {
            url.searchParams.delete(parameter);
        }
    }

    if (url.href !== window.location.href) {
        window.history.replaceState(window.history.state, '', url.href);
    }
}

/**
 * Open a record drawer from its URL on mount. Update its query locally so
 * opening or closing the drawer does not start a competing Inertia visit.
 */
export function useDrawerDeepLink({
    editParam = 'edit',
    newParam = 'new',
    onEdit,
    onNew,
}: DrawerDeepLinkOptions) {
    const hasOpenedFromUrl = useRef(false);
    const onEditLatest = useEffectEvent(onEdit);
    const onNewLatest = useEffectEvent(() => onNew?.());

    useEffect(() => {
        if (hasOpenedFromUrl.current) {
            return;
        }

        hasOpenedFromUrl.current = true;
        const parameters = new URLSearchParams(window.location.search);
        const editId = parameters.get(editParam);

        if (editId) {
            onEditLatest(editId);

            return;
        }

        const newValue = parameters.get(newParam);

        if (newValue === '1' || newValue === 'true') {
            onNewLatest();
        }
    }, [editParam, newParam]);

    return {
        syncEdit: (id: string | number) =>
            replaceDrawerQuery({ [editParam]: String(id), [newParam]: null }),
        syncNew: () =>
            replaceDrawerQuery({ [editParam]: null, [newParam]: '1' }),
        syncClosed: () =>
            replaceDrawerQuery({ [editParam]: null, [newParam]: null }),
    };
}
