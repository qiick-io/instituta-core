import { router, useForm } from '@inertiajs/react';
import { useEffect, useEffectEvent, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import SourcesController from '@/actions/App/Http/Controllers/Brain/SourcesController';
import { FormFooterActions } from '@/components/form-footer-actions';
import { SourceFormFields, type SourceSettingsRow } from './source-form-fields';
import type { SourceScopeOptions } from './source-scope-picker';
import { SourceMoveSection } from './source-move-section';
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

export type SourceDraft = {
    remoteUrl: string;
    gitCredentialId: string;
    provider: 'git' | 'github';
};

export type SourceFormRow = {
    id: string;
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
    scope_type: string;
    move_from_scope_id: string | null;
};

export type SourceForm = {
    name: string;
    provider: string;
    remote_url: string;
    local_path: string;
    ref: string;
    path: string;
    adapter: string;
    default_visibility: string;
    is_shared: boolean;
    sync_interval_minutes: string;
    git_credential_id: string;
};

const EMPTY_SOURCE_FORM: SourceForm = {
    name: '',
    provider: 'github',
    remote_url: '',
    local_path: '',
    ref: 'main',
    path: '',
    adapter: 'instituta',
    default_visibility: 'internal',
    is_shared: false,
    sync_interval_minutes: '',
    git_credential_id: '',
};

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
    canManageDisclosure = false,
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
    canManageDisclosure?: boolean;
}) {
    const { t } = useTranslation();
    const form = useForm<SourceForm>({ ...EMPTY_SOURCE_FORM });
    const returnFocus = useReturnFocus();
    const shouldRefreshCredentials = useRef(false);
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
        if (
            matchingCredentials.some((credential) => credential.id === selected)
        ) {
            return;
        }

        const next =
            !isLocal && matchingCredentials.length === 1
                ? matchingCredentials[0].id
                : '';
        if (next !== selected) {
            form.setData('git_credential_id', next);
        }
    });

    useEffect(() => {
        if (!open) {
            return;
        }

        const payload: SourceForm = editing
            ? {
                  name: editing.name,
                  provider: editing.provider,
                  remote_url: editing.remote_url ?? '',
                  local_path: editing.local_path ?? '',
                  ref: editing.ref ?? '',
                  path: editing.path ?? '',
                  adapter: editing.adapter,
                  default_visibility: editing.default_visibility,
                  is_shared: editing.is_shared,
                  sync_interval_minutes:
                      editing.sync_interval_minutes === null
                          ? '0'
                          : String(editing.sync_interval_minutes),
                  git_credential_id: editing.git_credential_id ?? '',
              }
            : {
                  ...EMPTY_SOURCE_FORM,
                  ...(draft && {
                      provider: draft.provider,
                      remote_url: draft.remoteUrl,
                      git_credential_id: draft.gitCredentialId,
                  }),
              };
        form.setDefaults({ ...payload });
        form.setData(payload);
        form.clearErrors();
        // eslint-disable-next-line react-hooks/exhaustive-deps -- Inertia form identity is unstable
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

    const submit = (): void => {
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
            isDirty={open && form.isDirty}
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
                                                form.processing || form.isDirty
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
