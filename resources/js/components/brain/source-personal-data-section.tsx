import { Shield } from 'lucide-react';
import { router } from '@inertiajs/react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import SourcePersonalDataController from '@/actions/App/Http/Controllers/Brain/SourcePersonalDataController';
import { PasswordInput } from '@/components/password-input';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { useReturnFocus } from '@/hooks/use-return-focus';

export type SourcePersonalDataRow = {
    id: string;
    name: string;
    allows_personal_data: boolean | null;
    personal_data_configuration: string | null;
    /** A change an API key asked for; only a person applies it. */
    personal_data_request?: {
        id: string;
        allows_personal_data: boolean;
    } | null;
};

export function SourcePersonalDataSection({
    source,
}: {
    source: SourcePersonalDataRow;
}) {
    const { t } = useTranslation();
    const buttonId = useId();
    const passwordId = useId();
    const returnFocus = useReturnFocus(`[id="${buttonId}"]`);
    const [confirmation, setConfirmation] = useState<string | null>(null);
    // The agent request shown when the decision started; a newer one is never answered by it.
    const [requestId, setRequestId] = useState<string | null>(null);
    const requestFor = (allowsPersonalData: boolean): string | null =>
        source.personal_data_request?.allows_personal_data ===
        allowsPersonalData
            ? source.personal_data_request.id
            : null;
    const [password, setPassword] = useState('');
    const [error, setError] = useState<string>();
    const [isSaving, setIsSaving] = useState(false);

    const closeConfirmation = (): void => {
        setConfirmation(null);
        setPassword('');
        setError(undefined);
    };

    const save = (
        configuration: string,
        allowsPersonalData: boolean,
        answeredRequestId: string | null,
    ): void => {
        setIsSaving(true);
        setError(undefined);

        router.patch(
            SourcePersonalDataController.url(source.id),
            {
                personal_data_configuration: configuration,
                allows_personal_data: allowsPersonalData,
                ...(allowsPersonalData ? { confirmed: true, password } : {}),
                ...(answeredRequestId
                    ? { policy_request_id: answeredRequestId }
                    : {}),
            },
            {
                preserveScroll: true,
                onSuccess: closeConfirmation,
                onError: (errors) => {
                    setPassword('');
                    setError(
                        errors.password ??
                            errors.personal_data_configuration ??
                            errors.confirmed ??
                            t('brain.sources.personalData.saveError'),
                    );
                },
                onFinish: () => setIsSaving(false),
            },
        );
    };

    if (source.allows_personal_data === null) {
        return null;
    }

    const configuration = source.personal_data_configuration;

    return (
        <div className="space-y-2 rounded-md border p-3">
            <p className="text-sm font-medium">
                {t('brain.sources.personalData.label')}
            </p>
            <p className="text-sm text-muted-foreground" role="status">
                {source.allows_personal_data
                    ? t('brain.sources.personalData.enabled')
                    : t('brain.sources.personalData.disabled')}
            </p>
            {configuration !== null && source.personal_data_request ? (
                <p className="text-sm text-muted-foreground" role="status">
                    {source.personal_data_request.allows_personal_data
                        ? t('brain.sources.personalData.requestedAllow')
                        : t('brain.sources.personalData.requestedDisable')}
                </p>
            ) : null}
            {configuration !== null ? (
                <Button
                    id={buttonId}
                    type="button"
                    size="sm"
                    variant="primary-outline"
                    disabled={isSaving}
                    onClick={() => {
                        if (source.allows_personal_data) {
                            save(configuration, false, requestFor(false));
                        } else {
                            setError(undefined);
                            setRequestId(requestFor(true));
                            setConfirmation(configuration);
                        }
                    }}
                >
                    <Shield aria-hidden="true" />
                    {source.allows_personal_data
                        ? t('brain.sources.personalData.disable')
                        : t('brain.sources.personalData.enable')}
                </Button>
            ) : null}
            {confirmation === null ? <FieldError>{error}</FieldError> : null}
            <AlertDialog
                open={confirmation !== null}
                onOpenChange={(isOpen) => {
                    if (!isOpen && !isSaving) {
                        closeConfirmation();
                    }
                }}
            >
                <AlertDialogContent
                    onOpenAutoFocus={returnFocus.onOpenAutoFocus}
                    onCloseAutoFocus={returnFocus.onCloseAutoFocus}
                >
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('brain.sources.personalData.confirmTitle', {
                                source: source.name,
                            })}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('brain.sources.personalData.consequence')}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <form
                        className="space-y-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            event.stopPropagation();
                            if (confirmation !== null && !isSaving) {
                                save(confirmation, true, requestId);
                            }
                        }}
                    >
                        <Field data-invalid={error !== undefined}>
                            <FieldLabel htmlFor={passwordId}>
                                {t('brain.sources.personalData.password')}
                            </FieldLabel>
                            <PasswordInput
                                id={passwordId}
                                autoComplete="current-password"
                                name="password"
                                value={password}
                                required
                                aria-invalid={error !== undefined}
                                aria-describedby={
                                    error === undefined
                                        ? undefined
                                        : `${passwordId}-error`
                                }
                                onChange={(event) =>
                                    setPassword(event.target.value)
                                }
                            />
                            <FieldError id={`${passwordId}-error`}>
                                {error}
                            </FieldError>
                        </Field>
                        <AlertDialogFooter>
                            <AlertDialogCancel disabled={isSaving}>
                                {t('common.cancel')}
                            </AlertDialogCancel>
                            <Button type="submit" disabled={isSaving}>
                                {t('brain.sources.personalData.enable')}
                            </Button>
                        </AlertDialogFooter>
                    </form>
                </AlertDialogContent>
            </AlertDialog>
        </div>
    );
}
