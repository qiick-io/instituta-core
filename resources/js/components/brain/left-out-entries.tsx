import { Link, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { formatDateTime } from '@/lib/format';
import { index as gaps } from '@/routes/review/gaps';
import { show } from '@/routes/review/proposals';

export type LeftOutEntry = {
    id: string;
    /** Null for a lesson whose text is hidden and for an entry this person can no longer see. */
    title: string | null;
    /** Only for lessons. */
    product_name: string | null;
    created_at: string | null;
    is_visible: boolean;
    is_gap?: true;
    reason: string;
};

/** Names each selected entry that is not in the list, says why, and links to where it can be decided. */
export function LeftOutEntries({
    entries,
    hasList,
}: {
    entries: LeftOutEntry[];
    hasList: boolean;
}) {
    const { t } = useTranslation();
    const { auth } = usePage().props;

    if (entries.length === 0) {
        return null;
    }

    const nameOf = ({ title, product_name, created_at }: LeftOutEntry) =>
        title ??
        (product_name === null
            ? t('review.leftOut.unknown')
            : t('review.leftOut.lesson', {
                  product: product_name,
                  date:
                      created_at === null
                          ? ''
                          : formatDateTime(
                                created_at,
                                undefined,
                                undefined,
                                auth.user?.timezone,
                            ),
              }));

    return (
        <Alert variant="warning">
            <AlertTitle className="line-clamp-none">
                {t(
                    hasList
                        ? 'review.leftOut.title'
                        : 'review.leftOut.noListTitle',
                    {
                        count: entries.length,
                    },
                )}
            </AlertTitle>
            <AlertDescription>
                <ul className="list-disc space-y-2 ps-5">
                    {entries.map((entry) => (
                        <li key={entry.id}>
                            <span className="font-medium">{nameOf(entry)}</span>
                            <br />
                            {t(`review.decisions.reason.${entry.reason}`)}{' '}
                            {entry.is_visible ? (
                                <Link
                                    href={
                                        entry.is_gap
                                            ? gaps.url()
                                            : show.url(entry.id)
                                    }
                                    className="font-medium underline underline-offset-4"
                                    aria-label={t(
                                        entry.is_gap
                                            ? 'review.leftOut.openGaps'
                                            : 'review.leftOut.openLabel',
                                        {
                                            name: nameOf(entry),
                                        },
                                    )}
                                >
                                    {t(
                                        entry.is_gap
                                            ? 'review.leftOut.openGaps'
                                            : 'review.leftOut.open',
                                    )}
                                </Link>
                            ) : null}
                        </li>
                    ))}
                </ul>
            </AlertDescription>
        </Alert>
    );
}
