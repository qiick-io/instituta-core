import { Form } from '@inertiajs/react';
import { Copy } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { SettingsFormActions } from '@/components/settings-form-actions';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { copyTextWithFeedback } from '@/lib/clipboard';
import { update } from '@/routes/instance/integrations/mcp-oauth';

type McpOAuthSectionProps = {
    isAllowed: boolean;
    isCimdEnabled: boolean;
    hasValidIssuer: boolean;
    url: string;
};

/** Instance OAuth gate and connection steps for remote AI clients. */
export function McpOAuthSection({
    isAllowed,
    isCimdEnabled,
    hasValidIssuer,
    url,
}: McpOAuthSectionProps) {
    const { t } = useTranslation();
    const [isAllowedSelection, setIsAllowedSelection] = useState(isAllowed);
    const [isCimdEnabledSelection, setIsCimdEnabledSelection] =
        useState(isCimdEnabled);
    const [clipboardMessage, setClipboardMessage] = useState('');
    const urlField = useRef<HTMLInputElement>(null);
    const urlId = useId();

    const copyUrl = async () => {
        await copyTextWithFeedback({
            text: url,
            sourceField: urlField.current,
            onSuccess: () => setClipboardMessage(t('common.copied')),
            onFailure: () => {
                urlField.current?.select();
                setClipboardMessage(
                    t('settings.integrations.mcpOAuth.copyFailed'),
                );
            },
        });
    };

    return (
        <section className="space-y-4">
            <h2 className="text-base font-semibold">
                {t('settings.integrations.mcpOAuth.title')}
            </h2>
            <Form
                {...update.form()}
                className="space-y-6"
                // Only what changed: each switch keeps its own audit entry.
                transform={() => ({
                    ...(isAllowedSelection === isAllowed
                        ? {}
                        : { is_allowed: isAllowedSelection }),
                    ...(isCimdEnabledSelection === isCimdEnabled
                        ? {}
                        : { is_cimd_allowed: isCimdEnabledSelection }),
                })}
                options={{ preserveScroll: true }}
                noValidate
            >
                {({ errors, processing, recentlySuccessful }) => (
                    <>
                        <FieldGroup className="gap-6">
                            <SwitchField
                                label={t(
                                    'settings.integrations.mcpOAuth.allow',
                                )}
                                description={t(
                                    hasValidIssuer
                                        ? 'settings.integrations.mcpOAuth.description'
                                        : 'settings.integrations.mcpOAuth.issuerWarning',
                                )}
                                isChecked={isAllowedSelection}
                                onChange={setIsAllowedSelection}
                                isDisabled={processing}
                                error={errors.is_allowed}
                            />
                            <SwitchField
                                label={t(
                                    'settings.integrations.mcpOAuth.allowCimd',
                                )}
                                description={t(
                                    'settings.integrations.mcpOAuth.cimdDescription',
                                )}
                                isChecked={isCimdEnabledSelection}
                                onChange={setIsCimdEnabledSelection}
                                isDisabled={processing}
                                error={errors.is_cimd_allowed}
                            />
                        </FieldGroup>
                        <SettingsFormActions
                            processing={processing}
                            recentlySuccessful={recentlySuccessful}
                            isDirty={
                                isAllowedSelection !== isAllowed ||
                                isCimdEnabledSelection !== isCimdEnabled
                            }
                        />
                    </>
                )}
            </Form>
            <Field>
                <FieldLabel htmlFor={urlId}>
                    {t('settings.integrations.mcpOAuth.url')}
                </FieldLabel>
                <div className="flex items-center gap-2">
                    <Input id={urlId} value={url} readOnly ref={urlField} />
                    <Button
                        type="button"
                        variant="primary-outline"
                        onClick={copyUrl}
                    >
                        <Copy aria-hidden="true" />
                        {t('settings.integrations.mcpOAuth.copy')}
                    </Button>
                </div>
                <span role="status" className="text-sm text-muted-foreground">
                    {clipboardMessage}
                </span>
            </Field>
            <dl className="space-y-3 text-sm">
                <div>
                    <dt className="font-medium">
                        {t('settings.integrations.mcpOAuth.claude')}
                    </dt>
                    <dd className="text-muted-foreground">
                        {t('settings.integrations.mcpOAuth.claudeInstructions')}
                    </dd>
                </div>
                <div>
                    <dt className="font-medium">
                        {t('settings.integrations.mcpOAuth.chatGpt')}
                    </dt>
                    <dd className="text-muted-foreground">
                        {t(
                            'settings.integrations.mcpOAuth.chatGptInstructions',
                        )}
                    </dd>
                </div>
                <div>
                    <dt className="font-medium">
                        {t('settings.integrations.mcpOAuth.claudeCode')}
                    </dt>
                    <dd className="text-muted-foreground">
                        {t(
                            'settings.integrations.mcpOAuth.claudeCodeInstructions',
                        )}
                    </dd>
                    <dd>
                        <code className="wrap-anywhere">{`claude mcp add --transport http instituta ${url}`}</code>
                    </dd>
                </div>
            </dl>
        </section>
    );
}

function SwitchField({
    label,
    description,
    isChecked,
    onChange,
    isDisabled,
    error,
}: {
    label: string;
    description: string;
    isChecked: boolean;
    onChange: (isChecked: boolean) => void;
    isDisabled: boolean;
    error?: string;
}) {
    const id = useId();

    return (
        <Field data-invalid={error ? true : undefined}>
            <div className="flex items-center gap-3">
                <Switch
                    id={id}
                    checked={isChecked}
                    onCheckedChange={onChange}
                    disabled={isDisabled}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={
                        error ? `${id}-error ${id}-hint` : `${id}-hint`
                    }
                />
                <FieldLabel htmlFor={id}>{label}</FieldLabel>
            </div>
            <FieldDescription id={`${id}-hint`}>{description}</FieldDescription>
            <FieldError id={`${id}-error`}>{error}</FieldError>
        </Field>
    );
}
