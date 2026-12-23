import { Sparkles } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { FieldError } from '@/components/ui/field';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { explainProposal, fetchAiStatus } from '@/lib/ai-chat';

/**
 * An optional explanation by the instance's own AI provider. Without a provider that is on and
 * online nothing is shown. It never changes the risk or the decision.
 */
export function ProposalExplanation({ proposalId }: { proposalId: string }) {
    const { t } = useTranslation();
    const { can } = useCan();
    const canUseAi = can(PermissionEnum.CanUseAi);
    const [isAvailable, setIsAvailable] = useState(false);
    const [isLoading, setIsLoading] = useState(false);
    const [explanation, setExplanation] = useState<string>();
    const [error, setError] = useState<string>();

    useEffect(() => {
        if (!canUseAi) {
            return;
        }

        const controller = new AbortController();
        fetchAiStatus(controller.signal)
            .then((status) => setIsAvailable(status.enabled && status.online))
            .catch(() => setIsAvailable(false));

        return () => controller.abort();
    }, [canUseAi]);

    if (!isAvailable) {
        return null;
    }

    const explain = (): void => {
        setIsLoading(true);
        setError(undefined);
        void explainProposal(proposalId)
            .then(setExplanation)
            .catch((failure: Error) => setError(failure.message))
            .finally(() => setIsLoading(false));
    };

    return (
        <section
            aria-labelledby="proposal-explanation"
            className="space-y-2 rounded-xl border border-ai-border bg-ai-bg p-3"
        >
            <h3
                id="proposal-explanation"
                className="flex items-center gap-2 text-sm font-medium"
            >
                <Sparkles aria-hidden="true" className="size-4 text-ai-text" />
                {t('brain.proposals.explanation.title')}
            </h3>
            <p className="text-xs text-muted-foreground">
                {t('brain.proposals.explanation.hint')}
            </p>
            <div role="status" className="text-sm whitespace-pre-wrap">
                {explanation}
            </div>
            {explanation === undefined ? (
                <Button
                    type="button"
                    variant="primary-outline"
                    disabled={isLoading}
                    onClick={explain}
                >
                    {t(
                        isLoading
                            ? 'brain.proposals.explanation.loading'
                            : 'brain.proposals.explanation.action',
                    )}
                </Button>
            ) : null}
            <FieldError>{error}</FieldError>
        </section>
    );
}
