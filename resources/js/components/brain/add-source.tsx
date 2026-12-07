import { Database, Plus } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { Button } from '@/components/ui/button';
import { useDrawerDeepLink } from '@/hooks/use-drawer-deep-link';
import {
    SourceFormDrawer,
    type SourceCreationOptions,
} from './source-form-drawer';

/** Reuses the repository form and its deep link from either brain view. */
export function useAddSource(
    sourceCreation: SourceCreationOptions | null,
    returnTo: 'explorer' | 'graph',
) {
    const { t } = useTranslation();
    const [isOpen, setIsOpen] = useState(false);
    const deepLink = useDrawerDeepLink({
        onNew: () => {
            if (sourceCreation) {
                setIsOpen(true);
            }
        },
    });

    if (!sourceCreation) {
        return { action: null, drawer: null };
    }

    const close = (): void => {
        setIsOpen(false);
        deepLink.syncClosed();
    };

    return {
        action: (
            <Button
                type="button"
                onClick={() => {
                    setIsOpen(true);
                    deepLink.syncNew();
                }}
            >
                <Plus />
                {t('brain.sources.addSource')}
            </Button>
        ),
        drawer: (
            <SourceFormDrawer
                {...sourceCreation}
                editing={null}
                open={isOpen}
                onCancel={close}
                onSuccess={close}
                returnTo={returnTo}
            />
        ),
    };
}

/** Onboarding copy for an empty brain, independent of filters or indexed items. */
export function FirstSourceEmptyState({
    action,
    compact = false,
}: {
    action: ReactNode;
    compact?: boolean;
}) {
    const { t } = useTranslation();

    return (
        <PageEmptyState
            icon={Database}
            title={t('brain.sources.firstSourceTitle')}
            description={t('brain.sources.firstSourceDescription')}
            action={action}
            compact={compact}
        />
    );
}
