import { router } from '@inertiajs/react';
import { FilePenLine, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import {
    ProposeChangeDrawer,
    type ProposeChangeTarget,
} from '@/components/brain/propose-change-drawer';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { Drawer } from '@/components/ui/drawer';
import { destroy as gapsDestroy } from '@/routes/review/gaps';

type RelatedItem = {
    item: string;
    stable_key: string;
    path: string;
    title: string;
    anchor: string | null;
};

export type GapRow = {
    id: string;
    kind: string;
    status: string;
    is_linked: boolean;
    summary: string;
    question: string | null;
    related: RelatedItem[];
    reporter: string | null;
    proposal_id: string | null;
    created_at: string | null;
};

/** Reuses the gap's proposal drawer and dismissal from the review table. */
export function useGapReviewActions() {
    const { t } = useTranslation();
    const [proposeTarget, setProposeTarget] =
        useState<ProposeChangeTarget | null>(null);
    const [pendingDismiss, setPendingDismiss] = useState<GapRow | null>(null);
    const [isDismissing, setIsDismissing] = useState(false);

    const proposeFromGap = (gap: GapRow): void => {
        const firstRelated = gap.related[0];

        setProposeTarget({
            mode: 'create',
            area: firstRelated ? firstRelated.path.split('/')[0] : null,
            title: gap.summary,
            gapReportId: gap.id,
        });
    };

    const actions = (gap: GapRow) =>
        gap.status === 'open' ? (
            <div className="flex justify-end gap-1">
                <HeaderIconButton
                    type="button"
                    variant="outline"
                    size="icon-sm"
                    label={t('brain.gaps.propose')}
                    onClick={() => proposeFromGap(gap)}
                >
                    <FilePenLine className="size-3.5" />
                </HeaderIconButton>
                <HeaderIconButton
                    type="button"
                    variant="outline"
                    size="icon-sm"
                    className="text-destructive hover:text-destructive"
                    label={t('brain.gaps.dismiss')}
                    onClick={() => setPendingDismiss(gap)}
                >
                    <X className="size-3.5" />
                </HeaderIconButton>
            </div>
        ) : null;

    const dialogs = (
        <>
            <Drawer
                direction="right"
                open={proposeTarget !== null}
                onOpenChange={(isOpen) => {
                    if (!isOpen) {
                        setProposeTarget(null);
                    }
                }}
            >
                <ProposeChangeDrawer
                    target={proposeTarget}
                    open={proposeTarget !== null}
                    onCancel={() => setProposeTarget(null)}
                />
            </Drawer>

            <ConfirmDestructiveDialog
                open={pendingDismiss !== null}
                onOpenChange={(isOpen) => {
                    if (!isOpen) {
                        setPendingDismiss(null);
                    }
                }}
                title={t('brain.gaps.confirmDismissTitle')}
                description={t('brain.gaps.confirmDismissDescription')}
                confirmLabel={t('brain.gaps.dismiss')}
                confirming={isDismissing}
                onConfirm={() => {
                    if (pendingDismiss === null) {
                        return;
                    }

                    setIsDismissing(true);
                    router.delete(gapsDestroy.url(pendingDismiss.id), {
                        preserveScroll: true,
                        onFinish: () => setIsDismissing(false),
                        onSuccess: () => setPendingDismiss(null),
                    });
                }}
            />
        </>
    );

    return { actions, dialogs };
}
