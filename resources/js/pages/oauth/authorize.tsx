import { Head, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { canRenderConsentPage } from '../../../../vendor/qiick/laravel-mcp-oauth/resources/js/consent-frame.mjs';
import { ApiKeyEffectiveAccessPreview } from '@/components/api-keys/api-key-effective-access';
import {
    McpOAuthConsent,
    mcpOAuthConsentDefaultScopes,
} from '@/components/mcp-oauth/mcp-oauth-consent';
import type {
    McpOAuthConsentClient,
    McpOAuthConsentErrors,
    McpOAuthConsentOption,
} from '@/components/mcp-oauth/mcp-oauth-consent';
import { Alert, AlertDescription } from '@/components/ui/alert';
import AuthLayout from '@/layouts/auth-layout';
import { approve, deny } from '@/routes/passport/authorizations';

const CONSENT_PREVIEW_DEBOUNCE_MS = 350;

type AuthorizeProps = {
    authToken: string;
    client: McpOAuthConsentClient;
    requestedProductScopes: string[];
    options: {
        canGrant: boolean;
        scopes: McpOAuthConsentOption[];
        organisations: McpOAuthConsentOption[];
        resources: McpOAuthConsentOption[];
        notices: string[];
        workspaceName: string | null;
        effectiveAccessUrl: string | null;
    };
};

/** Connects a client through the package's pending authorization and live preview. */
export default function OAuthAuthorize({
    authToken,
    client,
    requestedProductScopes,
    options,
}: AuthorizeProps) {
    const { t } = useTranslation();
    const [frameState, setFrameState] = useState<
        'checking' | 'allowed' | 'framed'
    >('checking');

    useEffect(() => {
        const check = requestAnimationFrame(() => {
            setFrameState(canRenderConsentPage() ? 'allowed' : 'framed');
        });
        return () => cancelAnimationFrame(check);
    }, []);

    const isScopeUnspecified = requestedProductScopes.length === 0;
    const initialOptions = isScopeUnspecified
        ? options.scopes.filter((option) => option.value === 'brain:read')
        : options.scopes;
    const approval = useForm({
        auth_token: authToken,
        scopes: mcpOAuthConsentDefaultScopes(initialOptions),
        sensitive_scopes: [] as string[],
        organisation:
            options.organisations.length === 1
                ? options.organisations[0].value
                : '',
        resources: options.resources.map((option) => option.value),
    });
    const denial = useForm({ auth_token: authToken });
    const title = t('oauth.authorize.title');
    const {
        scopes,
        organisation,
        sensitive_scopes: sensitiveScopes,
    } = approval.data;
    const previewQuery = new URLSearchParams({ organisation });
    scopes.forEach((scope) => previewQuery.append('scopes[]', scope));
    sensitiveScopes.forEach((scope) =>
        previewQuery.append('sensitive_scopes[]', scope),
    );
    approval.data.resources.forEach((resource) =>
        previewQuery.append('resources[]', resource),
    );
    const previewUrl =
        options.effectiveAccessUrl && scopes.length > 0 && organisation
            ? `${options.effectiveAccessUrl}?${previewQuery}`
            : null;
    const scopeError =
        approval.errors.scopes ??
        Object.entries(approval.errors).find(([field]) =>
            field.startsWith('scopes.'),
        )?.[1] ??
        approval.errors.resources ??
        approval.errors.sensitive_scopes;

    const errors: McpOAuthConsentErrors = {
        scopes: scopeError,
        organisation: approval.errors.organisation,
        auth_token: approval.errors.auth_token,
    };

    /** The server challenges the approval and the shared dialog confirms the person. */
    function submitApproval() {
        approval.post(approve.url());
    }

    return (
        <AuthLayout title={title}>
            <Head title={title} />
            {frameState === 'framed' && (
                <Alert>
                    <AlertDescription>
                        {t('mcpOAuth.consent.topLevel')}
                    </AlertDescription>
                </Alert>
            )}
            {frameState === 'allowed' && (
                <McpOAuthConsent
                    client={client}
                    scopeOptions={options.scopes}
                    resources={[
                        {
                            resource: 'brain',
                            label: t('settingsNavigation.groups.domain'),
                            description: t('brain.keys.oauthScopeDescription'),
                        },
                        {
                            resource: 'brain-review',
                            label: t('brain.keys.reviewResourceLabel'),
                            description: t('brain.keys.reviewScopeDescription'),
                        },
                    ]}
                    organisations={options.organisations}
                    workspaceName={options.workspaceName ?? undefined}
                    canGrant={options.canGrant}
                    notices={options.notices}
                    scopes={scopes}
                    onScopesChange={(value) => {
                        approval.setData((current) => ({
                            ...current,
                            scopes: value,
                            sensitive_scopes: options.scopes
                                .filter(
                                    (option) =>
                                        option.isSensitive &&
                                        value.includes(option.value),
                                )
                                .map((option) => option.value),
                        }));
                        approval.clearErrors();
                    }}
                    organisation={organisation}
                    onOrganisationChange={(value) => {
                        approval.setData('organisation', value);
                        approval.clearErrors('organisation');
                    }}
                    effectiveAccess={
                        options.effectiveAccessUrl ? (
                            <ApiKeyEffectiveAccessPreview
                                url={previewUrl}
                                debounceMilliseconds={
                                    CONSENT_PREVIEW_DEBOUNCE_MS
                                }
                            />
                        ) : undefined
                    }
                    errors={errors}
                    isProcessing={approval.processing || denial.processing}
                    onApprove={submitApproval}
                    onDeny={() => {
                        denial.transform(() => ({ auth_token: authToken }));
                        denial.delete(deny.url());
                    }}
                />
            )}
        </AuthLayout>
    );
}
