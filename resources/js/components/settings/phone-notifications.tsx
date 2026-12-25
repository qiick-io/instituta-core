import { router, usePage } from '@inertiajs/react';
import { BellRing, Smartphone } from 'lucide-react';
import { useState, useSyncExternalStore } from 'react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Item,
    ItemActions,
    ItemContent,
    ItemDescription,
    ItemGroup,
    ItemMedia,
    ItemTitle,
} from '@/components/ui/item';
import { firstInertiaError } from '@/lib/first-inertia-error';
import { formatDateTime } from '@/lib/format';
import {
    forgetPhone,
    phoneSupport,
    subscribePhone,
} from '@/lib/phone-notifications';
import type { PhoneSupport } from '@/lib/phone-notifications';
import { destroy, store, test } from '@/routes/phones';

const MAX_LABEL_LENGTH = 64;

type Phone = {
    id: string;
    label: string;
    isCurrent: boolean;
    createdAt: string | null;
    lastSuccessAt: string | null;
};

export type PhoneNotificationSettings = {
    /** Null when push is off for the instance or its keys cannot be read. */
    publicKey: string | null;
    isConfigured: boolean;
    phones: Phone[];
    suggestedLabel: string;
};

const neverChanges = () => () => undefined;

/** Settings → Profile: the phones that get a notification when something waits for the person. */
export function PhoneNotifications({
    publicKey,
    isConfigured,
    phones,
    suggestedLabel,
}: PhoneNotificationSettings) {
    const { t } = useTranslation();
    const support = useSyncExternalStore<PhoneSupport>(
        neverChanges,
        phoneSupport,
        () => 'unsupported',
    );

    return (
        <section id="phone-notifications" className="space-y-6">
            <Heading
                variant="small"
                title={t('settings.phoneNotifications.title')}
                description={t('settings.phoneNotifications.description')}
            />

            {phones.length > 0 && (
                <PhoneList phones={phones} canTest={publicKey !== null} />
            )}

            {publicKey === null ? (
                <p className="text-sm text-muted-foreground">
                    {isConfigured
                        ? t('settings.phoneNotifications.off')
                        : t('settings.phoneNotifications.notConfigured')}
                </p>
            ) : phones.some((phone) => phone.isCurrent) ? null : support ===
              'supported' ? (
                <RegisterPhone
                    publicKey={publicKey}
                    suggestedLabel={suggestedLabel}
                />
            ) : support === 'needs-home-screen' ? (
                <div className="space-y-2 text-sm">
                    <p>{t('settings.phoneNotifications.homeScreen.intro')}</p>
                    <ol className="list-decimal space-y-1 pl-5 text-muted-foreground">
                        <li>
                            {t('settings.phoneNotifications.homeScreen.share')}
                        </li>
                        <li>
                            {t('settings.phoneNotifications.homeScreen.add')}
                        </li>
                        <li>
                            {t('settings.phoneNotifications.homeScreen.open')}
                        </li>
                    </ol>
                </div>
            ) : (
                <p className="text-sm text-muted-foreground">
                    {t('settings.phoneNotifications.unsupported')}
                </p>
            )}
        </section>
    );
}

function RegisterPhone({
    publicKey,
    suggestedLabel,
}: {
    publicKey: string;
    suggestedLabel: string;
}) {
    const { t } = useTranslation();
    const [label, setLabel] = useState(suggestedLabel);
    const [error, setError] = useState<string | null>(null);
    const [labelError, setLabelError] = useState<string | null>(null);
    const [isRegistering, setIsRegistering] = useState(false);

    async function register() {
        setError(null);
        setLabelError(null);
        setIsRegistering(true);

        try {
            const subscription = await subscribePhone(publicKey);

            if (subscription === null) {
                setError(t('settings.phoneNotifications.denied'));
                setIsRegistering(false);

                return;
            }

            let isRegistered = false;
            router.post(
                store.url(),
                { ...subscription, label },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        isRegistered = true;
                    },
                    onError: ({ label: refusedLabel, ...others }) => {
                        setLabelError(refusedLabel ?? null);
                        setError(
                            refusedLabel
                                ? null
                                : firstInertiaError(
                                      others,
                                      t('settings.phoneNotifications.failed'),
                                  ),
                        );
                    },
                    onFinish: () => {
                        setIsRegistering(false);

                        // Also when the person closed the identity confirmation.
                        if (!isRegistered) {
                            void forgetPhone();
                        }
                    },
                },
            );
        } catch {
            setError(t('settings.phoneNotifications.failed'));
            setIsRegistering(false);
        }
    }

    return (
        <form
            className="space-y-4"
            onSubmit={(event) => {
                event.preventDefault();
                void register();
            }}
        >
            <Field data-invalid={labelError ? true : undefined}>
                <FieldLabel htmlFor="phone_label">
                    {t('settings.phoneNotifications.label')}
                </FieldLabel>
                <Input
                    id="phone_label"
                    value={label}
                    maxLength={MAX_LABEL_LENGTH}
                    required
                    onChange={(event) => setLabel(event.target.value)}
                    aria-invalid={labelError ? true : undefined}
                    aria-describedby={
                        labelError ? 'phone-label-error' : 'phone-label-hint'
                    }
                />
                <FieldDescription id="phone-label-hint">
                    {t('settings.phoneNotifications.hint')}
                </FieldDescription>
                <FieldError id="phone-label-error">{labelError}</FieldError>
            </Field>
            {error ? (
                <Alert variant="destructive">
                    <AlertDescription>{error}</AlertDescription>
                </Alert>
            ) : null}
            <Button
                type="submit"
                disabled={isRegistering}
                data-test="register-phone"
            >
                <BellRing aria-hidden="true" />
                {t('settings.phoneNotifications.register')}
            </Button>
        </form>
    );
}

function PhoneList({ phones, canTest }: { phones: Phone[]; canTest: boolean }) {
    const { t } = useTranslation();
    const timeZone = usePage().props.auth.user?.timezone ?? null;
    const [busyId, setBusyId] = useState<string | null>(null);
    const date = (value: string | null) =>
        value === null
            ? t('settings.phoneNotifications.never')
            : formatDateTime(value, undefined, undefined, timeZone);

    return (
        <ItemGroup className="gap-3">
            {phones.map((phone) => {
                const visit = {
                    preserveScroll: true,
                    onStart: () => setBusyId(phone.id),
                    onFinish: () => setBusyId(null),
                };

                return (
                    <Item key={phone.id} variant="outline" role="listitem">
                        <ItemMedia variant="icon">
                            <Smartphone aria-hidden="true" />
                        </ItemMedia>
                        <ItemContent className="min-w-0">
                            <ItemTitle className="break-words">
                                {phone.label}
                                {phone.isCurrent && (
                                    <Badge variant="success">
                                        {t('settings.sessions.thisDevice')}
                                    </Badge>
                                )}
                            </ItemTitle>
                            <ItemDescription className="line-clamp-none">
                                {t('settings.phoneNotifications.dates', {
                                    added: date(phone.createdAt),
                                    delivered: date(phone.lastSuccessAt),
                                })}
                            </ItemDescription>
                        </ItemContent>
                        <ItemActions className="flex-wrap">
                            {canTest && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={busyId === phone.id}
                                    aria-label={t(
                                        'settings.phoneNotifications.testLabel',
                                        { phone: phone.label },
                                    )}
                                    onClick={() =>
                                        router.post(
                                            test.url(phone.id),
                                            {},
                                            visit,
                                        )
                                    }
                                >
                                    {t('settings.phoneNotifications.test')}
                                </Button>
                            )}
                            <Button
                                type="button"
                                variant="destructive-outline"
                                disabled={busyId === phone.id}
                                aria-label={t(
                                    'settings.phoneNotifications.removeLabel',
                                    { phone: phone.label },
                                )}
                                onClick={() =>
                                    router.delete(destroy.url(phone.id), {
                                        ...visit,
                                        onSuccess: () => {
                                            if (phone.isCurrent) {
                                                void forgetPhone();
                                            }
                                        },
                                    })
                                }
                            >
                                {t('settings.phoneNotifications.remove')}
                            </Button>
                        </ItemActions>
                    </Item>
                );
            })}
        </ItemGroup>
    );
}
