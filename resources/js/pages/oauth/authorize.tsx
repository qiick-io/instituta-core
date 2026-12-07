import { Head, useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
    FieldLegend,
    FieldSet,
} from '@/components/ui/field';
import AuthLayout from '@/layouts/auth-layout';
import { approve, deny } from '@/routes/passport/authorizations';

type ConsentOption = {
    value: string;
    label: string;
    isGrantable: boolean;
    description: string | null;
};

type AuthorizeProps = {
    authToken: string;
    client: {
        name: string;
        redirectHost: string;
        isNameSelfAsserted: boolean;
        isRedirectLoopback: boolean;
        operatorName?: string;
    };
    options: {
        canGrant: boolean;
        scopes: ConsentOption[];
        resources: ConsentOption[];
        organisations: ConsentOption[];
        notices: string[];
    };
};

/**
 * Shows the current brain scope and requires consent before a client can open proposals.
 * Uses the auth-card consent pattern from Externa's OAuth authorize page.
 */
export default function OAuthAuthorize({
    authToken,
    client,
    options,
}: AuthorizeProps) {
    const { t } = useTranslation();
    const [scope] = options.resources;
    const [organisation] = options.organisations;
    const canPropose = options.scopes.some(
        (option) => option.value === 'brain:write' && option.isGrantable,
    );
    const approval = useForm({
        auth_token: authToken,
        scopes: ['brain:read'],
        resources: scope ? [scope.value] : [],
    });
    const denial = useForm({ auth_token: authToken });
    const isBusy = approval.processing || denial.processing;
    const heading = t('oauth.authorize.title');

    return (
        <AuthLayout title={heading}>
            <Head title={heading} />
            <p className="text-sm break-words">
                {t('oauth.authorize.client', {
                    name: client.name,
                    host: client.redirectHost,
                })}
            </p>
            {client.isNameSelfAsserted && (
                <FieldDescription>
                    {t('oauth.authorize.claimedName')}
                </FieldDescription>
            )}
            {client.operatorName && (
                <p className="text-sm">
                    {t('oauth.authorize.operator', {
                        name: client.operatorName,
                    })}
                </p>
            )}
            {client.isRedirectLoopback && (
                <FieldDescription>
                    {t('oauth.authorize.loopback')}
                </FieldDescription>
            )}
            {options.notices.map((notice) => (
                <p className="text-sm" key={notice}>
                    {notice}
                </p>
            ))}

            <form
                aria-label={heading}
                className="grid gap-4"
                onSubmit={(event) => {
                    event.preventDefault();

                    if (options.canGrant) {
                        approval.post(approve.url());
                    }
                }}
            >
                {options.canGrant && scope && organisation ? (
                    <FieldSet>
                        <FieldLegend>{t('oauth.authorize.access')}</FieldLegend>
                        <FieldDescription>
                            {organisation.label} · {scope.label}
                        </FieldDescription>
                        {scope.description && (
                            <FieldDescription>
                                {scope.description}
                            </FieldDescription>
                        )}
                        <FieldDescription>
                            {t('oauth.authorize.read')}
                        </FieldDescription>
                        <FieldGroup>
                            <Field orientation="horizontal">
                                <Checkbox
                                    id="oauth-proposals"
                                    disabled={!canPropose || isBusy}
                                    checked={approval.data.scopes.includes(
                                        'brain:write',
                                    )}
                                    onCheckedChange={(checked) => {
                                        approval.setData(
                                            'scopes',
                                            checked === true
                                                ? ['brain:read', 'brain:write']
                                                : ['brain:read'],
                                        );
                                    }}
                                />
                                <FieldLabel htmlFor="oauth-proposals">
                                    {t('oauth.authorize.propose')}
                                </FieldLabel>
                            </Field>
                        </FieldGroup>
                    </FieldSet>
                ) : (
                    <FieldDescription>
                        {t('oauth.authorize.unavailable')}
                    </FieldDescription>
                )}

                <FieldError
                    errors={Object.values(approval.errors).map((message) => ({
                        message,
                    }))}
                />

                <div className="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        disabled={isBusy}
                        onClick={() => denial.delete(deny.url())}
                    >
                        {t('oauth.authorize.deny')}
                    </Button>
                    {options.canGrant && (
                        <Button type="submit" disabled={isBusy}>
                            {t('oauth.authorize.approve')}
                        </Button>
                    )}
                </div>
            </form>
        </AuthLayout>
    );
}
