import type { InertiaFormProps } from "@inertiajs/react";
import type { ReactNode, RefObject } from "react";
import { useId } from "react";
import { useTranslation } from "react-i18next";
import { ChevronDown, CircleHelp } from "lucide-react";
import InputError from "@/components/input-error";
import PasswordInput from "@/components/password-input";
import { Button } from "@/components/ui/button";
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from "@/components/ui/collapsible";
import { Field, FieldDescription, FieldLabel } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { RadioGroup, RadioGroupItem } from "@/components/ui/radio-group";
import { Checkbox } from "@/components/ui/checkbox";
import { Separator } from "@/components/ui/separator";
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/components/ui/select";
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from "@/components/ui/tooltip";
import type { SourceCreationOptions, SourceForm } from "./source-form-drawer";

export type SourceKind = "github" | "git" | "local";
type Trust = "untrusted" | "reference" | "authoritative";

export type SourceReview = SourceForm & {
    trust_level: Trust;
    allows_personal_data: boolean;
    source_name_confirmation: string;
    password: string;
    access_receipt: string;
};

const TRUST_LEVELS = ["untrusted", "reference", "authoritative"] as const;
const FORMATS = ["instituta", "basic-memory", "shadcn-registry", "markdown"];
const VISIBILITIES = ["internal", "public", "restricted"];
const SYNC_INTERVALS = ["15", "60", "1440", "0"];

type Choice = { value: string; label: string; description?: string };

/** Adds compact, keyboard-accessible help beside a field label. */
function FieldHelp({ label, text }: { label: string; text: string }) {
    const helpId = useId();

    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <button
                    type="button"
                    className="inline-flex size-6 items-center justify-center rounded-sm text-muted-foreground hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    aria-label={label}
                    aria-describedby={helpId}
                >
                    <CircleHelp aria-hidden="true" className="size-4" />
                </button>
            </TooltipTrigger>
            <TooltipContent id={helpId}>{text}</TooltipContent>
        </Tooltip>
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
    label,
    choices,
    value,
    onChange,
    help,
}: {
    label: string;
    choices: Choice[];
    value: string;
    onChange: (choice: string) => void;
    help?: { label: string; text: string };
}) {
    const groupId = useId();

    return (
        <fieldset className="space-y-2">
            <legend
                className="flex items-center gap-1 text-sm font-medium"
                id={groupId}
            >
                <span>{label}</span>
                {help ? <FieldHelp {...help} /> : null}
            </legend>
            <RadioGroup
                aria-labelledby={groupId}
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
                                aria-describedby={
                                    choice.description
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
}: {
    form: InertiaFormProps<SourceReview>;
    name: "name" | "ref" | "path" | "source_name_confirmation" | "password";
    label: string;
    hint?: string;
    placeholder?: string;
    help?: { label: string; text: string };
}) {
    const fieldId = useId();
    const error = form.errors[name];
    const Control = name === "password" ? PasswordInput : Input;

    return (
        <Field data-invalid={Boolean(error)}>
            <div className="flex items-center gap-1">
                <FieldLabel htmlFor={fieldId}>{label}</FieldLabel>
                {help ? <FieldHelp {...help} /> : null}
            </div>
            <Control
                id={fieldId}
                name={name}
                value={form.data[name]}
                placeholder={placeholder}
                autoComplete={name === "password" ? "current-password" : "off"}
                required={
                    name === "name" ||
                    name === "source_name_confirmation" ||
                    name === "password"
                }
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
            <InputError id={`${fieldId}-error`} message={error} />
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
    const formatId = useId();
    const shareId = useId();
    const isLocal = form.data.provider === "local";
    const shouldConfirm =
        form.data.trust_level !== "untrusted" || form.data.allows_personal_data;

    return (
        <div ref={nameRef} className="grid gap-5">
            <WizardSection title={t("brain.sources.wizard.sections.source")}>
                <ReviewInput
                    form={form}
                    name="name"
                    label={t("brain.sources.colName")}
                />
                <p className="rounded-md border p-3 text-sm wrap-anywhere text-muted-foreground">
                    {isLocal ? form.data.local_path : form.data.remote_url}
                </p>
                {!isLocal ? (
                    <ReviewInput
                        form={form}
                        name="ref"
                        label={t("brain.sources.wizard.branch")}
                        help={{
                            label: t("brain.sources.wizard.fieldHelp.branch"),
                            text: t(
                                "brain.sources.wizard.fieldHelp.branchText",
                            ),
                        }}
                    />
                ) : null}
                <ReviewInput
                    form={form}
                    name="path"
                    label={t("brain.sources.wizard.folder")}
                    placeholder={t("brain.sources.wizard.wholeSource")}
                    help={{
                        label: t("brain.sources.wizard.fieldHelp.folder"),
                        text: t("brain.sources.wizard.folderHint"),
                    }}
                />
                <Field>
                    <div className="flex items-center gap-1">
                        <FieldLabel htmlFor={formatId}>
                            {t("brain.sources.wizard.format")}
                        </FieldLabel>
                        <FieldHelp
                            label={t("brain.sources.wizard.fieldHelp.format")}
                            text={t(
                                "brain.sources.wizard.fieldHelp.formatText",
                            )}
                        />
                    </div>
                    <Select
                        value={form.data.adapter}
                        onValueChange={(value) =>
                            form.setData("adapter", value)
                        }
                    >
                        <SelectTrigger id={formatId}>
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
                    <InputError message={form.errors.adapter} />
                </Field>
            </WizardSection>
            <WizardSection title={t("brain.sources.wizard.sections.access")}>
                {options.canManageTrust ? (
                    <ChoiceCards
                        label={t("brain.sources.trust.title")}
                        choices={TRUST_LEVELS.map((value) => ({
                            value,
                            label: t(`brain.sources.trust.levels.${value}`),
                            description: t(
                                `brain.sources.trust.meanings.${value}`,
                            ),
                        }))}
                        value={form.data.trust_level}
                        onChange={(choice) =>
                            form.setData("trust_level", choice as Trust)
                        }
                        help={{
                            label: t("brain.sources.wizard.fieldHelp.trust"),
                            text: t("brain.sources.wizard.fieldHelp.trustText"),
                        }}
                    />
                ) : (
                    <div>
                        <p className="text-sm font-medium">
                            {t("brain.sources.trust.title")}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {t("brain.sources.wizard.trustDefault")}
                        </p>
                    </div>
                )}
                {options.canManageTrust &&
                declaredTrust &&
                declaredTrust !== "authoritative" ? (
                    <p className="text-sm text-muted-foreground">
                        {t("brain.sources.wizard.trustCeiling", {
                            level: t(
                                `brain.sources.trust.levels.${declaredTrust}`,
                            ),
                        })}
                    </p>
                ) : null}
                {options.canManagePersonalData ? (
                    <ChoiceCards
                        label={t("brain.sources.wizard.personalData")}
                        choices={["skip", "include"].map((value) => ({
                            value,
                            label: t(
                                `brain.sources.wizard.personalDataChoices.${value}.title`,
                            ),
                            description: t(
                                `brain.sources.wizard.personalDataChoices.${value}.description`,
                            ),
                        }))}
                        value={
                            form.data.allows_personal_data ? "include" : "skip"
                        }
                        onChange={(choice) =>
                            form.setData(
                                "allows_personal_data",
                                choice === "include",
                            )
                        }
                        help={{
                            label: t(
                                "brain.sources.wizard.fieldHelp.personalData",
                            ),
                            text: t(
                                "brain.sources.wizard.fieldHelp.personalDataText",
                            ),
                        }}
                    />
                ) : (
                    <div>
                        <p className="text-sm font-medium">
                            {t("brain.sources.wizard.personalData")}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                "brain.sources.wizard.personalDataChoices.skip.title",
                            )}
                        </p>
                    </div>
                )}
            </WizardSection>
            <Collapsible>
                <CollapsibleTrigger asChild>
                    <Button
                        className="group w-full justify-between"
                        type="button"
                        variant="outline"
                    >
                        {t("brain.sources.wizard.advanced")}
                        <ChevronDown
                            aria-hidden="true"
                            className="size-4 transition-transform group-data-[state=open]:rotate-180"
                        />
                    </Button>
                </CollapsibleTrigger>
                {/* TODO: Replace with dedicated app-ui Collapsible with chevron (Team Leader item 180) */}
                <CollapsibleContent className="grid gap-4 pt-4">
                    <WizardSection
                        title={t("brain.sources.wizard.sections.whoCanRead")}
                    >
                        <ChoiceCards
                            label={t("brain.sources.wizard.visibility")}
                            choices={VISIBILITIES.map((value) => ({
                                value,
                                label: t(
                                    `brain.sources.wizard.visibilities.${value}`,
                                ),
                            }))}
                            value={form.data.default_visibility}
                            onChange={(choice) =>
                                form.setData("default_visibility", choice)
                            }
                            help={{
                                label: t(
                                    "brain.sources.wizard.fieldHelp.visibility",
                                ),
                                text: t(
                                    "brain.sources.wizard.fieldHelp.visibilityText",
                                ),
                            }}
                        />
                        <Field orientation="horizontal">
                            <Checkbox
                                id={shareId}
                                checked={form.data.is_shared}
                                onCheckedChange={(checked) =>
                                    form.setData("is_shared", checked === true)
                                }
                            />
                            <FieldLabel htmlFor={shareId}>
                                {t("brain.sources.wizard.shared")}
                            </FieldLabel>
                        </Field>
                    </WizardSection>
                    <WizardSection
                        title={t("brain.sources.wizard.sections.sync")}
                    >
                        <ChoiceCards
                            label={t("brain.sources.wizard.syncTitle")}
                            choices={SYNC_INTERVALS.map((value) => ({
                                value,
                                label: t(
                                    `brain.sources.wizard.syncIntervals.${value}`,
                                ),
                            }))}
                            value={form.data.sync_interval_minutes}
                            onChange={(choice) =>
                                form.setData("sync_interval_minutes", choice)
                            }
                            help={{
                                label: t("brain.sources.wizard.fieldHelp.sync"),
                                text: t(
                                    "brain.sources.wizard.fieldHelp.syncText",
                                ),
                            }}
                        />
                    </WizardSection>
                </CollapsibleContent>
            </Collapsible>
        </div>
    );
}
