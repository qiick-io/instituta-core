import { useTranslation } from 'react-i18next';
import { ProposalExplanation } from '@/components/brain/proposal-explanation';
import { ProposalSummary } from '@/components/brain/proposal-summary';
import type { ProposalSummaryData } from '@/components/brain/proposal-summary';

/** The computed summary at the top of an open proposal, with the optional AI explanation below it. */
export function ProposalSummarySection({
    proposalId,
    summary,
}: {
    proposalId: string;
    summary: ProposalSummaryData;
}) {
    const { t } = useTranslation();

    return (
        <section aria-labelledby="proposal-summary" className="mb-6 space-y-3">
            <h2 id="proposal-summary" className="text-sm font-medium">
                {t('brain.proposals.summary.title')}
            </h2>
            <ProposalSummary summary={summary} />
            <ProposalExplanation key={proposalId} proposalId={proposalId} />
        </section>
    );
}
