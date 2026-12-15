import { Head, Link, useForm } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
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
import { StepUpDialog } from '@/components/step-up-dialog';
import { Alert, AlertDescription } from '@/components/ui/alert';
import AuthLayout from '@/layouts/auth-layout';
import { oauthStepUpTransport } from '@/lib/mcp-oauth-http';
import { approve, deny } from '@/routes/passport/authorizations';
import { edit as security } from '@/routes/security';

const CONSENT_PREVIEW_DEBOUNCE_MS = 350;

type AuthorizeProps = {
    authToken: string;
    client: McpOAuthConsentClient;
    requestedProductScopes: string[];
    isApprovalStepUpRequired?: boolean;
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
    isApprovalStepUpRequired,
    options,
}: AuthorizeProps) {
    const { t } = useTranslation();
    const [frameState, setFrameState] = useState<
        'checking' | 'allowed' | 'framed'
    >('checking');
    const [confirmation, setConfirmation] = useState<'new' | 'expired' | null>(
        null,
    );
    const transport = useMemo(
        () => oauthStepUpTransport('mcp-oauth.approve', authToken),
        [authToken],
    );

    useEffect(() => {
        const check = requestAnimationFrame(() => {
            setFrameState(canRenderConsentPage() ? 'allowed' : 'framed');
        });
        return () => cancelAnimationFrame(check);
    }, []);

    const isScopeUnspecified = requestedProductScopes.length === 0;
    const initialOptions = isScopeUnspecified
        ? options.scopes.filter((option) => option.value.endsWith(':read'))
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

    function submitApproval(proof?: string) {
        approval.post(approve.url(), {
            headers: proof ? { 'X-Mcp-OAuth-Step-Up': proof } : undefined,
            onHttpException: (response) => {
                if (response.status === 423) {
                    setConfirmation('expired');
                    return false;
                }
            },
        });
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
                        previewUrl ? (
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
                    onApprove={() => {
                        if (isApprovalStepUpRequired) {
                            setConfirmation('new');
                        } else {
                            submitApproval();
                        }
                    }}
                    onDeny={() => {
                        denial.transform(() => ({ auth_token: authToken }));
                        denial.delete(deny.url());
                    }}
                />
            )}
            {frameState === 'allowed' && confirmation && (
                <StepUpDialog
                    open
                    description={t('mcpOAuth.consent.stepUp')}
                    expired={confirmation === 'expired'}
                    transport={transport}
                    recovery={
                        <Link href={security.url()}>
                            {t('mcpOAuth.consent.manageFactors')}
                        </Link>
                    }
                    onCancel={() => setConfirmation(null)}
                    onConfirmed={({ proof }) => {
                        setConfirmation(null);
                        submitApproval(proof);
                    }}
                />
            )}
        </AuthLayout>
    );
}
