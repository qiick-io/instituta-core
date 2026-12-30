import { useTranslation } from 'react-i18next';
import { ProposalSummary } from '@/components/brain/proposal-summary';
import type { ProposalSummaryData } from '@/components/brain/proposal-summary';

/** The computed summary at the top of an open proposal. */
export function ProposalSummarySection({
    summary,
}: {
    summary: ProposalSummaryData;
}) {
    const { t } = useTranslation();

    return (
        <section aria-labelledby="proposal-summary" className="mb-6 space-y-3">
            <h2 id="proposal-summary" className="text-sm font-medium">
                {t('brain.proposals.summary.title')}
            </h2>
            <ProposalSummary summary={summary} />
        </section>
    );
}
