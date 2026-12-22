import { Form, Link } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { show } from '@/routes/review/proposals';
import { update } from '@/routes/review/proposals/lesson';

export type LessonReview = {
    activity_type: string;
    outcome_kind: 'mistake' | 'success';
    situation: string;
    what_happened: string;
    takeaway: string;
    scope: { product_id: string };
    expires_at: string;
    evidence: { title: string; href: string }[] | null;
    review_hash?: string;
};

export type LessonGroup = {
    signal: string | null;
    occurrence_count: number;
    similar: (Omit<LessonReview, 'evidence' | 'review_hash'> & {
        proposal_id: string;
    })[];
};

/** The stored lesson text, always quoted. */
function LessonFields({
    lesson,
}: {
    lesson: Omit<LessonReview, 'evidence' | 'review_hash'>;
}) {
    const { t } = useTranslation();

    return (
        <dl className="space-y-3 text-sm">
            <div>
                <dt>{t('brain.proposals.lesson.activity')}</dt>
                <dd>
                    {t(
                        `brain.proposals.lesson.activities.${lesson.activity_type}`,
                    )}
                </dd>
            </div>
            <div>
                <dt>{t('brain.proposals.lesson.outcome')}</dt>
                <dd>
                    {t(
                        `brain.proposals.lesson.outcomes.${lesson.outcome_kind}`,
                    )}
                </dd>
            </div>
            <div>
                <dt>{t('brain.proposals.lesson.product')}</dt>
                <dd>{lesson.scope.product_id}</dd>
            </div>
            <div>
                <dt>{t('brain.proposals.lesson.expiry')}</dt>
                <dd>
                    <time dateTime={lesson.expires_at}>
                        {lesson.expires_at}
                    </time>
                </dd>
            </div>
            <div>
                <dt>{t('brain.proposals.lesson.situation')}</dt>
                <dd>
                    <blockquote className="border-s-2 ps-3 wrap-anywhere whitespace-pre-wrap">
                        {lesson.situation}
                    </blockquote>
                </dd>
            </div>
            <div>
                <dt>{t('brain.proposals.lesson.whatHappened')}</dt>
                <dd>
                    <blockquote className="border-s-2 ps-3 wrap-anywhere whitespace-pre-wrap">
                        {lesson.what_happened}
                    </blockquote>
                </dd>
            </div>
            <div>
                <dt>{t('brain.proposals.lesson.recall')}</dt>
                <dd>
                    <blockquote className="border-s-2 ps-3 wrap-anywhere whitespace-pre-wrap">
                        {lesson.takeaway}
                    </blockquote>
                </dd>
            </div>
        </dl>
    );
}

/** Similar drafts to read side by side. Each one is opened and decided on its own page. */
function SimilarLessons({ similar }: { similar: LessonGroup['similar'] }) {
    const { t } = useTranslation();

    return (
        <div className="space-y-3 pt-4">
            <h3 className="text-sm font-medium">
                {t('brain.proposals.lesson.similarTitle', {
                    count: similar.length,
                })}
            </h3>
            <p className="text-xs text-muted-foreground">
                {t('brain.proposals.lesson.similarHint')}
            </p>
            <ul className="space-y-3">
                {similar.map((draft) => (
                    <li
                        key={draft.proposal_id}
                        className="space-y-3 rounded-xl border border-sidebar-border/70 p-3 dark:border-sidebar-border"
                    >
                        <LessonFields lesson={draft} />
                        <Button asChild variant="outline" size="sm">
                            <Link
                                href={show(draft.proposal_id)}
                                aria-label={t(
                                    'brain.proposals.lesson.openSimilarLabel',
                                    { takeaway: draft.takeaway },
                                )}
                            >
                                {t('brain.proposals.lesson.openSimilar')}
                            </Link>
                        </Button>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** Where the draft came from, and the drafts to review in the same session. */
function LessonGroupView({ group }: { group: LessonGroup }) {
    const { t } = useTranslation();

    return (
        <div className="space-y-2 pt-4">
            {group.signal ? (
                <p className="text-sm">
                    {t('brain.proposals.lesson.draftedFrom', {
                        signal: t(
                            `brain.proposals.lesson.signals.${group.signal}`,
                        ),
                    })}
                </p>
            ) : null}
            {group.occurrence_count > 0 ? (
                <p className="text-xs text-muted-foreground">
                    {t('brain.proposals.lesson.occurrences', {
                        count: group.occurrence_count,
                    })}
                </p>
            ) : null}
            {group.similar.length > 0 ? (
                <SimilarLessons similar={group.similar} />
            ) : null}
        </div>
    );
}

export function LessonCheckChoice({
    value,
    onChange,
}: {
    value: boolean | null;
    onChange: (value: boolean | null) => void;
}) {
    const { t } = useTranslation();

    return (
        <Field>
            <FieldLabel htmlFor="lesson_check">
                {t('brain.proposals.lesson.removesCheck')}
            </FieldLabel>
            <Select
                value={value === null ? '' : String(value)}
                onValueChange={(selected) => onChange(selected === 'true')}
            >
                <SelectTrigger id="lesson_check">
                    <SelectValue
                        placeholder={t('brain.proposals.lesson.chooseCheck')}
                    />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value="false">
                        {t('brain.proposals.lesson.keepsChecks')}
                    </SelectItem>
                    <SelectItem value="true">
                        {t('brain.proposals.lesson.removesChecks')}
                    </SelectItem>
                </SelectContent>
            </Select>
        </Field>
    );
}

/** Shows the exact lesson fields as evidence for human review. */
function LessonReviewView({ lesson }: { lesson: LessonReview }) {
    const { t } = useTranslation();

    return (
        <section
            className="space-y-2"
            aria-label={t('brain.proposals.lesson.review')}
        >
            <h2 className="text-sm font-medium">
                {t('brain.proposals.lesson.review')}
            </h2>
            <p className="text-xs text-muted-foreground">
                {t('brain.proposals.lesson.evidence')}
            </p>
            <p className="text-xs text-muted-foreground">
                {t('brain.proposals.lesson.processHint')}
            </p>
            <LessonFields lesson={lesson} />
            {lesson.evidence ? (
                <div className="space-y-1 text-sm">
                    <p className="font-medium">
                        {t('brain.proposals.lesson.taskRecords')}
                    </p>
                    <ul className="space-y-1">
                        {lesson.evidence.map((record) => (
                            <li key={record.href}>
                                <a
                                    className="underline underline-offset-4"
                                    href={record.href}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    {record.title}
                                </a>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}
        </section>
    );
}

export type LessonRecallStatus =
    | 'available'
    | 'disabled'
    | 'expired'
    | 'legacy'
    | 'suspended'
    | 'needs_review'
    | 'evidence_unavailable';

function LessonRecallControls({
    proposalId,
    recallStatus,
    isSuspended,
    reviewHash,
}: {
    proposalId: string;
    recallStatus: LessonRecallStatus;
    isSuspended: boolean;
    reviewHash?: string;
}) {
    const { t } = useTranslation();
    const [isRemovingCheck, setIsRemovingCheck] = useState<boolean | null>(
        null,
    );
    const [reason, setReason] = useState('');
    const messages: Record<LessonRecallStatus, string> = {
        available: t('brain.proposals.lesson.recallAvailable'),
        disabled: t('brain.proposals.lesson.recallDisabled'),
        expired: t('brain.proposals.lesson.recallExpired'),
        legacy: t('brain.proposals.lesson.recallLegacy'),
        suspended: t('brain.proposals.lesson.recallSuspended'),
        needs_review: t('brain.proposals.lesson.recallNeedsReview'),
        evidence_unavailable: t(
            'brain.proposals.lesson.recallEvidenceUnavailable',
        ),
    };

    return (
        <div className="mt-4 space-y-3">
            <p className="text-sm text-muted-foreground" role="status">
                {messages[recallStatus]}
            </p>
            {!isSuspended || reviewHash ? (
                <Form
                    action={update(proposalId)}
                    transform={() => ({
                        is_suspended: !isSuspended,
                        lesson_review_hash: isSuspended
                            ? reviewHash
                            : undefined,
                        is_lesson_removing_check: isSuspended
                            ? isRemovingCheck
                            : undefined,
                        note: isSuspended && reason.trim() ? reason : undefined,
                    })}
                >
                    {({ processing, errors }) => (
                        <>
                            {isSuspended ? (
                                <div className="mb-3 max-w-md space-y-3">
                                    <LessonCheckChoice
                                        value={isRemovingCheck}
                                        onChange={setIsRemovingCheck}
                                    />
                                    {isRemovingCheck ? (
                                        <Field>
                                            <FieldLabel htmlFor="lesson_resume_reason">
                                                {t(
                                                    'brain.proposals.lesson.reviewReason',
                                                )}
                                            </FieldLabel>
                                            <Textarea
                                                id="lesson_resume_reason"
                                                value={reason}
                                                onChange={(event) =>
                                                    setReason(
                                                        event.target.value,
                                                    )
                                                }
                                                maxLength={2000}
                                            />
                                        </Field>
                                    ) : null}
                                </div>
                            ) : null}
                            <Button
                                type="submit"
                                variant="outline"
                                disabled={
                                    processing ||
                                    (isSuspended &&
                                        (isRemovingCheck === null ||
                                            (isRemovingCheck &&
                                                !reason.trim())))
                                }
                            >
                                {isSuspended
                                    ? t('brain.proposals.lesson.resumeRecall')
                                    : t('brain.proposals.lesson.suspendRecall')}
                            </Button>
                            <FieldError
                                errors={
                                    errors.lesson_review_hash
                                        ? [
                                              {
                                                  message:
                                                      errors.lesson_review_hash,
                                              },
                                          ]
                                        : []
                                }
                            />
                        </>
                    )}
                </Form>
            ) : null}
        </div>
    );
}

export function LessonReviewPanel({
    proposalId,
    lesson,
    isHidden,
    isEvidenceUnavailable,
    recallStatus,
    isSuspended,
    group,
}: {
    proposalId: string;
    lesson: LessonReview | null;
    isHidden: boolean;
    isEvidenceUnavailable: boolean;
    recallStatus: LessonRecallStatus | null;
    isSuspended: boolean;
    group: LessonGroup | null;
}) {
    const { t } = useTranslation();

    return (
        <div className="mt-6 space-y-3">
            {isHidden ? (
                <p className="text-sm text-muted-foreground">
                    {t('brain.proposals.lesson.hidden')}
                </p>
            ) : null}
            {isEvidenceUnavailable &&
            recallStatus !== 'legacy' &&
            recallStatus !== 'evidence_unavailable' ? (
                <p className="text-sm text-muted-foreground" role="status">
                    {t('brain.proposals.lesson.taskRecordsUnavailable')}
                </p>
            ) : null}
            {lesson ? <LessonReviewView lesson={lesson} /> : null}
            {recallStatus ? (
                <LessonRecallControls
                    proposalId={proposalId}
                    recallStatus={recallStatus}
                    isSuspended={isSuspended}
                    reviewHash={lesson?.review_hash}
                />
            ) : null}
            {group ? <LessonGroupView group={group} /> : null}
        </div>
    );
}
