import { usePage } from '@inertiajs/react';
import { CircleHelp, FilePenLine } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { index as gapsIndex } from '@/routes/review/gaps';
import { index as proposalsIndex } from '@/routes/review/proposals';

/**
 * The views of Review (#255): proposed changes and reported gaps, each with its own URL and
 * its open count. The Review tabs render them and the command palette lists them as pages
 * under Review (app-ui optional pattern `command-palette`), so a new view appears in both.
 */
export function useReviewViews() {
    const { t } = useTranslation();
    const { review } = usePage().props;

    return [
        {
            value: 'proposals',
            href: proposalsIndex.url(),
            icon: FilePenLine,
            label: t('review.tabs.proposals'),
            count: review?.open_proposals ?? 0,
        },
        {
            value: 'gaps',
            href: gapsIndex.url(),
            icon: CircleHelp,
            label: t('review.tabs.gaps'),
            count: review?.open_gaps ?? 0,
        },
    ] as const;
}
