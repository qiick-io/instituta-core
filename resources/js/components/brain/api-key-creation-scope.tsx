import { RefreshCw } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Combobox } from '@/components/admin/combobox';
import {
    ScopeOptionLeading,
    scopeLeadingKind,
} from '@/components/brain/scope-option-leading';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { FieldHelp } from '@/components/ui/field-help';
import { scopeOptions } from '@/routes/api-keys';
import type { AreaNames } from '@/hooks/use-area-label';
import type { InstitutaScopeOption } from '@/types/instituta';

export type ApiKeyCreationScope = Pick<
    InstitutaScopeOption,
    'scope_type' | 'scope_id' | 'label' | 'kind' | 'logo_url'
>;

type ScopeOptions = {
    areaOptions: string[];
    areaNames: AreaNames;
    canIssueWriteKey: boolean;
    canIssuePublishKey: boolean;
    canIssueDeleteKey: boolean;
    canIssueReviewKey: boolean;
    canIssueAdminKey: boolean;
};

/** Abort obsolete requests and bind each permission response to its own scope. */
export function useApiKeyScopeOptions(scopeType: string, scopeId: string) {
    const [instance, setInstance] = useState(0);
    const url = scopeId
        ? scopeOptions.url({
              query: { scope_type: scopeType, scope_id: scopeId },
          })
        : '';
    const [response, setResponse] = useState<{
        url: string;
        instance: number;
        options: ScopeOptions | null;
    }>();

    useEffect(() => {
        if (url === '') {
            return;
        }

        const controller = new AbortController();
        async function loadOptions() {
            try {
                const result = await fetch(url, {
                    cache: 'no-store',
                    headers: { Accept: 'application/json' },
                    mode: 'same-origin',
                    signal: controller.signal,
                });
                if (!result.ok) {
                    throw new Error();
                }

                const options: ScopeOptions = await result.json();
                if (!controller.signal.aborted) {
                    setResponse({ url, instance, options });
                }
            } catch {
                if (!controller.signal.aborted) {
                    setResponse({ url, instance, options: null });
                }
            }
        }

        void loadOptions();

        return () => controller.abort();
    }, [instance, url]);

    return {
        options:
            response?.url === url && response.instance === instance
                ? response.options
                : undefined,
        refreshOptions: () => setInstance((current) => current + 1),
    };
}

/** The key's issuance scope is independent of the session switcher. */
export function ApiKeyCreationScopeField({
    scopes,
    scopeType,
    scopeId,
    onChange,
    error,
    status,
    onRetry,
    isProcessing,
}: {
    scopes: ApiKeyCreationScope[];
    scopeType: string;
    scopeId: string;
    onChange: (scope: ApiKeyCreationScope) => void;
    error?: string;
    status: 'loading' | 'unavailable' | 'idle';
    onRetry: () => void;
    isProcessing: boolean;
}) {
    const { t } = useTranslation();

    return (
        <Field data-invalid={error ? true : undefined}>
            <div className="flex items-center gap-1">
                <FieldLabel htmlFor="api-key-creation-scope">
                    {t('brain.keys.colScope')}
                    <span aria-hidden="true">{' *'}</span>
                </FieldLabel>
                <FieldHelp label={t('brain.keys.scopeHelpLabel')}>
                    {t('brain.keys.scopeHelp')}
                </FieldHelp>
            </div>
            <Combobox
                id="api-key-creation-scope"
                required
                options={scopes.map((scope) => ({
                    value: `${scope.scope_type}:${scope.scope_id}`,
                    label: t('brain.scope.optionName', {
                        name: scope.label,
                        type: t(`brain.scope.types.${scope.scope_type}`),
                    }),
                    leading: (
                        <ScopeOptionLeading
                            kind={scopeLeadingKind(scope)}
                            scopeId={scope.scope_id}
                            name={scope.label}
                            logoUrl={scope.logo_url}
                            testId="api-key-scope-leading"
                        />
                    ),
                }))}
                value={scopeId ? `${scopeType}:${scopeId}` : ''}
                placeholder={t('brain.keys.selectScope')}
                disabled={isProcessing}
                aria-invalid={Boolean(error)}
                aria-describedby={
                    error ? 'api-key-creation-scope-error' : undefined
                }
                onValueChange={(value) => {
                    const scope = scopes.find(
                        (option) =>
                            `${option.scope_type}:${option.scope_id}` === value,
                    );
                    if (scope) {
                        onChange(scope);
                    }
                }}
            />
            <FieldError id="api-key-creation-scope-error">{error}</FieldError>
            {status === 'loading' && (
                <p role="status" className="text-sm text-muted-foreground">
                    {t('brain.keys.scopeLoading')}
                </p>
            )}
            {status === 'unavailable' && (
                <div className="flex items-center gap-2">
                    <p role="status" className="text-sm text-muted-foreground">
                        {t('brain.keys.scopeUnavailable')}
                    </p>
                    <Button
                        type="button"
                        variant="primary-outline"
                        size="sm"
                        onClick={onRetry}
                    >
                        <RefreshCw aria-hidden="true" />
                        {t('pageLoad.retry')}
                    </Button>
                </div>
            )}
        </Field>
    );
}
