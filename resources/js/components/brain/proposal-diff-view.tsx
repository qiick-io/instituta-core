import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/utils';

export type DiffLine = {
    type: 'same' | 'added' | 'removed';
    text: string;
};

const DIFF_LINE_PREFIX: Record<DiffLine['type'], string> = {
    same: ' ',
    added: '+',
    removed: '-',
};

/**
 * Current (indexed) content against the proposed one. Every changed line carries a + / -
 * sign, so colour never carries the change alone. The text is shown as written: links,
 * images and HTML in it do nothing.
 */
export function ProposalDiffView({
    lines,
    isTooLarge,
    label,
}: {
    lines: DiffLine[];
    isTooLarge: boolean;
    label?: string;
}) {
    const { t } = useTranslation();

    if (isTooLarge) {
        return (
            <p className="text-sm text-muted-foreground">
                {t('brain.proposals.diffTooLarge')}
            </p>
        );
    }

    if (lines.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                {t('brain.proposals.bodyEmpty')}
            </p>
        );
    }

    return (
        <div
            role="region"
            aria-label={label ?? t('brain.proposals.diffHeading')}
            tabIndex={0}
            className="max-h-[32rem] overflow-auto rounded-xl border border-sidebar-border/70 font-mono text-xs dark:border-sidebar-border"
        >
            {lines.map((line, index) => (
                <div
                    key={index}
                    className={cn(
                        'flex gap-3 px-3 py-0.5 whitespace-pre-wrap',
                        line.type === 'added' && 'bg-success/10',
                        line.type === 'removed' && 'bg-destructive/10',
                    )}
                >
                    <span
                        aria-hidden="true"
                        className="w-3 shrink-0 text-muted-foreground select-none"
                    >
                        {DIFF_LINE_PREFIX[line.type]}
                    </span>
                    <span className="sr-only">
                        {line.type === 'same'
                            ? ''
                            : t(`brain.proposals.diffLine.${line.type}`)}
                    </span>
                    <span className="min-w-0 break-words">
                        {line.text === '' ? '\u00a0' : line.text}
                    </span>
                </div>
            ))}
        </div>
    );
}
