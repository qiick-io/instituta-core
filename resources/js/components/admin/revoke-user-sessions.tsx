import { LogOut } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { StepUpDialog } from '@/components/step-up-dialog';
import { oauthRequest, oauthResponseStatus, oauthStepUpTransport } from '@/lib/mcp-oauth-http';
import { toast } from '@/lib/toast';
import { destroy } from '@/routes/users/sessions';
import { edit as security } from '@/routes/security';
import type { AdminUserRow } from '@/types';

export function RevokeUserSessions({ user }: { user: AdminUserRow }) {
    const { t } = useTranslation();
    const [confirmation, setConfirmation] = useState<'new' | 'expired' | null>(null);
    const [isRevoking, setIsRevoking] = useState(false);
    const transport = useMemo(() => oauthStepUpTransport('sessions.admin-revoke', user.id), [user.id]);

    async function revoke(proof?: string) {
        setConfirmation(null);
        setIsRevoking(true);
        try {
            await oauthRequest({
                ...destroy(user.id),
                headers: { 'X-Mcp-OAuth-Step-Up': proof ?? '' },
            });
            toast.success(t('users.sessions.revoked'));
        } catch (error) {
            switch (oauthResponseStatus(error)) {
                case 423:
                    setConfirmation('expired');
                    break;
                case 409:
                    toast.error(t('users.sessions.appsIncomplete'));
                    break;
                default:
                    toast.error(t('users.sessions.failed'));
            }
        } finally {
            setIsRevoking(false);
        }
    }

    return (
        <>
            <HeaderIconButton
                type="button"
                variant="outline"
                size="icon-sm"
                label={t('users.sessions.revoke')}
                disabled={isRevoking}
                onClick={() => setConfirmation('new')}
            >
                <LogOut className="size-3.5" />
            </HeaderIconButton>
            {confirmation && (
                <StepUpDialog
                    open
                    description={t('users.sessions.confirm', { name: user.name })}
                    expired={confirmation === 'expired'}
                    recoveryHref={security.url()}
                    transport={transport}
                    onCancel={() => setConfirmation(null)}
                    onConfirmed={({ proof }) => void revoke(proof)}
                />
            )}
        </>
    );
}
