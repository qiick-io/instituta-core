import { router, usePage } from '@inertiajs/react';
import { ChevronsUpDown } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    ScopeOptionLeading,
    scopeLeadingKind,
} from '@/components/brain/scope-option-leading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import type { InstitutaScopeOption } from '@/types';
import { cn } from '@/lib/utils';
import { update as scope } from '@/routes/scope';

type ScopeTypeKey =
    | 'organisation'
    | 'company'
    | 'ownCompany'
    | 'client'
    | 'product';

function scopeValue(
    scopeOption: Pick<InstitutaScopeOption, 'scope_type' | 'scope_id'>,
): string {
    return `${scopeOption.scope_type}:${scopeOption.scope_id}`;
}

function scopeTypeKey(scopeOption: InstitutaScopeOption): ScopeTypeKey {
    if (scopeOption.scope_type === 'organisation') {
        return 'organisation';
    }

    if (scopeOption.scope_type === 'product') {
        return 'product';
    }

    if (scopeOption.kind === 'own') {
        return 'ownCompany';
    }

    if (scopeOption.kind === 'client') {
        return 'client';
    }

    return 'company';
}

/** Product payloads use "Company / Product"; under a company row only the product name is shown. */
function scopeDisplayName(scopeOption: InstitutaScopeOption): string {
    if (
        scopeOption.scope_type === 'product' &&
        scopeOption.label.includes(' / ')
    ) {
        return scopeOption.label.slice(
            scopeOption.label.lastIndexOf(' / ') + 3,
        );
    }

    return scopeOption.label;
}

/**
 * Organisation-wide is a shared layer over every company: primary "All companies",
 * not the organisation display name (which collides with the own-company row).
 */
function scopePrimaryLabel(
    scopeOption: InstitutaScopeOption,
    typeLabel: string,
): string {
    if (scopeOption.scope_type === 'organisation') {
        return typeLabel;
    }

    return scopeDisplayName(scopeOption);
}

/**
 * Organisation name under "All companies" only disambiguates when the user can
 * see more than one organisation; a single-org install often reuses that name
 * for the own company and the subtitle then reads like a second company.
 */
function hasMultipleOrganisationScopes(
    scopeOptions: InstitutaScopeOption[],
): boolean {
    return (
        scopeOptions.filter(
            (scopeOption) => scopeOption.scope_type === 'organisation',
        ).length > 1
    );
}

function organisationAccessibleName(
    typeLabel: string,
    organisationLabelWithType: string,
    shouldShowOrganisationSubtitle: boolean,
): string {
    return shouldShowOrganisationSubtitle
        ? organisationLabelWithType
        : typeLabel;
}

/**
 * Truncates with an ellipsis and sets the native title only when the label overflows,
 * so a nested tooltip is not required inside the menu trigger button.
 */
function TruncatingName({
    name,
    className,
}: {
    name: string;
    className?: string;
}) {
    const labelRef = useRef<HTMLSpanElement>(null);
    const [isTruncated, setIsTruncated] = useState(false);

    useEffect(() => {
        const label = labelRef.current;

        if (label === null) {
            return;
        }

        const measureOverflow = (): void => {
            setIsTruncated(label.scrollWidth > label.clientWidth + 1);
        };

        measureOverflow();
        const observer = new ResizeObserver(measureOverflow);
        observer.observe(label);

        return () => {
            observer.disconnect();
        };
    }, [name]);

    return (
        <span
            ref={labelRef}
            data-test="scope-switcher-name"
            className={cn('min-w-0 truncate', className)}
            title={isTruncated ? name : undefined}
        >
            {name}
        </span>
    );
}

/**
 * Header control that switches the session brain perimeter.
 * Mirrors the app-ui org-switcher shell pattern: type labels, hide when there
 * is nothing to switch, and unique accessible names when display names collide.
 * Organisation-wide uses "All companies" with a layers icon so it reads as the
 * shared layer, not another company row. Company rows reuse UserAvatar (logo or
 * initials) like the clients list. Single-choice rows use the Select check mark
 * at the end of the row (never a radio dot) so icons and names stay aligned;
 * company and product type badges carry hierarchy.
 */
export function ScopeSwitcher({ isCompact = false }: { isCompact?: boolean }) {
    const { t } = useTranslation();
    const { instituta } = usePage().props;
    const scopes = instituta?.scopes ?? [];
    const perimeter = instituta?.perimeter;
    const shouldShowOrganisationSubtitle =
        hasMultipleOrganisationScopes(scopes);

    if (scopes.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                {t('brain.scope.none')}
            </p>
        );
    }

    const current =
        perimeter !== null && perimeter !== undefined
            ? scopeValue(perimeter)
            : scopeValue(scopes[0]);
    const currentScope =
        scopes.find((scopeOption) => scopeValue(scopeOption) === current) ??
        scopes[0];
    const currentTypeKey = scopeTypeKey(currentScope);
    const currentTypeLabel = t(`brain.scope.types.${currentTypeKey}`);
    const currentPrimaryLabel = scopePrimaryLabel(
        currentScope,
        currentTypeLabel,
    );
    const currentAccessibleName =
        currentScope.scope_type === 'organisation'
            ? organisationAccessibleName(
                  currentTypeLabel,
                  t('brain.scope.optionName', {
                      name: currentTypeLabel,
                      type: currentScope.label,
                  }),
                  shouldShowOrganisationSubtitle,
              )
            : t('brain.scope.optionName', {
                  name: currentScope.label,
                  type: currentTypeLabel,
              });
    const currentSecondaryLabel =
        currentScope.scope_type === 'organisation'
            ? shouldShowOrganisationSubtitle
                ? currentScope.label
                : null
            : currentTypeLabel;

    if (scopes.length < 2) {
        return (
            <p
                className={cn(
                    'truncate text-sm text-muted-foreground',
                    isCompact ? 'max-sm:sr-only sm:max-w-56' : 'max-w-56',
                )}
                aria-label={currentAccessibleName}
                title={currentAccessibleName}
            >
                <span className="font-medium text-foreground">
                    {currentPrimaryLabel}
                </span>
                {currentSecondaryLabel !== null ? (
                    <span className="text-muted-foreground">
                        {' · '}
                        {currentSecondaryLabel}
                    </span>
                ) : null}
            </p>
        );
    }

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="outline"
                    aria-label={`${t('brain.scope.label')}: ${currentAccessibleName}`}
                    className={cn(
                        'min-w-0 justify-between gap-2 sm:max-w-72',
                        !isCompact && 'max-w-56',
                    )}
                    data-test="scope-switcher"
                >
                    <ScopeOptionLeading
                        kind={scopeLeadingKind(currentScope)}
                        scopeId={currentScope.scope_id}
                        name={scopeDisplayName(currentScope)}
                        logoUrl={currentScope.logo_url}
                    />
                    <TruncatingName
                        name={currentPrimaryLabel}
                        className={cn(
                            'flex-1 text-left',
                            isCompact && 'max-sm:hidden',
                        )}
                    />
                    <ChevronsUpDown
                        className={cn(
                            'size-4 shrink-0 opacity-50',
                            isCompact && 'max-sm:hidden',
                        )}
                    />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="min-w-64">
                <DropdownMenuLabel className="space-y-1 font-normal">
                    <span className="block font-medium">
                        {t('brain.scope.label')}
                    </span>
                    <span className="block text-xs text-muted-foreground">
                        {t('brain.scope.help')}
                    </span>
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                <DropdownMenuRadioGroup
                    value={current}
                    onValueChange={(value) => {
                        const [scopeType, scopeId] = value.split(':');

                        if (!scopeType || !scopeId) {
                            return;
                        }

                        router.post(
                            scope.url(),
                            {
                                scope_type: scopeType,
                                scope_id: scopeId,
                            },
                            {
                                preserveScroll: true,
                            },
                        );
                    }}
                >
                    {scopes.flatMap((scopeOption, index) => {
                        const typeKey = scopeTypeKey(scopeOption);
                        const typeLabel = t(`brain.scope.types.${typeKey}`);
                        const primaryLabel = scopePrimaryLabel(
                            scopeOption,
                            typeLabel,
                        );
                        const isOrganisation =
                            scopeOption.scope_type === 'organisation';
                        const accessibleName = isOrganisation
                            ? organisationAccessibleName(
                                  typeLabel,
                                  t('brain.scope.optionName', {
                                      name: typeLabel,
                                      type: scopeOption.label,
                                  }),
                                  shouldShowOrganisationSubtitle,
                              )
                            : t('brain.scope.optionName', {
                                  name: scopeOption.label,
                                  type: typeLabel,
                              });
                        const nextScope = scopes[index + 1];
                        const shouldSeparateAfterOrganisation =
                            isOrganisation &&
                            nextScope !== undefined &&
                            nextScope.scope_type !== 'organisation';

                        const option = (
                            <DropdownMenuRadioItem
                                key={scopeValue(scopeOption)}
                                value={scopeValue(scopeOption)}
                                className="gap-2 py-2"
                                aria-label={accessibleName}
                                data-test="scope-switcher-option"
                            >
                                <ScopeOptionLeading
                                    kind={scopeLeadingKind(scopeOption)}
                                    scopeId={scopeOption.scope_id}
                                    name={scopeDisplayName(scopeOption)}
                                    logoUrl={scopeOption.logo_url}
                                />
                                <span className="min-w-0 flex-1">
                                    <span
                                        data-test="scope-switcher-option-name"
                                        className="block truncate"
                                    >
                                        {primaryLabel}
                                    </span>
                                    {isOrganisation &&
                                    shouldShowOrganisationSubtitle ? (
                                        <span
                                            data-test="scope-switcher-option-secondary"
                                            className="block truncate text-xs text-muted-foreground"
                                        >
                                            {scopeOption.label}
                                        </span>
                                    ) : null}
                                </span>
                                {isOrganisation ? null : (
                                    <Badge variant="muted">{typeLabel}</Badge>
                                )}
                            </DropdownMenuRadioItem>
                        );

                        if (!shouldSeparateAfterOrganisation) {
                            return [option];
                        }

                        return [
                            option,
                            <DropdownMenuSeparator
                                key={`after-${scopeValue(scopeOption)}`}
                            />,
                        ];
                    })}
                </DropdownMenuRadioGroup>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
