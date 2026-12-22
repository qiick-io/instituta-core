import { Deferred, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { formatDateTime, formatNumber } from '@/lib/format';

/** Edited as text so an empty entry limit stays empty instead of becoming 0. */
export type ActivityRetentionForm = {
    activity_retention_keep_latest: string;
    activity_retention_days: string;
    activity_retention_max_entries: string;
};

export type ActivityRetentionStatus = {
    minimum_days: number;
    security_minimum_days: number;
    last_purge: {
        at: string;
        is_successful: boolean;
        deleted: number;
        excess: number;
    } | null;
};

export type ActivityRetentionReadiness = {
    is_ready: boolean;
    message: string | null;
};

type Props = {
    values: ActivityRetentionForm;
    errors: Partial<Record<keyof ActivityRetentionForm, string>>;
    status: ActivityRetentionStatus;
    onChange: (name: keyof ActivityRetentionForm, value: string) => void;
};

/** Activity log retention: the editable policy, what always takes precedence, and the purge state. */
export function ActivityRetentionFields({
    values,
    errors,
    status,
    onChange,
}: Props) {
    const { t } = useTranslation();
    const fields = [
        {
            name: 'activity_retention_keep_latest',
            label: t('settings.instance.activityKeepLatest'),
            hint: t('settings.instance.activityKeepLatestHint'),
            min: 0,
            isRequired: true,
        },
        {
            name: 'activity_retention_days',
            label: t('settings.instance.activityRetentionDays'),
            hint: t('settings.instance.activityRetentionDaysHint', {
                days: status.minimum_days,
            }),
            min: status.minimum_days,
            isRequired: true,
        },
        {
            name: 'activity_retention_max_entries',
            label: t('settings.instance.activityMaxEntries'),
            hint: t('settings.instance.activityMaxEntriesHint'),
            min: 1,
            isRequired: false,
        },
    ] as const;

    return (
        <FieldGroup className="gap-6">
            {fields.map(({ name, label, hint, min, isRequired }) => (
                <Field
                    key={name}
                    data-invalid={errors[name] ? true : undefined}
                >
                    <FieldLabel htmlFor={name}>{label}</FieldLabel>
                    <Input
                        id={name}
                        name={name}
                        type="number"
                        inputMode="numeric"
                        min={min}
                        required={isRequired}
                        value={values[name]}
                        onChange={(event) => onChange(name, event.target.value)}
                        aria-invalid={errors[name] ? true : undefined}
                        aria-describedby={
                            errors[name] ? `${name}-error` : `${name}-hint`
                        }
                    />
                    <FieldDescription id={`${name}-hint`}>
                        {hint}
                    </FieldDescription>
                    <FieldError id={`${name}-error`}>{errors[name]}</FieldError>
                </Field>
            ))}

            <dl className="space-y-4 text-sm">
                <RetentionRow
                    title={t('settings.instance.retentionFloorTitle')}
                >
                    {t('settings.instance.retentionFloorDescription', {
                        days: status.minimum_days,
                        securityDays: status.security_minimum_days,
                    })}
                </RetentionRow>
                <RetentionRow
                    title={t('settings.instance.retentionHoldsTitle')}
                >
                    {t('settings.instance.retentionHoldsDescription')}
                </RetentionRow>
                <RetentionRow
                    title={t('settings.instance.retentionLastPurgeTitle')}
                >
                    <LastPurge lastPurge={status.last_purge} />
                </RetentionRow>
                <RetentionRow
                    title={t('settings.instance.retentionReadinessTitle')}
                >
                    <Deferred
                        data="activityRetentionReadiness"
                        fallback={<Skeleton className="h-5 w-24" />}
                    >
                        <Readiness />
                    </Deferred>
                </RetentionRow>
            </dl>
        </FieldGroup>
    );
}

function RetentionRow({
    title,
    children,
}: {
    title: string;
    children: React.ReactNode;
}) {
    return (
        <div className="space-y-1">
            <dt className="font-medium">{title}</dt>
            <dd className="text-muted-foreground">{children}</dd>
        </div>
    );
}

function LastPurge({
    lastPurge,
}: {
    lastPurge: ActivityRetentionStatus['last_purge'];
}) {
    const { t } = useTranslation();
    const timeZone = usePage().props.auth.user?.timezone ?? null;

    if (lastPurge === null) {
        return t('settings.instance.retentionLastPurgeNever');
    }

    const at = formatDateTime(lastPurge.at, undefined, undefined, timeZone);

    if (!lastPurge.is_successful) {
        return t('settings.instance.retentionLastPurgeFailed', { at });
    }

    return (
        <>
            {t('settings.instance.retentionLastPurgeResult', {
                at,
                deleted: formatNumber(lastPurge.deleted),
            })}
            {lastPurge.excess > 0 ? (
                <>
                    {' '}
                    {t('settings.instance.retentionLastPurgeExcess', {
                        excess: formatNumber(lastPurge.excess),
                    })}
                </>
            ) : null}
        </>
    );
}

function Readiness() {
    const { t } = useTranslation();
    const { activityRetentionReadiness: readiness } = usePage<{
        activityRetentionReadiness?: ActivityRetentionReadiness;
    }>().props;

    if (readiness === undefined) {
        return null;
    }

    return (
        <span className="flex flex-wrap items-center gap-2">
            <Badge variant={readiness.is_ready ? 'success' : 'destructive'}>
                {readiness.is_ready
                    ? t('settings.instance.retentionReady')
                    : t('settings.instance.retentionNotReady')}
            </Badge>
            {readiness.is_ready ? null : (
                <span>
                    {readiness.message ??
                        t('settings.instance.retentionNotReadyHint')}
                </span>
            )}
        </span>
    );
}
