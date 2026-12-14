import type { InertiaFormProps } from '@inertiajs/react';
import type { ReactNode, RefObject } from 'react';
import { useEffect, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { CircleHelp } from 'lucide-react';
import { CollapsibleSection } from '@/components/collapsible-section';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Checkbox } from '@/components/ui/checkbox';
import { Separator } from '@/components/ui/separator';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import type { SourceCreationOptions, SourceForm } from './source-form-drawer';

export type SourceKind = 'github' | 'git' | 'local';
type Trust = 'untrusted' | 'reference' | 'authoritative';

export type SourceReview = SourceForm & {
    scope_type: string;
    scope_id: string;
    trust_level: Trust;
    allows_personal_data: boolean;
    source_name_confirmation: string;
    password: string;
    access_receipt: string;
};

const TRUST_LEVELS = ['untrusted', 'reference', 'authoritative'] as const;
const FORMATS = ['instituta', 'basic-memory', 'shadcn-registry', 'markdown'];
const VISIBILITIES = ['internal', 'public', 'restricted'];
const SYNC_INTERVALS = ['15', '60', '1440', '0'];

type Choice = { value: string; label: string; description?: string };

/** A tap-, click- and keyboard-operable help toggle beside a field label. */
function FieldHelp({ label, text }: { label: string; text: string }) {
    return (
        <Popover>
            <PopoverTrigger asChild>
                <button
                    type="button"
                    className="inline-flex size-6 items-center justify-center rounded-sm text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    aria-label={label}
                >
                    <CircleHelp aria-hidden="true" className="size-4" />
                </button>
            </PopoverTrigger>
            <PopoverContent
                aria-label={label}
                collisionPadding={16}
                className="w-auto max-w-[min(20rem,calc(100vw-2rem))] text-sm"
            >
                {text}
            </PopoverContent>
        </Popover>
    );
}

/** Draws a titled section without breaking the form's reading order. */
function WizardSection({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    return (
        <section className="grid gap-4">
            <div className="grid gap-2">
                <h3 className="text-sm font-semibold">{title}</h3>
                <Separator />
            </div>
            {children}
        </section>
    );
}

/** A labelled set of individually described, keyboard-operable choices. */
function ChoiceCards({
    id,
    error,
    label,
    choices,
    value,
    onChange,
    help,
}: {
    id?: string;
    error?: string;
    label: string;
    choices: Choice[];
    value: string;
    onChange: (choice: string) => void;
    help?: { label: string; text: string };
}) {
    const groupId = useId();
    const errorId = `${groupId}-error`;

    return (
        <fieldset id={id} tabIndex={id ? -1 : undefined} className="space-y-2">
            <legend
                className="flex items-center gap-1 text-sm font-medium"
                id={groupId}
            >
                <span>{label}</span>
                {help ? <FieldHelp {...help} /> : null}
            </legend>
            <RadioGroup
                aria-labelledby={groupId}
                aria-describedby={error ? errorId : undefined}
                value={value}
                onValueChange={onChange}
            >
                {choices.map((choice) => {
                    const choiceId = `${groupId}-${choice.value}`;

                    return (
                        <label
                            className="flex min-h-8 cursor-pointer items-start gap-3 rounded-md border p-3 has-data-[state=checked]:border-ring"
                            key={choice.value}
                        >
                            <RadioGroupItem
                                value={choice.value}
                                className="mt-0.5"
                                aria-labelledby={`${choiceId}-label`}
                                aria-invalid={Boolean(error)}
                                aria-describedby={
                                    error
                                        ? errorId
                                        : choice.description
                                          ? `${choiceId}-help`
                                          : undefined
                                }
                            />
                            <span className="grid gap-1">
                                <span
                                    className="text-sm font-medium"
                                    id={`${choiceId}-label`}
                                >
                                    {choice.label}
                                </span>
                                {choice.description ? (
                                    <span
                                        className="text-sm text-muted-foreground"
                                        id={`${choiceId}-help`}
                                    >
                                        {choice.description}
                                    </span>
                                ) : null}
                            </span>
                        </label>
                    );
                })}
            </RadioGroup>
            <FieldError id={errorId} role="none">
                {error}
            </FieldError>
        </fieldset>
    );
}

/** Keeps inline review errors bound to the corresponding control. */
function ReviewInput({
    form,
    name,
    label,
    hint,
    placeholder,
    help,
    isRequired = false,
}: {
    form: InertiaFormProps<SourceReview>;
    name: 'name' | 'ref' | 'path';
    label: string;
    hint?: string;
    placeholder?: string;
    help?: { label: string; text: string };
    isRequired?: boolean;
}) {
    const fieldId = `add-source-${name}`;
    const error = form.errors[name];

    return (
        <Field data-invalid={Boolean(error)}>
            <div className="flex items-center gap-1">
                <FieldLabel htmlFor={fieldId}>
                    {label}
                    {isRequired ? ' *' : null}
                </FieldLabel>
                {help ? <FieldHelp {...help} /> : null}
            </div>
            <Input
                id={fieldId}
                name={name}
                value={form.data[name]}
                placeholder={placeholder}
                autoComplete="off"
                required={isRequired}
                aria-invalid={Boolean(error)}
                aria-describedby={
                    error
                        ? `${fieldId}-error`
                        : hint
                          ? `${fieldId}-help`
                          : undefined
                }
                onChange={(event) => form.setData(name, event.target.value)}
            />
            {hint ? (
                <FieldDescription id={`${fieldId}-help`}>
                    {hint}
                </FieldDescription>
            ) : null}
            <FieldError id={`${fieldId}-error`} role="none">
                {error}
            </FieldError>
        </Field>
    );
}

/** The review step shows detected defaults and the policy decisions that apply on first sync. */
export function SourceOnboardingFields({
    form,
    options,
    declaredTrust,
    nameRef,
}: {
    form: InertiaFormProps<SourceReview>;
    options: SourceCreationOptions;
    declaredTrust: Trust | null;
    nameRef: RefObject<HTMLDivElement | null>;
}) {
    const { t } = useTranslation();
    const formatId = 'add-source-adapter';
    const shareId = 'add-source-is_shared';
    const isLocal = form.data.provider === 'local';
    const hasAdvancedErrors = Boolean(
        form.errors.default_visibility ||
        form.errors.is_shared ||
        form.errors.sync_interval_minutes,
    );
    const [isAdvancedOpen, setIsAdvancedOpen] = useState(hasAdvancedErrors);

    useEffect(() => {
        if (hasAdvancedErrors && !form.processing) {
            setIsAdvancedOpen(true);
        }
    }, [form.processing, hasAdvancedErrors]);

    return (
        <div ref={nameRef} className="grid gap-5">
            <SourceReviewValidationSummary
                errors={form.errors}
                isLocal={isLocal}
                options={options}
            />
            <WizardSection title={t('brain.sources.wizard.sections.source')}>
                <ReviewInput
                    form={form}
                    name="name"
                    label={t('brain.sources.colName')}
                    isRequired
                />
                <p className="rounded-md border p-3 text-sm wrap-anywhere text-muted-foreground">
                    {isLocal ? form.data.local_path : form.data.remote_url}
                </p>
                {!isLocal ? (
                    <ReviewInput
                        form={form}
                        name="ref"
                        label={t('brain.sources.wizard.branch')}
                        placeholder={t(
                            'brain.sources.wizard.branchPlaceholder',
                        )}
                        help={{
                            label: t('brain.sources.wizard.fieldHelp.branch'),
                            text: t(
                                'brain.sources.wizard.fieldHelp.branchText',
                            ),
                        }}
                    />
                ) : null}
                <ReviewInput
                    form={form}
                    name="path"
                    label={t('brain.sources.wizard.folder')}
                    placeholder={t('brain.sources.wizard.wholeSource')}
                    help={{
                        label: t('brain.sources.wizard.fieldHelp.folder'),
                        text: t('brain.sources.wizard.folderHint'),
                    }}
                />
                <Field data-invalid={form.errors.adapter ? true : undefined}>
                    <div className="flex items-center gap-1">
                        <FieldLabel htmlFor={formatId}>
                            {t('brain.sources.wizard.format')}
                        </FieldLabel>
                        <FieldHelp
                            label={t('brain.sources.wizard.fieldHelp.format')}
                            text={t(
                                'brain.sources.wizard.fieldHelp.formatText',
                            )}
                        />
                    </div>
                    <Select
                        value={form.data.adapter}
                        onValueChange={(value) =>
                            form.setData('adapter', value)
                        }
                    >
                        <SelectTrigger
                            id={formatId}
                            aria-invalid={Boolean(form.errors.adapter)}
                            aria-describedby={
                                form.errors.adapter
                                    ? `${formatId}-error`
                                    : undefined
                            }
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {FORMATS.map((format) => (
                                <SelectItem key={format} value={format}>
                                    {t(
                                        `brain.sources.wizard.formats.${format}`,
                                    )}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <FieldError id={`${formatId}-error`} role="none">
                        {form.errors.adapter}
                    </FieldError>
                </Field>
            </WizardSection>
            <WizardSection title={t('brain.sources.wizard.sections.access')}>
                {options.canManageTrust ? (
                    <ChoiceCards
                        id="add-source-trust_level"
                        error={form.errors.trust_level}
                        label={t('brain.sources.trust.title')}
                        choices={TRUST_LEVELS.map((value) => ({
                            value,
                            label: t(`brain.sources.trust.levels.${value}`),
                            description: t(
                                `brain.sources.trust.meanings.${value}`,
                            ),
                        }))}
                        value={form.data.trust_level}
                        onChange={(choice) =>
                            form.setData('trust_level', choice as Trust)
                        }
                        help={{
                            label: t('brain.sources.wizard.fieldHelp.trust'),
                            text: t('brain.sources.wizard.fieldHelp.trustText'),
                        }}
                    />
                ) : (
                    <div>
                        <p className="text-sm font-medium">
                            {t('brain.sources.trust.title')}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {t('brain.sources.wizard.trustDefault')}
                        </p>
                    </div>
                )}
                {options.canManageTrust &&
                declaredTrust &&
                declaredTrust !== 'authoritative' ? (
                    <p className="text-sm text-muted-foreground">
                        {t('brain.sources.wizard.trustCeiling', {
                            level: t(
                                `brain.sources.trust.levels.${declaredTrust}`,
                            ),
                        })}
                    </p>
                ) : null}
                {options.canManagePersonalData ? (
                    <ChoiceCards
                        id="add-source-allows_personal_data"
                        error={form.errors.allows_personal_data}
                        label={t('brain.sources.wizard.personalData')}
                        choices={['skip', 'include'].map((value) => ({
                            value,
                            label: t(
                                `brain.sources.wizard.personalDataChoices.${value}.title`,
                            ),
                            description: t(
                                `brain.sources.wizard.personalDataChoices.${value}.description`,
                            ),
                        }))}
                        value={
                            form.data.allows_personal_data ? 'include' : 'skip'
                        }
                        onChange={(choice) =>
                            form.setData(
                                'allows_personal_data',
                                choice === 'include',
                            )
                        }
                        help={{
                            label: t(
                                'brain.sources.wizard.fieldHelp.personalData',
                            ),
                            text: t(
                                'brain.sources.wizard.fieldHelp.personalDataText',
                            ),
                        }}
                    />
                ) : (
                    <div>
                        <p className="text-sm font-medium">
                            {t('brain.sources.wizard.personalData')}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'brain.sources.wizard.personalDataChoices.skip.title',
                            )}
                        </p>
                    </div>
                )}
            </WizardSection>
            <CollapsibleSection
                hint={t('brain.sources.wizard.advancedHint')}
                open={isAdvancedOpen}
                onOpenChange={setIsAdvancedOpen}
            >
                {options.canManageDisclosure ? (
                    <WizardSection
                        title={t('brain.sources.wizard.sections.whoCanRead')}
                    >
                        <ChoiceCards
                            id="add-source-default_visibility"
                            error={form.errors.default_visibility}
                            label={t('brain.sources.wizard.visibility')}
                            choices={VISIBILITIES.map((value) => ({
                                value,
                                label: t(
                                    `brain.sources.wizard.visibilities.${value}`,
                                ),
                            }))}
                            value={form.data.default_visibility}
                            onChange={(choice) =>
                                form.setData('default_visibility', choice)
                            }
                            help={{
                                label: t(
                                    'brain.sources.wizard.fieldHelp.visibility',
                                ),
                                text: t(
                                    'brain.sources.wizard.fieldHelp.visibilityText',
                                ),
                            }}
                        />
                        {options.scopeType === 'company' ? (
                            <Field
                                orientation="horizontal"
                                data-invalid={
                                    form.errors.is_shared ? true : undefined
                                }
                            >
                                <Checkbox
                                    id={shareId}
                                    aria-invalid={Boolean(
                                        form.errors.is_shared,
                                    )}
                                    aria-describedby={
                                        form.errors.is_shared
                                            ? `${shareId}-error`
                                            : undefined
                                    }
                                    checked={form.data.is_shared}
                                    onCheckedChange={(checked) =>
                                        form.setData(
                                            'is_shared',
                                            checked === true,
                                        )
                                    }
                                />
                                <FieldLabel htmlFor={shareId}>
                                    {t('brain.sources.wizard.shared')}
                                </FieldLabel>
                                <FieldError id={`${shareId}-error`} role="none">
                                    {form.errors.is_shared}
                                </FieldError>
                            </Field>
                        ) : null}
                    </WizardSection>
                ) : null}
                <WizardSection title={t('brain.sources.wizard.sections.sync')}>
                    <ChoiceCards
                        id="add-source-sync_interval_minutes"
                        error={form.errors.sync_interval_minutes}
                        label={t('brain.sources.wizard.syncTitle')}
                        choices={SYNC_INTERVALS.map((value) => ({
                            value,
                            label: t(
                                `brain.sources.wizard.syncIntervals.${value}`,
                            ),
                        }))}
                        value={form.data.sync_interval_minutes}
                        onChange={(choice) =>
                            form.setData('sync_interval_minutes', choice)
                        }
                        help={{
                            label: t('brain.sources.wizard.fieldHelp.sync'),
                            text: t('brain.sources.wizard.fieldHelp.syncText'),
                        }}
                    />
                </WizardSection>
            </CollapsibleSection>
        </div>
    );
}

/** Lists server errors and links to the controls available in this review. */
function SourceReviewValidationSummary({
    errors,
    isLocal,
    options,
}: {
    errors: InertiaFormProps<SourceReview>['errors'];
    isLocal: boolean;
    options: SourceCreationOptions;
}) {
    const { t } = useTranslation();
    const errorMessages = Object.entries(errors).filter(
        (entry): entry is [string, string] => {
            const message = entry[1];
            return typeof message === 'string' && message !== '';
        },
    );
    const linkedFields = new Set([
        'name',
        'path',
        'adapter',
        'sync_interval_minutes',
        ...(isLocal ? [] : ['ref']),
        ...(options.canManageDisclosure ? ['default_visibility'] : []),
        ...(options.canManageDisclosure && options.scopeType === 'company'
            ? ['is_shared']
            : []),
        ...(options.canManageTrust ? ['trust_level'] : []),
        ...(options.canManagePersonalData ? ['allows_personal_data'] : []),
    ]);

    return errorMessages.length > 0 ? (
        <div
            id="add-source-validation-summary"
            tabIndex={-1}
            className="rounded-md border border-destructive/40 bg-destructive/5 p-3 text-sm text-destructive"
        >
            <p className="font-medium">{t('a11y.fixHighlightedFields')}</p>
            <ul className="mt-2 list-disc space-y-1 pl-5">
                {errorMessages.map(([field, message]) => (
                    <li key={field}>
                        {linkedFields.has(field) ? (
                            <a
                                className="underline"
                                href={`#add-source-${field}`}
                            >
                                {message}
                            </a>
                        ) : (
                            message
                        )}
                    </li>
                ))}
            </ul>
        </div>
    ) : null;
}
