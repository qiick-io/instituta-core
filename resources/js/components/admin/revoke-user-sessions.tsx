import { LogOut } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { oauthRequest, oauthResponseStatus } from '@/lib/mcp-oauth-http';
import { toast } from '@/lib/toast';
import { destroy } from '@/routes/users/sessions';
import type { AdminUserRow } from '@/types';

/** The server challenges the request and the shared dialog confirms the administrator. */
export function RevokeUserSessions({ user }: { user: AdminUserRow }) {
    const { t } = useTranslation();
    const [isRevoking, setIsRevoking] = useState(false);

    async function revoke() {
        setIsRevoking(true);
        try {
            await oauthRequest({ ...destroy(user.id) });
            toast.success(t('users.sessions.revoked'));
        } catch (error) {
            if (error instanceof DOMException && error.name === 'AbortError') {
                return;
            }
            toast.error(
                t(
                    oauthResponseStatus(error) === 409
                        ? 'users.sessions.appsIncomplete'
                        : 'users.sessions.failed',
                ),
            );
        } finally {
            setIsRevoking(false);
        }
    }

    return (
        <HeaderIconButton
            type="button"
            variant="outline"
            size="icon-sm"
            label={t('users.sessions.revoke')}
            disabled={isRevoking}
            onClick={() => void revoke()}
        >
            <LogOut className="size-3.5" />
        </HeaderIconButton>
    );
}
