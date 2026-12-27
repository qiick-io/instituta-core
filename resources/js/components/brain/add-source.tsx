import { Database, Plus } from 'lucide-react';
import { useState } from 'react';
import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { Button } from '@/components/ui/button';
import { useDrawerDeepLink } from '@/hooks/use-drawer-deep-link';
import { AddSourceDrawer, type SourceReturnTo } from './add-source-drawer';
import { NativeUploadDrawer } from './native-upload-drawer';
import { sourceScopeLabel } from './source-scope-picker';
import type { SourceCreationOptions, SourceDraft } from './source-form-drawer';

/** Opens the source wizard in place and preserves its new-source deep link. */
export function useAddSource(
    sourceCreation: SourceCreationOptions | null,
    returnTo: SourceReturnTo,
) {
    const { t } = useTranslation();
    const [isOpen, setIsOpen] = useState(false);
    const [isUploadOpen, setIsUploadOpen] = useState(false);
    const [instance, setInstance] = useState(0);
    const draft = usePage().flash.sourceDraft as SourceDraft | undefined;
    const [closedDraft, setClosedDraft] = useState<SourceDraft>();
    const deepLink = useDrawerDeepLink({
        // Edit deep links for sources live on the sources page; this hook only opens create.
        onEdit: (_sourceId) => {},
        onNew: () => {
            if (sourceCreation) {
                setIsOpen(true);
            }
        },
    });

    // Uploading to the scope's native store needs no Git host or import folder.
    if (!sourceCreation) {
        return { action: null, drawer: null };
    }

    const {
        organisation,
        options,
        default_id: defaultId,
    } = sourceCreation.scopePicker;
    const scope = options.find((option) => option.id === defaultId);

    const close = (): void => {
        setIsOpen(false);
        setClosedDraft(draft);
        deepLink.syncClosed();
    };

    return {
        action: (
            <Button
                type="button"
                onClick={() => {
                    setInstance((value) => value + 1);
                    setIsOpen(true);
                    deepLink.syncNew();
                }}
            >
                <Plus />
                {t('brain.sources.addSource')}
            </Button>
        ),
        drawer: (
            <>
                <AddSourceDrawer
                    key={draft?.gitCredentialId ?? instance}
                    options={sourceCreation}
                    open={
                        isOpen || (draft !== undefined && draft !== closedDraft)
                    }
                    draft={draft}
                    onClose={close}
                    returnTo={returnTo}
                    onUpload={() => {
                        close();
                        setIsUploadOpen(true);
                    }}
                />
                <NativeUploadDrawer
                    key={`upload-${instance}`}
                    open={isUploadOpen}
                    onClose={() => setIsUploadOpen(false)}
                    destination={
                        scope
                            ? sourceScopeLabel(organisation, scope)
                            : organisation
                    }
                />
            </>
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
