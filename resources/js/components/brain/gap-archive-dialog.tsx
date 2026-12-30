import { router } from '@inertiajs/react';
import { Archive } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { FilterBarBulkAction } from '@/components/admin/filter-bar';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Field, FieldLabel } from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { store as prepareDecisions } from '@/routes/review/decisions';

const ARCHIVE_REASONS = ['obsolete', 'noise'] as const;

/** Collects one reason for the selected gaps before opening the shared confirmation page. */
export function useGapArchive(gapIds: string[]) {
    const { t } = useTranslation();
    const reasonId = useId();
    const trigger = useRef<HTMLElement | null>(null);
    const [isOpen, setIsOpen] = useState(false);
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [reason, setReason] = useState('');
    const changeOpen = (open: boolean): void => {
        if (!isSubmitting) {
            setIsOpen(open);
            setReason('');
        }
    };
    const prepare = (): void =>
        router.post(
            prepareDecisions.url(),
            { decision: 'archive', gap_ids: gapIds, reason },
            {
                preserveScroll: true,
                preserveState: 'errors',
                onStart: () => setIsSubmitting(true),
                onFinish: () => {
                    setIsSubmitting(false);
                    setIsOpen(false);
                },
            },
        );

    const action: FilterBarBulkAction = {
        id: 'archive-gaps',
        label: t('review.decisions.decision.archive'),
        icon: Archive,
        isDestructive: true,
        onSelect: () => {
            if (document.activeElement instanceof HTMLElement) {
                trigger.current = document.activeElement;
            }
            changeOpen(true);
        },
    };

    const dialog = (
        <Dialog open={isOpen} onOpenChange={changeOpen}>
            <DialogContent
                onCloseAutoFocus={(event) => {
                    event.preventDefault();
                    trigger.current?.focus();
                }}
            >
                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (reason && gapIds.length && !isSubmitting) {
                            prepare();
                        }
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>
                            {t('review.bulk.archiveGapsTitle')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('review.bulk.archiveGapsDescription')}
                        </DialogDescription>
                    </DialogHeader>
                    <Field>
                        <FieldLabel htmlFor={reasonId}>
                            {t('review.bulk.archiveReason')}
                        </FieldLabel>
                        <Select
                            value={reason}
                            onValueChange={setReason}
                            disabled={isSubmitting}
                        >
                            <SelectTrigger id={reasonId} aria-required="true">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {ARCHIVE_REASONS.map((value) => (
                                    <SelectItem key={value} value={value}>
                                        {t(
                                            `review.decisions.gapReason.${value}`,
                                        )}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </Field>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={isSubmitting}
                            onClick={() => changeOpen(false)}
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button
                            type="submit"
                            disabled={!reason || !gapIds.length || isSubmitting}
                        >
                            {t('common.continue')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );

    return { action, dialog };
}
