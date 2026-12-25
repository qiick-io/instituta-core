import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';

export type ProposalFactsData = {
    stable_key: string;
    path: string;
    section_anchor: string | null;
    area: string | null;
    base_content_hash: string | null;
    base_commit: string | null;
    decision_note: string | null;
    materialisation_status: string | null;
    materialisation_error: string | null;
    remote_branch: string | null;
    remote_pr_url: string | null;
    proposed_by: {
        name: string | null;
        type: string | null;
        key_name: string | null;
    };
};

/** Shows the materialisation outcome alongside the repository details it produced. */
export function ProposalMaterialisationDetails({
    proposal,
}: {
    proposal: ProposalFactsData;
}) {
    const { t } = useTranslation();

    return (
        <>
            {proposal.materialisation_status ? (
                <div>
                    <dt className="text-muted-foreground">
                        {t('brain.proposals.fieldMaterialisation')}
                    </dt>
                    <dd>
                        <span role="status">
                            {t(
                                `brain.proposals.materialisation.${proposal.materialisation_status}`,
                                {
                                    defaultValue:
                                        proposal.materialisation_status,
                                },
                            )}
                        </span>
                    </dd>
                </div>
            ) : null}
            {proposal.remote_branch ? (
                <div>
                    <dt className="text-muted-foreground">
                        {t('brain.proposals.fieldBranch')}
                    </dt>
                    <dd className="font-mono text-xs">
                        {proposal.remote_branch}
                    </dd>
                </div>
            ) : null}
            {proposal.remote_pr_url ? (
                <div className="sm:col-span-2">
                    <dt className="text-muted-foreground">
                        {t('brain.proposals.fieldPullRequest')}
                    </dt>
                    <dd>
                        <a
                            href={proposal.remote_pr_url}
                            className="underline-offset-4 hover:underline"
                            rel="noreferrer"
                            target="_blank"
                        >
                            {proposal.remote_pr_url}
                        </a>
                    </dd>
                </div>
            ) : null}
            {proposal.materialisation_error ? (
                <div className="sm:col-span-2">
                    <dt className="text-muted-foreground">
                        {t('brain.proposals.fieldMaterialisationError')}
                    </dt>
                    <dd className="text-destructive">
                        {proposal.materialisation_error}
                    </dd>
                </div>
            ) : null}
        </>
    );
}

/** Who sent the proposal. An account without a name shows only its type. */
export function ProposedBy({
    proposer,
}: {
    proposer: ProposalFactsData['proposed_by'];
}) {
    const { t } = useTranslation();

    return (
        <>
            {proposer.name || !proposer.type ? (
                <span>{proposer.name ?? '—'}</span>
            ) : null}
            {proposer.type ? (
                <Badge variant="outline" className="not-first:ml-2">
                    {t(`brain.proposals.principalType.${proposer.type}`, {
                        defaultValue: proposer.type,
                    })}
                </Badge>
            ) : null}
            {proposer.key_name ? (
                <span className="ml-2 text-xs text-muted-foreground">
                    {t('brain.proposals.viaKey', {
                        key: proposer.key_name,
                    })}
                </span>
            ) : null}
        </>
    );
}

/** The stable key and the path that identify the entry in the brain. */
export function ProposalIdentity({
    proposal,
}: {
    proposal: ProposalFactsData;
}) {
    const { t } = useTranslation();

    return (
        <>
            <div>
                <dt className="text-muted-foreground">
                    {t('brain.proposals.fieldStableKey')}
                </dt>
                <dd className="font-mono text-xs">{proposal.stable_key}</dd>
            </div>
            <div>
                <dt className="text-muted-foreground">
                    {t('brain.proposals.fieldPath')}
                </dt>
                <dd className="font-mono text-xs">
                    {proposal.path}
                    {proposal.section_anchor
                        ? ` #${proposal.section_anchor}`
                        : ''}
                </dd>
            </div>
        </>
    );
}

/** Where the proposal belongs, who sent it and what became of it. */
export function ProposalFacts({ proposal }: { proposal: ProposalFactsData }) {
    const { t } = useTranslation();

    return (
        <dl className="grid gap-3 text-sm sm:grid-cols-2">
            <ProposalIdentity proposal={proposal} />
            <div>
                <dt className="text-muted-foreground">
                    {t('brain.proposals.fieldProposedBy')}
                </dt>
                <dd>
                    <ProposedBy proposer={proposal.proposed_by} />
                </dd>
            </div>
            {proposal.base_commit || proposal.base_content_hash ? (
                <div>
                    <dt className="text-muted-foreground">
                        {t('brain.proposals.fieldBase')}
                    </dt>
                    <dd className="font-mono text-xs">
                        {(
                            proposal.base_commit ??
                            proposal.base_content_hash ??
                            ''
                        ).slice(0, 12)}
                    </dd>
                </div>
            ) : null}
            {proposal.decision_note ? (
                <div className="sm:col-span-2">
                    <dt className="text-muted-foreground">
                        {t('brain.proposals.fieldDecisionNote')}
                    </dt>
                    <dd className="whitespace-pre-wrap">
                        {proposal.decision_note}
                    </dd>
                </div>
            ) : null}
            {proposal.area ? (
                <div>
                    <dt className="text-muted-foreground">
                        {t('brain.proposals.fieldArea')}
                    </dt>
                    <dd>{proposal.area}</dd>
                </div>
            ) : null}
            <ProposalMaterialisationDetails proposal={proposal} />
        </dl>
    );
}
