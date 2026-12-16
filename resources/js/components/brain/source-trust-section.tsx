import { Save } from 'lucide-react';
import { router } from '@inertiajs/react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import SourceTrustController from '@/actions/App/Http/Controllers/Brain/SourceTrustController';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { SourcePersonalDataSection } from '@/components/brain/source-personal-data-section';
import type { SourcePersonalDataRow } from '@/components/brain/source-personal-data-section';
import { PasswordInput } from '@/components/password-input';
import { Button } from '@/components/ui/button';
import {
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

const TRUST_LEVELS = ['untrusted', 'reference', 'authoritative'] as const;
type TrustLevel = (typeof TRUST_LEVELS)[number];

type PendingPromotion = {
    configuration: string;
    level: TrustLevel;
    sourceName: string;
    /** The agent request shown when the dialog opened, if this decision answers it. */
    requestId: string | null;
};

export type SourceTrustRow = {
    id: string;
    name: string;
    maximum_trust_level: TrustLevel;
    declared_trust_level: TrustLevel | null;
    trust_level: TrustLevel;
    trust_configuration: string | null;
    /** A trust increase an API key asked for; only a person applies it. */
    trust_request?: { id: string; trust_level: TrustLevel | null } | null;
};

/** A source details drawer for people who cannot edit its repository settings. */
export function SourceTrustDrawer({
    source,
}: {
    source: SourceTrustRow & SourcePersonalDataRow;
}) {
    const { t } = useTranslation();

    return (
        <DrawerContent className="overflow-clip">
            <DrawerHeader>
                <DrawerTitle>{source.name}</DrawerTitle>
                <DrawerDescription>
                    {t('brain.sources.formDescription')}
                </DrawerDescription>
            </DrawerHeader>
            <DrawerBody>
                <SourceTrustSection source={source} />
                <SourcePersonalDataSection source={source} />
            </DrawerBody>
        </DrawerContent>
    );
}

/** Shows the indexed trust, and lets authorised operators change its ceiling independently. */
export function SourceTrustSection({ source }: { source: SourceTrustRow }) {
    const { t } = useTranslation();
    const labelId = useId();
    const passwordId = useId();
    const requested = source.trust_request?.trust_level ?? null;
    const [selectedLevel, setSelectedLevel] = useState<TrustLevel | null>(
        requested,
    );
    const [promotion, setPromotion] = useState<PendingPromotion | null>(null);
    const [isSaving, setIsSaving] = useState(false);
    const [password, setPassword] = useState('');
    const [passwordError, setPasswordError] = useState<string>();
    const [trustError, setTrustError] = useState<string>();

    const ceiling = source.maximum_trust_level;
    const declared = source.declared_trust_level;
    const current = source.trust_level;
    const target = selectedLevel ?? ceiling;
    const isPromotion =
        TRUST_LEVELS.indexOf(target) > TRUST_LEVELS.indexOf(ceiling);
    const isLimitedByDeclaration =
        declared !== null &&
        TRUST_LEVELS.indexOf(declared) < TRUST_LEVELS.indexOf(ceiling);
    const hasPendingPromotion =
        TRUST_LEVELS.indexOf(current) <
        Math.min(
            TRUST_LEVELS.indexOf(declared ?? ceiling),
            TRUST_LEVELS.indexOf(ceiling),
        );

    const levelLabel = (level: TrustLevel): string =>
        t(`brain.sources.trust.levels.${level}`);

    const closeConfirmation = (): void => {
        setPromotion(null);
        setPassword('');
        setPasswordError(undefined);
    };

    const saveTrust = (confirmedPromotion?: PendingPromotion): void => {
        const configuration =
            confirmedPromotion?.configuration ?? source.trust_configuration;
        const level = confirmedPromotion?.level ?? target;

        if (
            configuration === null ||
            isSaving ||
            (!confirmedPromotion && level === ceiling)
        ) {
            return;
        }

        if (confirmedPromotion && password === '') {
            setPasswordError(t('brain.sources.trust.passwordRequired'));
            return;
        }

        setIsSaving(true);
        setTrustError(undefined);
        setPasswordError(undefined);

        router.patch(
            SourceTrustController.url(source.id),
            {
                trust_level: level,
                trust_configuration: configuration,
                ...(confirmedPromotion ? { confirmed: true, password } : {}),
                // Names the request captured when the dialog opened, never a newer one.
                ...(confirmedPromotion?.requestId
                    ? { policy_request_id: confirmedPromotion.requestId }
                    : {}),
                // The shared dialog only invokes this after the typed name matches.
                ...(confirmedPromotion?.level === 'authoritative'
                    ? {
                          source_name_confirmation:
                              confirmedPromotion.sourceName,
                      }
                    : {}),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    closeConfirmation();
                    setSelectedLevel(null);
                },
                onError: (errors) => {
                    setPassword('');

                    if (errors.password) {
                        setPasswordError(errors.password);
                    } else {
                        closeConfirmation();
                        setTrustError(Object.values(errors)[0]);
                    }
                },
                onFinish: () => setIsSaving(false),
            },
        );
    };

    return (
        <section aria-labelledby={labelId} className="space-y-3">
            <h3 id={labelId} className="text-sm font-medium">
                {t('brain.sources.trust.title')}
            </h3>
            <p className="text-sm text-muted-foreground" aria-live="polite">
                {t('brain.sources.trust.effective', {
                    level: levelLabel(current),
                })}
            </p>
            <ul className="space-y-1 text-sm text-muted-foreground">
                {TRUST_LEVELS.map((level) => (
                    <li key={level}>
                        <span className="font-medium text-foreground">
                            {levelLabel(level)}
                        </span>
                        {' · '}
                        {t(`brain.sources.trust.meanings.${level}`)}
                    </li>
                ))}
            </ul>
            {isLimitedByDeclaration ? (
                <p className="text-sm text-muted-foreground">
                    {t('brain.sources.trust.declarationLower', {
                        level: levelLabel(declared),
                    })}
                </p>
            ) : null}
            {hasPendingPromotion ? (
                <p className="text-sm text-muted-foreground">
                    {t('brain.sources.trust.pending')}
                </p>
            ) : null}
            {requested !== null && source.trust_configuration !== null ? (
                <p className="text-sm text-muted-foreground" role="status">
                    {t('brain.sources.trust.requested', {
                        level: levelLabel(requested),
                    })}
                </p>
            ) : null}
            {source.trust_configuration !== null ? (
                <Field>
                    <FieldLabel htmlFor="source-trust-ceiling">
                        {t('brain.sources.trust.ceiling')}
                    </FieldLabel>
                    <FieldDescription id="source-trust-ceiling-hint">
                        {t('brain.sources.trust.ceilingHint')}
                    </FieldDescription>
                    <div className="flex flex-wrap items-center gap-2">
                        <Select
                            value={target}
                            onValueChange={(value) => {
                                setSelectedLevel(value as TrustLevel);
                                setTrustError(undefined);
                            }}
                            disabled={isSaving}
                        >
                            <SelectTrigger
                                id="source-trust-ceiling"
                                aria-describedby="source-trust-ceiling-hint"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {TRUST_LEVELS.map((level) => (
                                    <SelectItem key={level} value={level}>
                                        {levelLabel(level)}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Button
                            type="button"
                            variant="primary-outline"
                            disabled={isSaving || target === ceiling}
                            onClick={() => {
                                if (
                                    isPromotion &&
                                    source.trust_configuration !== null
                                ) {
                                    setPromotion({
                                        configuration:
                                            source.trust_configuration,
                                        level: target,
                                        sourceName: source.name,
                                        requestId:
                                            source.trust_request &&
                                            target === requested
                                                ? source.trust_request.id
                                                : null,
                                    });
                                } else {
                                    saveTrust();
                                }
                            }}
                        >
                            <Save aria-hidden="true" />
                            {t('brain.sources.trust.save')}
                        </Button>
                    </div>
                    <FieldError>{trustError}</FieldError>
                </Field>
            ) : (
                <p className="text-sm text-muted-foreground">
                    {t('brain.sources.trust.ceilingValue', {
                        level: levelLabel(ceiling),
                    })}
                </p>
            )}
            {promotion !== null ? (
                <ConfirmDestructiveDialog
                    open
                    onOpenChange={(open) => {
                        if (!open && !isSaving) {
                            closeConfirmation();
                        }
                    }}
                    title={t('brain.sources.trust.confirmTitle', {
                        name: promotion.sourceName,
                    })}
                    description={
                        <div className="space-y-3">
                            <p>
                                {t('brain.sources.trust.confirmDescription', {
                                    level: levelLabel(promotion.level),
                                })}{' '}
                                {t(
                                    `brain.sources.trust.meanings.${promotion.level}`,
                                )}
                            </p>
                            <Field
                                data-invalid={passwordError ? true : undefined}
                            >
                                <FieldLabel htmlFor={passwordId}>
                                    {t('brain.sources.trust.password')}
                                </FieldLabel>
                                <PasswordInput
                                    id={passwordId}
                                    name="password"
                                    autoComplete="current-password"
                                    disabled={isSaving}
                                    aria-required="true"
                                    aria-invalid={
                                        passwordError ? true : undefined
                                    }
                                    aria-describedby={
                                        passwordError
                                            ? `${passwordId}-error`
                                            : undefined
                                    }
                                    value={password}
                                    onChange={(event) => {
                                        setPassword(event.target.value);
                                        setPasswordError(undefined);
                                    }}
                                />
                                <FieldError id={`${passwordId}-error`}>
                                    {passwordError}
                                </FieldError>
                            </Field>
                        </div>
                    }
                    typedConfirmation={
                        promotion.level === 'authoritative'
                            ? promotion.sourceName
                            : undefined
                    }
                    confirmLabel={t('brain.sources.trust.confirm')}
                    confirming={isSaving}
                    returnFocusTargetSelector="#source-trust-ceiling"
                    onConfirm={() => saveTrust(promotion)}
                />
            ) : null}
        </section>
    );
}
