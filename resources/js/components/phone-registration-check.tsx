import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { hasLostRegistration } from '@/lib/phone-notifications';
import { toast } from '@/lib/toast';
import { edit } from '@/routes/profile';

let hasChecked = false;

/** Once per start: tells the person when this phone silently stopped getting notifications. */
export function PhoneRegistrationCheck() {
    const { t } = useTranslation();

    useEffect(() => {
        if (hasChecked) {
            return;
        }

        hasChecked = true;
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
    }, [t]);

    return null;
}
