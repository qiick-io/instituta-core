import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';

export type ProposalRisk = 'high' | 'medium' | 'low';

type ChangedField = { field: string; value: string | null };

type ListedText = { total: number; items: string[] };

export type ProposalSummaryData = {
    sentence: string;
    what_changes: { fields: ChangedField[] };
    from_sources: { title: string; path: string; has_changed: boolean }[];
    effect: 'publishes_in_instituta' | 'opens_repository_change';
    audience: { before: string | null; after: string | null };
    authority: {
        before: { trust: string; governing: boolean } | null;
        after: { trust: string; governing: boolean } | null;
    };
    added_links: ListedText;
    added_commands: ListedText;
    risk: ProposalRisk;
    risk_reasons: string[];
    documents: { proposal_id: string; path: string; fields: ChangedField[] }[];
};

const RISK_VARIANT = {
    high: 'destructive',
    medium: 'secondary',
    low: 'outline',
} as const;

export function ProposalRiskBadge({ risk }: { risk: ProposalRisk }) {
    const { t } = useTranslation();

    return (
        <Badge variant={RISK_VARIANT[risk]}>
            {t(`brain.proposals.risk.${risk}`)}
        </Badge>
    );
}

/** Links and commands are listed as text: a reviewer reads them, nothing opens them. */
function AddedText({ label, texts }: { label: string; texts: ListedText }) {
    const { t } = useTranslation();

    if (texts.total === 0) {
        return null;
    }

    return (
        <div className="sm:col-span-2">
            <dt className="text-muted-foreground">{label}</dt>
            <dd>
                <ul className="font-mono text-xs break-all">
                    {texts.items.map((text, index) => (
                        <li key={index}>{text}</li>
                    ))}
                </ul>
                {texts.total > texts.items.length ? (
                    <span className="text-xs text-muted-foreground">
                        {t('brain.proposals.summary.more', {
                            count: texts.total - texts.items.length,
                        })}
                    </span>
                ) : null}
            </dd>
        </div>
    );
}

/** Metadata the proposal sets, including its proposed title, as changed text. */
function ChangedFields({
    label,
    fields,
}: {
    label: string;
    fields: ChangedField[];
}) {
    const { t } = useTranslation();
    const statements = fields.filter(({ field }) =>
        ['summary', 'summary_kept', 'summary_restored'].includes(field),
    );
    const metadata = fields.filter((field) => !statements.includes(field));

    if (fields.length === 0) {
        return null;
    }

    return (
        <>
            {statements.map((statement) => (
                <div
                    key={statement.field}
                    className="rounded-md border p-3 sm:col-span-2"
                >
                    <dt className="font-medium">
                        {t('brain.proposals.statementForAgents')}
                    </dt>
                    <dd className="mt-1 break-words whitespace-pre-wrap">
                        {statement.value ??
                            t('brain.proposals.frontmatterRemoved')}
                    </dd>
                </div>
            ))}
            {metadata.length > 0 ? (
                <div className="sm:col-span-2">
                    <dt className="text-muted-foreground">{label}</dt>
                    <dd className="font-mono text-xs break-all">
                        <ul>
                            {metadata.map((field) => (
                                <li key={field.field}>
                                    {field.field}:{' '}
                                    {field.value ??
                                        t('brain.proposals.frontmatterRemoved')}
                                </li>
                            ))}
                        </ul>
                    </dd>
                </div>
            ) : null}
        </>
    );
}

/**
 * What the server computed from the change itself. The proposer's words are never the description.
 * The sentence is left out where the page already uses it as the title.
 */
export function ProposalSummary({
    summary,
    hasSentence = true,
}: {
    summary: ProposalSummaryData;
    hasSentence?: boolean;
}) {
    const { t } = useTranslation();
    const visibility = (value: string | null) =>
        value === null
            ? '—'
            : t(`brain.proposals.summary.visibilityLevel.${value}`, value);
    const authority = (
        value: { trust: string; governing: boolean } | null,
    ): string =>
        value === null
            ? '—'
            : t(
                  value.governing
                      ? 'brain.proposals.summary.governing'
                      : `brain.proposals.summary.trust.${value.trust}`,
                  value.trust,
              );
    const change = (before: string, after: string) =>
        before === after || before === '—'
            ? after
            : t('brain.proposals.summary.fromTo', { before, after });

    return (
        <div className="space-y-3">
            {hasSentence ? <p className="text-sm">{summary.sentence}</p> : null}
            <dl className="grid gap-3 text-sm sm:grid-cols-2">
                <div>
                    <dt className="text-muted-foreground">
                        {t('brain.proposals.summary.effect')}
                    </dt>
                    <dd>{t(`brain.proposals.effect.${summary.effect}`)}</dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">
                        {t('brain.proposals.summary.visibility')}
                    </dt>
                    <dd>
                        {change(
                            visibility(summary.audience.before),
                            visibility(summary.audience.after),
                        )}
                    </dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">
                        {t('brain.proposals.summary.authority')}
                    </dt>
                    <dd>
                        {change(
                            authority(summary.authority.before),
                            authority(summary.authority.after),
                        )}
                    </dd>
                </div>
                {summary.risk_reasons.length > 0 ? (
                    <div>
                        <dt className="text-muted-foreground">
                            {t('brain.proposals.summary.reasons')}
                        </dt>
                        <dd>
                            <ul>
                                {summary.risk_reasons.map((reason) => (
                                    <li key={reason}>
                                        {t(
                                            `brain.proposals.riskReason.${reason}`,
                                            reason,
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </dd>
                    </div>
                ) : null}
                <ChangedFields
                    label={t('brain.proposals.frontmatterHeading')}
                    fields={summary.what_changes.fields}
                />
                {summary.documents.map((document) => (
                    <ChangedFields
                        key={document.proposal_id}
                        label={document.path}
                        fields={document.fields}
                    />
                ))}
                <AddedText
                    label={t('brain.proposals.summary.links')}
                    texts={summary.added_links}
                />
                <AddedText
                    label={t('brain.proposals.summary.commands')}
                    texts={summary.added_commands}
                />
            </dl>
        </div>
    );
}
