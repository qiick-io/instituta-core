import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { hasLostRegistration } from '@/lib/phone-notifications';
import { toast } from '@/lib/toast';
import { edit } from '@/routes/profile';

/**
 * Tells the person when this phone silently stopped getting notifications. It stays mounted between
 * pages, so it runs once per start and again after each sign-in in the same window: the new session
 * has to learn which phone it is, or signing out would not end its notifications.
 */
export function PhoneRegistrationCheck() {
    const { t } = useTranslation();
    const userId = usePage().props.auth?.user?.id;

    useEffect(() => {
        if (userId === undefined) {
            return;
        }

        hasLostRegistration()
            .then((isLost) => {
                if (isLost) {
                    toast.warning(t('settings.phoneNotifications.lost'), {
                        action: {
                            label: t('settings.phoneNotifications.lostAction'),
                            onClick: () =>
                                router.visit(
                                    `${edit.url()}#phone-notifications`,
                                ),
                        },
                    });
                }
            })
            // Offline, or a browser that blocks service workers: nothing to tell.
            .catch(() => undefined);
    }, [t, userId]);

    return null;
}
