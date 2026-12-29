import { Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import {
    InvitationFlow,
    type InvitationFlowProps,
} from '@/components/auth/invitation-flow';
import AuthLayout from '@/layouts/auth-layout';

/**
 * Auth layout page that renders the shared invitation acceptance flow.
 */
export default function AcceptInvitation({
    invitation,
}: {
    invitation: InvitationFlowProps;
}) {
    const { t } = useTranslation();
    const title = t('invitationFlow.title');

    return (
        <AuthLayout>
            <Head title={title} />
            <InvitationFlow {...invitation} />
        </AuthLayout>
    );
}
