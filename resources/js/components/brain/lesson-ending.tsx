import { Form, useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
    FieldLegend,
    FieldSet,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { store } from '@/routes/review/proposals';
import { end } from '@/routes/review/proposals/lesson';

export type LessonEnding = {
    ending: 'promoted_to_rule' | 'fixed_at_source';
    ended_at: string;
    note: string | null;
    is_sole_reviewer: boolean;
    reference: { title: string; href: string } | null;
};

export type LessonEndingOptions = {
    cases: { id: string; title: string; href: string }[];
    min_cases: number;
    needs_two_operators: boolean;
};

type Decision = LessonEnding['ending'] | 'contradicts_rule';

type EndingForm = {
    decision: Decision | '';
    reference: string;
    case_ids: string[];
    improvement_ref: string;
    is_verified: boolean;
    note: string;
};

const DECISIONS: Decision[] = [
    'promoted_to_rule',
    'fixed_at_source',
    'contradicts_rule',
];

/** How a closed lesson ended, with a link to what replaced it. */
export function LessonEndingView({ ending }: { ending: LessonEnding }) {
    const { t } = useTranslation();

    return (
        <section
            className="space-y-2 text-sm"
            aria-label={t('brain.proposals.lesson.ending.title')}
        >
            <p role="status">
                {t(`brain.proposals.lesson.ending.ended.${ending.ending}`)}{' '}
                <time dateTime={ending.ended_at}>{ending.ended_at}</time>
            </p>
            {ending.reference ? (
                <p>
                    <a
                        className="underline underline-offset-4"
                        href={ending.reference.href}
                        target="_blank"
                        rel="noreferrer"
                    >
                        {ending.reference.title}
                    </a>
                </p>
            ) : null}
            {ending.note ? (
                <p className="wrap-anywhere whitespace-pre-wrap">
                    {ending.note}
                </p>
            ) : null}
            {ending.is_sole_reviewer ? (
                <p className="text-xs text-muted-foreground">
                    {t('brain.proposals.lesson.ending.soleReviewer')}
                </p>
            ) : null}
        </section>
    );
}

/** The cases a reviewer checked and the one better result that together justify a rule. */
function PromotionFields({
    form,
    options,
}: {
    form: ReturnType<typeof useForm<EndingForm>>;
    options: LessonEndingOptions;
}) {
    const { t } = useTranslation();
    const { data, setData, errors } = form;

    return (
        <>
            <FieldSet>
                <FieldLegend variant="label">
                    {t('brain.proposals.lesson.ending.cases', {
                        count: options.min_cases,
                    })}
                </FieldLegend>
                <FieldDescription>
                    {options.cases.length < options.min_cases
                        ? t('brain.proposals.lesson.ending.tooFewCases', {
                              count: options.cases.length,
                              needed: options.min_cases,
                          })
                        : t(
                              options.needs_two_operators
                                  ? 'brain.proposals.lesson.ending.twoOperators'
                                  : 'brain.proposals.lesson.ending.soleOwner',
                          )}
                </FieldDescription>
                {options.cases.map((record) => (
                    <div key={record.id} className="flex items-center gap-2">
                        <Checkbox
                            id={`lesson_case_${record.id}`}
                            checked={data.case_ids.includes(record.id)}
                            onCheckedChange={(checked) =>
                                setData(
                                    'case_ids',
                                    checked === true
                                        ? [...data.case_ids, record.id]
                                        : data.case_ids.filter(
                                              (id) => id !== record.id,
                                          ),
                                )
                            }
                        />
                        <FieldLabel
                            htmlFor={`lesson_case_${record.id}`}
                            className="font-normal"
                        >
                            {record.title}
                        </FieldLabel>
                        <a
                            className="text-sm underline underline-offset-4"
                            href={record.href}
                            target="_blank"
                            rel="noreferrer"
                            aria-label={t(
                                'brain.proposals.lesson.ending.openCaseLabel',
                                { title: record.title },
                            )}
                        >
                            {t('brain.proposals.lesson.ending.openCase')}
                        </a>
                    </div>
                ))}
            </FieldSet>
            <Field>
                <FieldLabel htmlFor="lesson_improvement">
                    {t('brain.proposals.lesson.ending.improvement')}
                </FieldLabel>
                <Input
                    id="lesson_improvement"
                    value={data.improvement_ref}
                    maxLength={1000}
                    onChange={(event) =>
                        setData('improvement_ref', event.target.value)
                    }
                />
                <FieldDescription>
                    {t('brain.proposals.lesson.ending.improvementHelp')}
                </FieldDescription>
                <FieldError>{errors.improvement_ref}</FieldError>
            </Field>
            <Field orientation="horizontal">
                <Checkbox
                    id="lesson_verified"
                    checked={data.is_verified}
                    onCheckedChange={(checked) =>
                        setData('is_verified', checked === true)
                    }
                />
                <FieldLabel htmlFor="lesson_verified" className="font-normal">
                    {t('brain.proposals.lesson.ending.verified')}
                </FieldLabel>
            </Field>
        </>
    );
}

/** Lets a reviewer close the lesson or report that it contradicts a rule. */
export function LessonEndingForm({
    proposalId,
    options,
}: {
    proposalId: string;
    options: LessonEndingOptions;
}) {
    const { t } = useTranslation();
    const form = useForm<EndingForm>({
        decision: '',
        reference: '',
        case_ids: [],
        improvement_ref: '',
        is_verified: false,
        note: '',
    });
    const { data, setData, errors, processing } = form;
    const isPromotion = data.decision === 'promoted_to_rule';
    const isFix = data.decision === 'fixed_at_source';
    const isIncomplete =
        data.decision === '' ||
        (isFix ? !data.note.trim() : !data.reference.trim()) ||
        (isPromotion &&
            (data.case_ids.length < options.min_cases ||
                !data.improvement_ref.trim() ||
                !data.is_verified));

    return (
        <form
            className="max-w-md space-y-4 pt-4"
            aria-label={t('brain.proposals.lesson.ending.title')}
            onSubmit={(event) => {
                event.preventDefault();
                form.transform((fields) => ({
                    decision: fields.decision,
                    reference: fields.reference.trim() || null,
                    note: fields.note.trim() || null,
                    ...(isPromotion
                        ? {
                              case_ids: fields.case_ids,
                              improvement_ref: fields.improvement_ref.trim(),
                              is_verified: fields.is_verified,
                          }
                        : {}),
                }));
                form.submit(end(proposalId), {
                    preserveScroll: true,
                    onSuccess: () => form.reset(),
                });
            }}
        >
            <Field>
                <FieldLabel htmlFor="lesson_ending">
                    {t('brain.proposals.lesson.ending.title')}
                </FieldLabel>
                <Select
                    value={data.decision}
                    onValueChange={(value) =>
                        setData('decision', value as Decision)
                    }
                >
                    <SelectTrigger id="lesson_ending">
                        <SelectValue
                            placeholder={t(
                                'brain.proposals.lesson.ending.choose',
                            )}
                        />
                    </SelectTrigger>
                    <SelectContent>
                        {DECISIONS.map((decision) => (
                            <SelectItem key={decision} value={decision}>
                                {t(
                                    `brain.proposals.lesson.ending.decisions.${decision}`,
                                )}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                {data.decision ? (
                    <FieldDescription>
                        {t(
                            `brain.proposals.lesson.ending.help.${data.decision}`,
                        )}
                    </FieldDescription>
                ) : null}
            </Field>
            {data.decision ? (
                <Field>
                    <FieldLabel htmlFor="lesson_reference">
                        {t(
                            isFix
                                ? 'brain.proposals.lesson.ending.correctedEntry'
                                : 'brain.proposals.lesson.ending.rule',
                        )}
                    </FieldLabel>
                    <Input
                        id="lesson_reference"
                        value={data.reference}
                        maxLength={1000}
                        onChange={(event) =>
                            setData('reference', event.target.value)
                        }
                    />
                    <FieldError>{errors.reference}</FieldError>
                </Field>
            ) : null}
            {isPromotion ? (
                <PromotionFields form={form} options={options} />
            ) : null}
            {isPromotion || isFix ? (
                <Field>
                    <FieldLabel htmlFor="lesson_ending_note">
                        {t(
                            isFix
                                ? 'brain.proposals.lesson.ending.fixNote'
                                : 'brain.proposals.lesson.ending.note',
                        )}
                    </FieldLabel>
                    <Textarea
                        id="lesson_ending_note"
                        value={data.note}
                        maxLength={2000}
                        onChange={(event) =>
                            setData('note', event.target.value)
                        }
                    />
                    <FieldError>{errors.note}</FieldError>
                </Field>
            ) : null}
            <FieldError>
                {errors.decision ?? errors.case_ids ?? errors.is_verified}
            </FieldError>
            {data.decision ? (
                <Button
                    type="submit"
                    variant="outline"
                    disabled={processing || isIncomplete}
                >
                    {t(
                        data.decision === 'contradicts_rule'
                            ? 'brain.proposals.lesson.ending.report'
                            : 'brain.proposals.lesson.ending.close',
                    )}
                </Button>
            ) : null}
        </form>
    );
}

export type LessonRemoval = {
    source_id: string;
    base_content_hash: string;
    base_revision_id: string;
};

/** Opens a native removal proposal bound to the approved revision. */
export function LessonRemovalForm({
    lessonRemoval,
    proposal,
    onError,
}: {
    lessonRemoval: LessonRemoval;
    proposal: { stable_key: string; path: string; title: string };
    onError: (message: string | undefined) => void;
}) {
    const { t } = useTranslation();

    return (
        <Form
            action={store()}
            transform={() => ({
                ...lessonRemoval,
                action: 'delete',
                stable_key: proposal.stable_key,
                path: proposal.path,
                title: proposal.title,
            })}
            onError={(errors) => onError(Object.values(errors)[0])}
        >
            {({ processing }) => (
                <Button type="submit" variant="outline" disabled={processing}>
                    {t('brain.proposals.lesson.proposeRemoval')}
                </Button>
            )}
        </Form>
    );
}
