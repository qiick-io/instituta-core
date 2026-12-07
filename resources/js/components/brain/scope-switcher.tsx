import { router, usePage } from '@inertiajs/react';
import { Building2, ChevronsUpDown, Package } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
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

function TypeIcon({ typeKey }: { typeKey: ScopeTypeKey }) {
    if (typeKey === 'product') {
        return (
            <Package
                data-test="scope-switcher-icon"
                className="size-4 shrink-0 text-muted-foreground"
            />
        );
    }

    return (
        <Building2
            data-test="scope-switcher-icon"
            className="size-4 shrink-0 text-muted-foreground"
        />
    );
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
 * Single-choice rows use the Select check mark at the end of the row (never a
 * radio dot) so icons and names stay aligned; type badges carry hierarchy.
 */
export function ScopeSwitcher({ isCompact = false }: { isCompact?: boolean }) {
    const { t } = useTranslation();
    const { instituta } = usePage().props;
    const scopes = instituta?.scopes ?? [];
    const perimeter = instituta?.perimeter;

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
    const currentDisplayName = scopeDisplayName(currentScope);
    const currentAccessibleName = t('brain.scope.optionName', {
        name: currentScope.label,
        type: currentTypeLabel,
    });

    if (scopes.length < 2) {
        return (
            <p
                className={cn(
                    'truncate text-sm text-muted-foreground',
                    isCompact ? 'max-w-16 sm:max-w-56' : 'max-w-56',
                )}
                aria-label={currentAccessibleName}
                title={currentAccessibleName}
            >
                <span className="font-medium text-foreground">
                    {currentDisplayName}
                </span>
                <span className="text-muted-foreground">
                    {' · '}
                    {currentTypeLabel}
                </span>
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
                        isCompact ? 'max-w-16' : 'max-w-56',
                    )}
                    data-test="scope-switcher"
                >
                    <TypeIcon typeKey={currentTypeKey} />
                    <TruncatingName
                        name={currentDisplayName}
                        className="flex-1 text-left"
                    />
                    <ChevronsUpDown className="size-4 shrink-0 opacity-50" />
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
                    {scopes.map((scopeOption) => {
                        const typeKey = scopeTypeKey(scopeOption);
                        const typeLabel = t(`brain.scope.types.${typeKey}`);
                        const accessibleName = t('brain.scope.optionName', {
                            name: scopeOption.label,
                            type: typeLabel,
                        });

                        return (
                            <DropdownMenuRadioItem
                                key={scopeValue(scopeOption)}
                                value={scopeValue(scopeOption)}
                                className="gap-2 py-2"
                                aria-label={accessibleName}
                                data-test="scope-switcher-option"
                            >
                                <TypeIcon typeKey={typeKey} />
                                <span
                                    data-test="scope-switcher-option-name"
                                    className="min-w-0 flex-1 truncate"
                                >
                                    {scopeDisplayName(scopeOption)}
                                </span>
                                <Badge variant="muted">{typeLabel}</Badge>
                            </DropdownMenuRadioItem>
                        );
                    })}
                </DropdownMenuRadioGroup>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
