import { RotateCcw } from 'lucide-react';
import { Form, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import MailSettingsController from '@/actions/App/Http/Controllers/Settings/MailSettingsController';
import Heading from '@/components/heading';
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
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';

export type TemplateFields = {
    subject: string;
    body: string;
    action_label: string;
};

export type TemplateType = 'verification' | 'reset' | 'invitation';

export type TemplatesByLocale = Record<string, TemplateFields>;

export type TemplatesMap = Record<TemplateType, TemplatesByLocale>;

export type PlaceholdersMap = Record<TemplateType, string[]>;

const TEMPLATE_TYPES: TemplateType[] = ['verification', 'reset', 'invitation'];

function previewSamples(appName: string): Record<string, string> {
    return {
        app_name: appName,
        user_name: 'Alex Example',
        organization_name: 'Acme',
        url: 'https://example.test/action',
        expire_minutes: '60',
    };
}

function replacePlaceholders(text: string, samples: Record<string, string>) {
    return Object.entries(samples).reduce(
        (result, [name, value]) => result.replaceAll(`{{${name}}}`, value),
        text,
    );
}

function cloneTemplates(templates: TemplatesMap): TemplatesMap {
    return structuredClone(templates);
}

type MailTemplatesEditorProps = {
    templates: TemplatesMap;
    defaults: TemplatesMap;
    placeholders: PlaceholdersMap;
    availableLocales: Record<string, string>;
};

type FormErrors = Record<string, string | undefined>;

type MailTemplatesFieldsProps = {
    templates: TemplatesMap;
    localeCodes: string[];
    availableLocales: Record<string, string>;
    activeType: TemplateType;
    activeLocale: string;
    current: TemplateFields;
    currentPlaceholders: string[];
    previewSubject: string;
    previewParagraphs: string[];
    previewAction: string;
    previewUrl: string;
    errors: FormErrors;
    processing: boolean;
    recentlySuccessful: boolean;
    onTypeChange: (type: TemplateType) => void;
    onLocaleChange: (locale: string) => void;
    onFieldChange: (field: keyof TemplateFields, value: string) => void;
    onRestoreDefaults: () => void;
};

/**
 * Form fields + preview for one active template type/locale.
 */
function MailTemplatesFields({
    templates,
    localeCodes,
    availableLocales,
    activeType,
    activeLocale,
    current,
    currentPlaceholders,
    previewSubject,
    previewParagraphs,
    previewAction,
    previewUrl,
    errors,
    processing,
    recentlySuccessful,
    onTypeChange,
    onLocaleChange,
    onFieldChange,
    onRestoreDefaults,
}: MailTemplatesFieldsProps) {
    const { t } = useTranslation();
    const errorFor = (field: keyof TemplateFields) =>
        errors[`templates.${activeType}.${activeLocale}.${field}`];

    return (
        <>
            {TEMPLATE_TYPES.map((type) =>
                localeCodes.map((locale) => {
                    const fields = templates[type][locale];

                    return (
                        <div key={`${type}-${locale}`} className="hidden">
                            <input
                                type="hidden"
                                name={`templates[${type}][${locale}][subject]`}
                                value={fields.subject}
                            />
                            <input
                                type="hidden"
                                name={`templates[${type}][${locale}][body]`}
                                value={fields.body}
                            />
                            <input
                                type="hidden"
                                name={`templates[${type}][${locale}][action_label]`}
                                value={fields.action_label}
                            />
                        </div>
                    );
                }),
            )}

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('settings.instance.emailTemplates.title')}
                    description={t(
                        'settings.instance.emailTemplates.description',
                    )}
                />

                <RadioGroup
                    value={activeType}
                    onValueChange={(value) =>
                        onTypeChange(value as TemplateType)
                    }
                    aria-label={t('settings.instance.emailTemplates.typeLabel')}
                    className="flex flex-wrap gap-4"
                    data-test="email-template-type"
                >
                    {TEMPLATE_TYPES.map((type) => (
                        <div key={type} className="flex items-center gap-2">
                            <RadioGroupItem
                                value={type}
                                id={`email-template-type-${type}`}
                            />
                            <Label htmlFor={`email-template-type-${type}`}>
                                {t(
                                    `settings.instance.emailTemplates.types.${type}`,
                                )}
                            </Label>
                        </div>
                    ))}
                </RadioGroup>

                <div
                    id={`email-template-panel-${activeType}`}
                    role="region"
                    aria-labelledby={`email-template-type-${activeType}`}
                    data-test="email-template-panel"
                    data-template-type={activeType}
                >
                    <FieldGroup>
                        <Field>
                            <FieldLabel htmlFor="email-template-locale">
                                {t('settings.instance.emailTemplates.locale')}
                            </FieldLabel>
                            <Select
                                value={activeLocale}
                                onValueChange={onLocaleChange}
                            >
                                <SelectTrigger
                                    id="email-template-locale"
                                    className="w-full"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {Object.entries(availableLocales).map(
                                        ([code, label]) => (
                                            <SelectItem key={code} value={code}>
                                                {label}
                                            </SelectItem>
                                        ),
                                    )}
                                </SelectContent>
                            </Select>
                        </Field>

                        <Field
                            data-invalid={
                                errorFor('subject') ? true : undefined
                            }
                        >
                            <FieldLabel htmlFor="email-template-subject">
                                {t('settings.instance.emailTemplates.subject')}
                            </FieldLabel>
                            <Input
                                id="email-template-subject"
                                value={current.subject}
                                onChange={(event) =>
                                    onFieldChange('subject', event.target.value)
                                }
                                aria-invalid={
                                    errorFor('subject') ? true : undefined
                                }
                            />
                            <FieldError>{errorFor('subject')}</FieldError>
                        </Field>

                        <Field
                            data-invalid={errorFor('body') ? true : undefined}
                        >
                            <FieldLabel htmlFor="email-template-body">
                                {t('settings.instance.emailTemplates.body')}
                            </FieldLabel>
                            <Textarea
                                id="email-template-body"
                                value={current.body}
                                rows={8}
                                onChange={(event) =>
                                    onFieldChange('body', event.target.value)
                                }
                                aria-invalid={
                                    errorFor('body') ? true : undefined
                                }
                            />
                            <FieldDescription>
                                {t(
                                    'settings.instance.emailTemplates.placeholdersHint',
                                    {
                                        placeholders: currentPlaceholders
                                            .map((name) => `{{${name}}}`)
                                            .join(', '),
                                    },
                                )}
                            </FieldDescription>
                            <FieldError>{errorFor('body')}</FieldError>
                        </Field>

                        <Field
                            data-invalid={
                                errorFor('action_label') ? true : undefined
                            }
                        >
                            <FieldLabel htmlFor="email-template-action">
                                {t(
                                    'settings.instance.emailTemplates.actionLabel',
                                )}
                            </FieldLabel>
                            <Input
                                id="email-template-action"
                                value={current.action_label}
                                onChange={(event) =>
                                    onFieldChange(
                                        'action_label',
                                        event.target.value,
                                    )
                                }
                                aria-invalid={
                                    errorFor('action_label') ? true : undefined
                                }
                            />
                            <FieldError>{errorFor('action_label')}</FieldError>
                        </Field>

                        <Button
                            type="button"
                            variant="primary-outline"
                            onClick={onRestoreDefaults}
                        >
                            <RotateCcw aria-hidden="true" />
                            {t(
                                'settings.instance.emailTemplates.restoreDefaults',
                            )}
                        </Button>
                    </FieldGroup>
                </div>
            </div>

            <div className="space-y-4">
                <Heading
                    variant="small"
                    title={t('settings.instance.emailTemplates.previewTitle')}
                    description={t(
                        'settings.instance.emailTemplates.previewDescription',
                    )}
                />

                <div
                    className="space-y-4 rounded-lg border bg-muted/40 p-4"
                    aria-live="polite"
                >
                    <p className="text-sm font-medium">{previewSubject}</p>
                    {previewParagraphs.map((paragraph, index) => (
                        <p
                            key={`${index}-${paragraph.slice(0, 24)}`}
                            className="text-sm whitespace-pre-wrap text-muted-foreground"
                        >
                            {paragraph}
                        </p>
                    ))}
                    {previewAction ? (
                        <p>
                            <span className="inline-flex h-control items-center rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground">
                                {previewAction}
                            </span>
                        </p>
                    ) : null}
                    <p className="text-xs break-all text-muted-foreground">
                        {previewUrl}
                    </p>
                </div>
            </div>

            <SettingsFormActions
                processing={processing}
                recentlySuccessful={recentlySuccessful}
                data-test="instance-email-templates-save"
            />
        </>
    );
}

/**
 * Editable transactional templates for Instance → Mail (Signaculum-shaped).
 */
export function MailTemplatesEditor({
    templates: initialTemplates,
    defaults,
    placeholders,
    availableLocales,
}: MailTemplatesEditorProps) {
    const { name } = usePage().props;
    const samples = useMemo(
        () =>
            previewSamples(
                typeof name === 'string' && name !== '' ? name : 'App',
            ),
        [name],
    );
    const localeCodes = Object.keys(availableLocales);
    const [templates, setTemplates] = useState(() =>
        cloneTemplates(initialTemplates),
    );
    const [activeType, setActiveType] = useState<TemplateType>('verification');
    const [activeLocale, setActiveLocale] = useState(localeCodes[0] ?? 'en');

    const current = templates[activeType][activeLocale];
    const currentDefaults = defaults[activeType][activeLocale];
    const currentPlaceholders = placeholders[activeType] ?? [];

    const previewSubject = useMemo(
        () => replacePlaceholders(current.subject, samples),
        [current.subject, samples],
    );
    const previewBody = useMemo(
        () => replacePlaceholders(current.body, samples),
        [current.body, samples],
    );
    const previewAction = useMemo(
        () => replacePlaceholders(current.action_label, samples),
        [current.action_label, samples],
    );
    const previewParagraphs = useMemo(
        () =>
            previewBody
                .split(/\n\s*\n/)
                .map((paragraph) => paragraph.trim())
                .filter(Boolean),
        [previewBody],
    );

    const updateCurrent = (field: keyof TemplateFields, value: string) => {
        setTemplates((previous) => ({
            ...previous,
            [activeType]: {
                ...previous[activeType],
                [activeLocale]: {
                    ...previous[activeType][activeLocale],
                    [field]: value,
                },
            },
        }));
    };

    const restoreDefaults = () => {
        setTemplates((previous) => ({
            ...previous,
            [activeType]: {
                ...previous[activeType],
                [activeLocale]: { ...currentDefaults },
            },
        }));
    };

    return (
        <Form
            {...MailSettingsController.update.form()}
            options={{ preserveScroll: true }}
            className="space-y-12"
            noValidate
        >
            {({ processing, recentlySuccessful, errors }) => (
                <MailTemplatesFields
                    templates={templates}
                    localeCodes={localeCodes}
                    availableLocales={availableLocales}
                    activeType={activeType}
                    activeLocale={activeLocale}
                    current={current}
                    currentPlaceholders={currentPlaceholders}
                    previewSubject={previewSubject}
                    previewParagraphs={previewParagraphs}
                    previewAction={previewAction}
                    previewUrl={samples.url}
                    errors={errors}
                    processing={processing}
                    recentlySuccessful={recentlySuccessful}
                    onTypeChange={setActiveType}
                    onLocaleChange={setActiveLocale}
                    onFieldChange={updateCurrent}
                    onRestoreDefaults={restoreDefaults}
                />
            )}
        </Form>
    );
}
