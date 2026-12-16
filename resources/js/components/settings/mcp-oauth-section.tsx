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
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { copyTextWithFeedback } from '@/lib/clipboard';
import { update } from '@/routes/instance/integrations/mcp-oauth';
import { update as updateCimd } from '@/routes/instance/integrations/mcp-oauth/cimd';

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
    const toggleId = useId();
    const descriptionId = useId();
    const cimdToggleId = useId();
    const cimdDescriptionId = useId();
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
                className="space-y-4"
                transform={() => ({ is_allowed: isAllowedSelection })}
                options={{ preserveScroll: true }}
            >
                {({ errors, processing, recentlySuccessful }) => (
                    <>
                        <Field data-invalid={Boolean(errors.is_allowed)}>
                            <div className="flex items-center gap-3">
                                <Switch
                                    id={toggleId}
                                    checked={isAllowedSelection}
                                    onCheckedChange={setIsAllowedSelection}
                                    aria-describedby={descriptionId}
                                    disabled={processing}
                                />
                                <FieldLabel htmlFor={toggleId}>
                                    {t('settings.integrations.mcpOAuth.allow')}
                                </FieldLabel>
                            </div>
                            <FieldDescription id={descriptionId}>
                                {t(
                                    hasValidIssuer
                                        ? 'settings.integrations.mcpOAuth.description'
                                        : 'settings.integrations.mcpOAuth.issuerWarning',
                                )}
                            </FieldDescription>
                            <FieldError>{errors.is_allowed}</FieldError>
                        </Field>
                        <SettingsFormActions
                            processing={processing}
                            recentlySuccessful={recentlySuccessful}
                        />
                    </>
                )}
            </Form>
            <Form
                {...updateCimd.form()}
                aria-label={t('settings.integrations.mcpOAuth.allowCimd')}
                className="space-y-4"
                transform={() => ({ is_allowed: isCimdEnabledSelection })}
                options={{ preserveScroll: true }}
            >
                {({ errors, processing, recentlySuccessful }) => (
                    <>
                        <Field data-invalid={Boolean(errors.is_allowed)}>
                            <div className="flex items-center gap-3">
                                <Switch
                                    id={cimdToggleId}
                                    checked={isCimdEnabledSelection}
                                    onCheckedChange={setIsCimdEnabledSelection}
                                    aria-describedby={cimdDescriptionId}
                                    disabled={processing}
                                />
                                <FieldLabel htmlFor={cimdToggleId}>
                                    {t(
                                        'settings.integrations.mcpOAuth.allowCimd',
                                    )}
                                </FieldLabel>
                            </div>
                            <FieldDescription id={cimdDescriptionId}>
                                {t(
                                    'settings.integrations.mcpOAuth.cimdDescription',
                                )}
                            </FieldDescription>
                            <FieldError>{errors.is_allowed}</FieldError>
                        </Field>
                        <SettingsFormActions
                            processing={processing}
                            recentlySuccessful={recentlySuccessful}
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
