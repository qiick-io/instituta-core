import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';

/** The switch for phone notifications in the General settings form. */
export function PushSettingSection({
    isEnabled,
    isConfigured,
    onChange,
    error,
}: {
    isEnabled: boolean;
    /** False while the stored keys that identify the instance to push services cannot be read. */
    isConfigured: boolean;
    onChange: (isEnabled: boolean) => void;
    error?: string;
}) {
    const { t } = useTranslation();

    return (
        <div className="space-y-6">
            <Heading
                variant="small"
                title={t('settings.phoneNotifications.title')}
                description={t(
                    'settings.phoneNotifications.instance.description',
                )}
            />
            <input
                type="hidden"
                name="is_push_enabled"
                value={isEnabled ? '1' : '0'}
            />
            <Field data-invalid={error ? true : undefined}>
                <div className="flex items-center gap-3">
                    <Checkbox
                        id="is_push_enabled"
                        checked={isEnabled}
                        onCheckedChange={(checked) =>
                            onChange(checked === true)
                        }
                        aria-invalid={error ? true : undefined}
                        aria-describedby={
                            error ? 'push-enabled-error' : 'push-enabled-hint'
                        }
                    />
                    <FieldLabel htmlFor="is_push_enabled">
                        {t('settings.phoneNotifications.instance.label')}
                    </FieldLabel>
                </div>
                <FieldDescription id="push-enabled-hint">
                    {isConfigured
                        ? t('settings.phoneNotifications.instance.hint')
                        : t('settings.phoneNotifications.instance.missingKeys')}
                </FieldDescription>
                <FieldError id="push-enabled-error">{error}</FieldError>
            </Field>
        </div>
    );
}
