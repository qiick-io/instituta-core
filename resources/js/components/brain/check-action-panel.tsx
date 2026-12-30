import { useState } from 'react';
import type { FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import ResolvedActionCheckController from '@/actions/App/Http/Controllers/Brain/ResolvedActionCheckController';
import { CollapsibleSection } from '@/components/collapsible-section';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Field, FieldDescription, FieldLabel } from '@/components/ui/field';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { csrfHeaders } from '@/lib/identity-confirmation';

/** The same limit as the server. */
const MAX_DESCRIPTION_LENGTH = 1000;

type Citation = { path: string };

type CheckResult = {
    outcome: 'guidance_found' | 'needs_person' | 'no_guidance';
    rules: {
        item: string;
        severity: 'must' | 'should' | 'may';
        statement: string;
        citation: Citation;
    }[];
    decisions: {
        item: string;
        title: string;
        heading: string | null;
        citation: Citation;
    }[];
};

type State =
    | { status: 'idle' }
    | { status: 'checking' }
    | { status: 'done'; result: CheckResult }
    | { status: 'failed' };

/**
 * "Check an action": the answer of instituta_check for the signed-in person. It is advice and
 * records no gap.
 */
export function CheckActionPanel({ productId }: { productId: string | null }) {
    const { t } = useTranslation();
    const [description, setDescription] = useState('');
    const [state, setState] = useState<State>({ status: 'idle' });

    const submit = async (event: FormEvent<HTMLFormElement>): Promise<void> => {
        event.preventDefault();
        setState({ status: 'checking' });

        try {
            const response = await fetch(ResolvedActionCheckController.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...csrfHeaders(),
                },
                body: JSON.stringify({
                    action_description: description,
                    product: productId,
                }),
            });
            if (!response.ok) {
                throw new Error(`Check failed: ${response.status}`);
            }

            setState({
                status: 'done',
                result: (await response.json()) as CheckResult,
            });
        } catch {
            setState({ status: 'failed' });
        }
    };

    return (
        <CollapsibleSection
            label={t('brain.resolved.check.title')}
            hint={t('brain.resolved.check.hint')}
        >
            <form className="grid gap-3" onSubmit={submit}>
                <Field>
                    <FieldLabel htmlFor="check_action_description">
                        {t('brain.resolved.check.label')}
                    </FieldLabel>
                    <Textarea
                        id="check_action_description"
                        value={description}
                        maxLength={MAX_DESCRIPTION_LENGTH}
                        required
                        aria-describedby="check-action-description-help"
                        onChange={(event) => setDescription(event.target.value)}
                    />
                    <FieldDescription id="check-action-description-help">
                        {t('brain.resolved.check.help')}
                    </FieldDescription>
                </Field>
                <div className="flex justify-end">
                    <Button
                        type="submit"
                        disabled={
                            state.status === 'checking' ||
                            description.trim() === ''
                        }
                    >
                        {state.status === 'checking' ? <Spinner /> : null}
                        {t('brain.resolved.check.submit')}
                    </Button>
                </div>
            </form>
            <div aria-live="polite">
                {state.status === 'failed' ? (
                    <Alert variant="destructive">
                        <AlertTitle>
                            {t('brain.resolved.check.failedTitle')}
                        </AlertTitle>
                        <AlertDescription>
                            {t('brain.resolved.check.failed')}
                        </AlertDescription>
                    </Alert>
                ) : null}
                {state.status === 'done' ? (
                    <CheckAnswer result={state.result} />
                ) : null}
            </div>
        </CollapsibleSection>
    );
}

function CheckAnswer({ result }: { result: CheckResult }) {
    const { t } = useTranslation();
    const outcomeLabels = {
        guidance_found: [
            'brain.resolved.check.guidanceFound',
            'brain.resolved.check.guidanceFoundNext',
        ],
        needs_person: [
            'brain.resolved.check.needsPerson',
            'brain.resolved.check.needsPersonNext',
        ],
        no_guidance: [
            'brain.resolved.check.noGuidance',
            'brain.resolved.check.noGuidanceNext',
        ],
    } as const;
    const [title, description] = outcomeLabels[result.outcome];

    return (
        <div className="grid gap-3">
            <Alert
                variant={result.outcome === 'needs_person' ? 'warning' : 'info'}
            >
                <AlertTitle>{t(title)}</AlertTitle>
                <AlertDescription>{t(description)}</AlertDescription>
            </Alert>
            {result.rules.length > 0 ? (
                <section className="grid gap-2">
                    <h3 className="text-sm font-medium">
                        {t('brain.resolved.check.rules')}
                    </h3>
                    <ul className="grid gap-2">
                        {result.rules.map((rule) => (
                            <li
                                key={rule.item}
                                className="grid gap-1 rounded-md border p-3"
                            >
                                <div className="flex items-center gap-2">
                                    <Badge variant="secondary">
                                        {t(
                                            `brain.resolved.check.severity.${rule.severity}`,
                                        )}
                                    </Badge>
                                    <span className="font-mono text-xs text-muted-foreground">
                                        {rule.citation.path}
                                    </span>
                                </div>
                                <p className="text-sm">{rule.statement}</p>
                            </li>
                        ))}
                    </ul>
                </section>
            ) : null}
            {result.decisions.length > 0 ? (
                <section className="grid gap-2">
                    <h3 className="text-sm font-medium">
                        {t('brain.resolved.check.decisions')}
                    </h3>
                    <ul className="grid gap-2">
                        {result.decisions.map((decision) => (
                            <li
                                key={decision.item}
                                className="grid gap-1 rounded-md border p-3"
                            >
                                <span className="text-sm">
                                    {decision.heading
                                        ? `${decision.title}: ${decision.heading}`
                                        : decision.title}
                                </span>
                                <span className="font-mono text-xs text-muted-foreground">
                                    {decision.citation.path}
                                </span>
                            </li>
                        ))}
                    </ul>
                </section>
            ) : null}
        </div>
    );
}
