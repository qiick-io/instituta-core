import { Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { InvitationFlow } from '@/components/auth/invitation-flow';
import AuthLayout from '@/layouts/auth-layout';

type InvitationProps =
    | { state: 'unavailable'; message?: string }
    | { state: 'sign-in'; signInHref: string; email: string }
    | { state: 'accept'; acceptHref: string; organisationName: string }
    | {
          state: 'credentials';
          passwordHref: string;
          passkeyHref: string;
          email: string;
      };

/**
 * Auth layout page that renders the shared invitation acceptance flow.
 */
export default function AcceptInvitation({
    invitation,
}: {
    invitation: InvitationProps;
}) {
    const { t } = useTranslation();
    const title = t('invitationFlow.title');
    const message =
        invitation.state === 'unavailable' ? invitation.message : undefined;

    return (
        <AuthLayout
            title={message === undefined ? undefined : title}
            description={message}
        >
            <Head title={title} />
            {message === undefined && <InvitationFlow {...invitation} />}
        </AuthLayout>
    );
}
