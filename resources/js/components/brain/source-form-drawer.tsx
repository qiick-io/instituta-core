import { router, useForm } from '@inertiajs/react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import SourcesController from '@/actions/App/Http/Controllers/Brain/SourcesController';
import { FormFooterActions } from '@/components/form-footer-actions';
import { SourceFormFields, type SourceSettingsRow } from './source-form-fields';
import type { SourceScopeOptions } from './source-scope-picker';
import { SourceMoveSection } from './source-move-section';
import {
    buildSourceFormValues,
    EMPTY_SOURCE_FORM,
    matchingGitCredentialIds,
    resolveHostGitCredentialId,
    sourceFormDirtyFieldKeys,
    type SourceFormDirtyFieldKey,
    type SourceFormDraft,
    type SourceFormValues,
} from './source-form-state';
import {
    Drawer,
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import { UnsavedChangesGuard } from '@/components/unsaved-changes-guard';
import { useReturnFocus } from '@/hooks/use-return-focus';
import { toast } from '@/lib/toast';

const NO_CREDENTIALS: SourceGitCredentialOption[] = [];

export type SourceGitCredentialOption = {
    id: string;
    name: string;
    host: string;
    expires_at: string;
};

export type SourceCreationOptions = {
    gitCredentials: SourceGitCredentialOption[];
    canManageGitCredentials: boolean;
    canRegisterLocal: boolean;
    canManageTrust: boolean;
    canManagePersonalData: boolean;
    canManageDisclosure: boolean;
    scopeType: string;
    allowedHosts: string[];
    scopePicker: SourceScopeOptions;
};

export type SourceDraft = SourceFormDraft;

export type SourceFormRow = {
    id: string;
    move_from_scope_id: string | null;
    name: string;
    provider: string;
    remote_url: string | null;
    local_path: string | null;
    ref: string | null;
    path: string | null;
    adapter: string;
    default_visibility: string;
    is_shared: boolean;
    scope_type: string;
    sync_interval_minutes: number | null;
    git_credential_id: string | null;
};

export type SourceForm = SourceFormValues;

/**
 * Drawer form to add or edit a source (#201), copied from the client form drawer. The server
 * checks the never-ingest denylist and returns refusals as field errors.
 */
export function SourceFormDrawer({
    editing,
    trustRow,
    open,
    onCancel,
    onSuccess,
    gitCredentials = NO_CREDENTIALS,
    canManageGitCredentials = false,
    canManageDisclosure = false,
    onOfferCredential,
    returnTo,
    draft,
    scopePicker,
}: {
    editing: SourceFormRow | null;
    trustRow?: SourceSettingsRow | null;
    open: boolean;
    onCancel: () => void;
    onSuccess: () => void;
    gitCredentials?: SourceGitCredentialOption[];
    canManageGitCredentials?: boolean;
    canManageDisclosure?: boolean;
    onOfferCredential?: (host: string, remoteUrl: string) => void;
    returnTo?: 'explorer' | 'graph';
    draft?: SourceDraft | null;
    scopePicker?: SourceScopeOptions;
}) {
    const { t } = useTranslation();
    const form = useForm<SourceForm>({ ...EMPTY_SOURCE_FORM });
    const seededDefaults = useRef<SourceForm>({ ...EMPTY_SOURCE_FORM });
    const returnFocus = useReturnFocus();
    const shouldRefreshCredentials = useRef(false);
    const [hasPendingMoveDestination, setHasPendingMoveDestination] =
        useState(false);
    const [isSaveBlockedByPendingMove, setIsSaveBlockedByPendingMove] =
        useState(false);
    const isCreate = editing === null;
    const isLocal = form.data.provider === 'local';
    const remoteHost = (() => {
        try {
            return new URL(form.data.remote_url).hostname.toLowerCase();
        } catch {
            return '';
        }
    })();
    const matchingCredentials = gitCredentials.filter(
        (credential) => credential.host.toLowerCase() === remoteHost,
    );
    const matchingCredentialIds = matchingCredentials
        .map((credential) => credential.id)
        .join(',');
    const updateCredentialForHost = useEffectEvent(() => {
        const selected = form.data.git_credential_id;
        const next = resolveHostGitCredentialId(
            selected,
            isLocal,
            matchingGitCredentialIds(form.data.remote_url, gitCredentials),
        );

        if (next === selected) {
            return;
        }

        // Auto host-matching is not a user edit: keep defaults in sync so the
        // move section stays enabled after open and after remote URL changes
        // that only adjust the credential.
        form.setData('git_credential_id', next);
        form.setDefaults('git_credential_id', next);
        seededDefaults.current = {
            ...seededDefaults.current,
            git_credential_id: next,
        };
    });

    useEffect(() => {
        if (!open) {
            setHasPendingMoveDestination(false);
            setIsSaveBlockedByPendingMove(false);

            return;
        }

        const payload = buildSourceFormValues(editing, draft, gitCredentials);
        // Fresh objects for data and defaults — avoid sharing one reference.
        form.setData({ ...payload });
        form.setDefaults({ ...payload });
        seededDefaults.current = { ...payload };
        form.clearErrors();
        setHasPendingMoveDestination(false);
        setIsSaveBlockedByPendingMove(false);
        // eslint-disable-next-line react-hooks/exhaustive-deps -- Inertia form identity is unstable; credentials refresh via the host-matching effect
    }, [draft, editing, open]);

    useEffect(() => {
        if (open) {
            updateCredentialForHost();
        }
    }, [matchingCredentialIds, isLocal, open, remoteHost]);

    useEffect(() => {
        if (!open || !returnTo) {
            return;
        }

        const refreshCredentials = () => {
            if (shouldRefreshCredentials.current) {
                shouldRefreshCredentials.current = false;
                router.reload({ only: ['sourceCreation'] });
            }
        };
        window.addEventListener('focus', refreshCredentials);

        return () => {
            shouldRefreshCredentials.current = false;
            window.removeEventListener('focus', refreshCredentials);
        };
    }, [open, returnTo]);

    const isFormDirty = open && form.isDirty;
    const dirtyFieldLabels = sourceFormDirtyFieldKeys(
        form.data,
        seededDefaults.current,
    ).map((field) => sourceFormFieldLabel(t, field));
    const handlePendingDestinationChange = useEffectEvent(
        (isPending: boolean) => {
            setHasPendingMoveDestination(isPending);

            if (!isPending) {
                setIsSaveBlockedByPendingMove(false);
            }
        },
    );

    const submit = (): void => {
        if (hasPendingMoveDestination) {
            setIsSaveBlockedByPendingMove(true);

            return;
        }

        const options = {
            preserveScroll: true,
            onSuccess: () => {
                if (isCreate) {
                    toast.success(t('brain.sources.firstSync.queuedToast'));
                }

                form.reset();
                onSuccess();
            },
        };

        if (editing) {
            form.transform((payload) => ({
                ...payload,
                is_shared:
                    payload.is_shared === editing.is_shared
                        ? undefined
                        : payload.is_shared,
            }));
            form.put(SourcesController.update.url(editing.id), options);
        } else {
            form.transform((payload) => ({
                ...payload,
                return_to: returnTo ?? null,
            }));
            form.post(SourcesController.store.url(), options);
        }
    };

    return (
        <UnsavedChangesGuard
            isDirty={isFormDirty}
            onDiscard={() => form.reset()}
        >
            {(confirmLeave) => {
                const cancel = () => {
                    if (!form.processing) {
                        confirmLeave(onCancel);
                    }
                };

                return (
                    <Drawer
                        direction="right"
                        open={open}
                        onOpenChange={(isOpen) => !isOpen && cancel()}
                    >
                        <DrawerContent
                            className="overflow-clip"
                            onOpenAutoFocus={returnFocus.onOpenAutoFocus}
                            onCloseAutoFocus={returnFocus.onCloseAutoFocus}
                        >
                            <DrawerHeader>
                                <DrawerTitle>
                                    {isCreate
                                        ? t('brain.sources.createTitle')
                                        : t('brain.sources.editTitle')}
                                </DrawerTitle>
                                <DrawerDescription>
                                    {t('brain.sources.formDescription')}
                                </DrawerDescription>
                            </DrawerHeader>

                            <form
                                className="flex min-h-0 flex-1 flex-col overflow-clip"
                                noValidate
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    submit();
                                }}
                            >
                                <DrawerBody>
                                    <SourceFormFields
                                        form={form}
                                        canManageDisclosure={
                                            canManageDisclosure
                                        }
                                        canShare={
                                            editing?.scope_type === 'company'
                                        }
                                        trustRow={trustRow}
                                        remoteHost={remoteHost}
                                        matchingCredentials={
                                            matchingCredentials
                                        }
                                        canManageGitCredentials={
                                            canManageGitCredentials
                                        }
                                        onOfferCredential={onOfferCredential}
                                        onManageCredentials={() => {
                                            shouldRefreshCredentials.current = true;
                                        }}
                                    />
                                    {editing?.move_from_scope_id &&
                                    scopePicker ? (
                                        <SourceMoveSection
                                            key={editing.id}
                                            source={editing}
                                            fromScopeId={
                                                editing.move_from_scope_id
                                            }
                                            picker={scopePicker}
                                            canKeepSharing={
                                                editing.is_shared &&
                                                canManageDisclosure
                                            }
                                            disabled={
                                                form.processing || isFormDirty
                                            }
                                            unsavedFieldLabels={
                                                dirtyFieldLabels
                                            }
                                            isSaveBlockedByPendingMove={
                                                isSaveBlockedByPendingMove
                                            }
                                            onPendingDestinationChange={
                                                handlePendingDestinationChange
                                            }
                                            onMoved={onSuccess}
                                        />
                                    ) : null}
                                </DrawerBody>

                                <DrawerFooter>
                                    <FormFooterActions
                                        primaryLabel={
                                            isCreate
                                                ? t('brain.sources.saveCreate')
                                                : t('brain.sources.saveEdit')
                                        }
                                        isProcessing={form.processing}
                                        onCancel={cancel}
                                    />
                                </DrawerFooter>
                            </form>
                        </DrawerContent>
                    </Drawer>
                );
            }}
        </UnsavedChangesGuard>
    );
}

function sourceFormFieldLabel(
    translate: (key: string) => string,
    field: SourceFormDirtyFieldKey,
): string {
    switch (field) {
        case 'name':
            return translate('brain.sources.colName');
        case 'provider':
            return translate('brain.sources.colProvider');
        case 'remote_url':
            return translate('brain.sources.fieldRemoteUrl');
        case 'local_path':
            return translate('brain.sources.fieldLocalPath');
        case 'ref':
            return translate('brain.sources.fieldRef');
        case 'git_credential_id':
            return translate('brain.sources.fieldGitCredential');
        case 'path':
            return translate('brain.sources.fieldPath');
        case 'adapter':
            return translate('brain.sources.fieldAdapter');
        case 'default_visibility':
            return translate('brain.sources.fieldVisibility');
        case 'sync_interval_minutes':
            return translate('brain.sources.fieldSyncInterval');
        case 'is_shared':
            return translate('brain.sources.fieldShared');
    }
}
