import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import InstanceSecuritySettingsController from '@/actions/App/Http/Controllers/Settings/InstanceSecuritySettingsController';
import Heading from '@/components/heading';
import { SettingsFormActions } from '@/components/settings-form-actions';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { edit as editSecurity } from '@/routes/instance/security';
import type { InstanceSettingsForm } from '@/types';
import AppLayout from '@/layouts/app-layout';
import { edit as editProfile } from '@/routes/profile';
import SettingsLayout from '@/layouts/settings/layout';

type SecurityInstanceSettings = Pick<
    InstanceSettingsForm,
    | 'login_max_attempts'
    | 'login_lockout_threshold'
    | 'login_lockout_minutes'
    | 'two_factor_required'
    | 'password_reject_compromised'
    | 'ingest_denylist'
>;

type Props = {
    instance: SecurityInstanceSettings;
};

/** Mirrors UpdateInstanceSecuritySettingsRequest's limit on the typed denylist. */
const INGEST_DENYLIST_MAX_LENGTH = 10000;

function buildFormState(instance: SecurityInstanceSettings) {
    return {
        login_max_attempts: instance.login_max_attempts,
        login_lockout_threshold: instance.login_lockout_threshold,
        login_lockout_minutes: instance.login_lockout_minutes,
        two_factor_required: instance.two_factor_required,
        password_reject_compromised: instance.password_reject_compromised,
    };
}

/**
 * Settings → Authentication & Security: the opt-in password breach check, login attempts per
 * minute, required two-factor authentication, and the never-ingest denylist that refuses
 * matching repositories. The password policy itself is the fleet's
 * fixed strong policy (qiick/laravel-access). Copied from Excubia / externa without Excubia's SSO section.
 */
export default function InstanceSecuritySettingsPage({ instance }: Props) {
    const { t } = useTranslation();
    const layoutProps = {
        breadcrumbs: [
            { title: t('settingsNavigation.title'), href: editProfile() },
            {
                title: t('settingsNavigation.items.authentication-security'),
                href: editSecurity(),
            },
        ],
    };
    const [form, setForm] = useState(() => buildFormState(instance));

    return (
        <AppLayout {...layoutProps}>
            <SettingsLayout>
                <Head
                    title={t(
                        'settingsNavigation.items.authentication-security',
                    )}
                />

                <h1 className="sr-only">
                    {t('settingsNavigation.items.authentication-security')}
                </h1>

                <Form
                    {...InstanceSecuritySettingsController.update.form()}
                    options={{ preserveScroll: true }}
                    className="space-y-12"
                    noValidate
                >
                    {({ processing, recentlySuccessful, errors }) => (
                        <>
                            <input
                                type="hidden"
                                name="two_factor_required"
                                value={form.two_factor_required ? '1' : '0'}
                            />
                            <input
                                type="hidden"
                                name="password_reject_compromised"
                                value={
                                    form.password_reject_compromised ? '1' : '0'
                                }
                            />

                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title={t(
                                        'settingsNavigation.items.authentication-security',
                                    )}
                                    description={t(
                                        'settings.instance.securityDescription',
                                    )}
                                />

                                <FieldGroup className="gap-6">
                                    <Field
                                        data-invalid={
                                            errors.password_reject_compromised
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <div className="flex items-center gap-3">
                                            <Checkbox
                                                id="password_reject_compromised"
                                                checked={
                                                    form.password_reject_compromised
                                                }
                                                onCheckedChange={(checked) =>
                                                    setForm((current) => ({
                                                        ...current,
                                                        password_reject_compromised:
                                                            checked === true,
                                                    }))
                                                }
                                                aria-invalid={
                                                    errors.password_reject_compromised
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    errors.password_reject_compromised
                                                        ? 'password-reject-compromised-error'
                                                        : 'password-reject-compromised-hint'
                                                }
                                            />
                                            <FieldLabel htmlFor="password_reject_compromised">
                                                {t(
                                                    'settings.instance.passwordRejectCompromised',
                                                )}
                                            </FieldLabel>
                                        </div>
                                        <FieldDescription
                                            id="password-reject-compromised-hint"
                                            className="pl-8"
                                        >
                                            {t(
                                                'settings.instance.passwordRejectCompromisedHint',
                                            )}
                                        </FieldDescription>
                                        <FieldError id="password-reject-compromised-error">
                                            {errors.password_reject_compromised}
                                        </FieldError>
                                    </Field>

                                    <Field
                                        data-invalid={
                                            errors.login_max_attempts
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="login_max_attempts">
                                            {t(
                                                'settings.instance.loginMaxAttempts',
                                            )}
                                        </FieldLabel>
                                        <Input
                                            id="login_max_attempts"
                                            name="login_max_attempts"
                                            type="number"
                                            min={1}
                                            max={100}
                                            value={form.login_max_attempts}
                                            onChange={(event) =>
                                                setForm((current) => ({
                                                    ...current,
                                                    login_max_attempts: Number(
                                                        event.target.value,
                                                    ),
                                                }))
                                            }
                                            aria-invalid={
                                                errors.login_max_attempts
                                                    ? true
                                                    : undefined
                                            }
                                            aria-describedby={
                                                errors.login_max_attempts
                                                    ? 'login-max-attempts-error'
                                                    : undefined
                                            }
                                        />
                                        <FieldError id="login-max-attempts-error">
                                            {errors.login_max_attempts}
                                        </FieldError>
                                    </Field>

                                    <Field
                                        data-invalid={
                                            errors.login_lockout_threshold
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="login_lockout_threshold">
                                            {t(
                                                'settings.instance.loginLockoutThreshold',
                                            )}
                                        </FieldLabel>
                                        <FieldDescription>
                                            {t(
                                                'settings.instance.loginLockoutThresholdDescription',
                                            )}
                                        </FieldDescription>
                                        <Input
                                            id="login_lockout_threshold"
                                            name="login_lockout_threshold"
                                            type="number"
                                            min={1}
                                            max={100}
                                            value={form.login_lockout_threshold}
                                            onChange={(event) =>
                                                setForm((current) => ({
                                                    ...current,
                                                    login_lockout_threshold:
                                                        Number(
                                                            event.target.value,
                                                        ),
                                                }))
                                            }
                                            aria-invalid={
                                                errors.login_lockout_threshold
                                                    ? true
                                                    : undefined
                                            }
                                        />
                                        <FieldError>
                                            {errors.login_lockout_threshold}
                                        </FieldError>
                                    </Field>

                                    <Field
                                        data-invalid={
                                            errors.login_lockout_minutes
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="login_lockout_minutes">
                                            {t(
                                                'settings.instance.loginLockoutMinutes',
                                            )}
                                        </FieldLabel>
                                        <FieldDescription>
                                            {t(
                                                'settings.instance.loginLockoutMinutesDescription',
                                            )}
                                        </FieldDescription>
                                        <Input
                                            id="login_lockout_minutes"
                                            name="login_lockout_minutes"
                                            type="number"
                                            min={1}
                                            max={1440}
                                            value={form.login_lockout_minutes}
                                            onChange={(event) =>
                                                setForm((current) => ({
                                                    ...current,
                                                    login_lockout_minutes:
                                                        Number(
                                                            event.target.value,
                                                        ),
                                                }))
                                            }
                                            aria-invalid={
                                                errors.login_lockout_minutes
                                                    ? true
                                                    : undefined
                                            }
                                        />
                                        <FieldError>
                                            {errors.login_lockout_minutes}
                                        </FieldError>
                                    </Field>

                                    <Field
                                        data-invalid={
                                            errors.two_factor_required
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <div className="flex items-center gap-3">
                                            <Checkbox
                                                id="two_factor_required"
                                                checked={
                                                    form.two_factor_required
                                                }
                                                onCheckedChange={(checked) =>
                                                    setForm((current) => ({
                                                        ...current,
                                                        two_factor_required:
                                                            checked === true,
                                                    }))
                                                }
                                                aria-invalid={
                                                    errors.two_factor_required
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    errors.two_factor_required
                                                        ? 'two-factor-required-error'
                                                        : 'two-factor-required-hint'
                                                }
                                            />
                                            <FieldLabel htmlFor="two_factor_required">
                                                {t(
                                                    'settings.instance.twoFactorRequired',
                                                )}
                                            </FieldLabel>
                                        </div>
                                        <FieldDescription
                                            id="two-factor-required-hint"
                                            className="pl-8"
                                        >
                                            {t(
                                                'settings.instance.twoFactorRequiredHint',
                                            )}
                                        </FieldDescription>
                                        <FieldError id="two-factor-required-error">
                                            {errors.two_factor_required}
                                        </FieldError>
                                    </Field>
                                </FieldGroup>
                            </div>

                            <IngestDenylistSection
                                defaultValue={instance.ingest_denylist.join(
                                    '\n',
                                )}
                                error={errors.ingest_denylist}
                            />

                            <SettingsFormActions
                                processing={processing}
                                recentlySuccessful={recentlySuccessful}
                                data-test="instance-security-settings-save"
                            />
                        </>
                    )}
                </Form>
            </SettingsLayout>
        </AppLayout>
    );
}

/**
 * Never-ingest denylist: tokens typed one per line or comma-separated; the server trims,
 * lowercases and drops empties before storing the instance setting.
 */
function IngestDenylistSection({
    defaultValue,
    error,
}: {
    defaultValue: string;
    error?: string;
}) {
    const { t } = useTranslation();

    return (
        <div className="space-y-6">
            <Heading
                variant="small"
                title={t('settings.instance.ingestDenylist')}
                description={t('settings.instance.ingestDenylistDescription')}
            />

            <Field data-invalid={error ? true : undefined}>
                <FieldLabel htmlFor="ingest_denylist">
                    {t('settings.instance.ingestDenylistLabel')}
                </FieldLabel>
                <FieldDescription id="ingest-denylist-hint">
                    {t('settings.instance.ingestDenylistHint')}
                </FieldDescription>
                <Textarea
                    id="ingest_denylist"
                    name="ingest_denylist"
                    rows={4}
                    maxLength={INGEST_DENYLIST_MAX_LENGTH}
                    defaultValue={defaultValue}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={
                        error ? 'ingest-denylist-error' : 'ingest-denylist-hint'
                    }
                />
                <FieldError id="ingest-denylist-error">{error}</FieldError>
            </Field>
        </div>
    );
}
