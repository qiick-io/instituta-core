import { router, usePage } from '@inertiajs/react';
import { Building2, ChevronsUpDown, Package } from 'lucide-react';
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

function scopeDepth(scopeOption: InstitutaScopeOption): number {
    if (scopeOption.scope_type === 'organisation') {
        return 0;
    }

    if (scopeOption.scope_type === 'company') {
        return 1;
    }

    return 2;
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
        return <Package className="size-4 shrink-0 text-muted-foreground" />;
    }

    return <Building2 className="size-4 shrink-0 text-muted-foreground" />;
}

/**
 * Header control that switches the session brain perimeter.
 * Mirrors the app-ui org-switcher shell pattern: hierarchy, type labels, hide when there
 * is nothing to switch, and unique accessible names when display names collide.
 */
export function ScopeSwitcher() {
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
    const currentAccessibleName = t('brain.scope.optionName', {
        name: currentScope.label,
        type: currentTypeLabel,
    });

    if (scopes.length < 2) {
        return (
            <p
                className="max-w-56 truncate text-sm text-muted-foreground"
                aria-label={currentAccessibleName}
                title={currentAccessibleName}
            >
                <span className="font-medium text-foreground">
                    {scopeDisplayName(currentScope)}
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
                    className="max-w-28 justify-between gap-2 sm:max-w-64"
                    data-test="scope-switcher"
                >
                    <TypeIcon typeKey={currentTypeKey} />
                    <span className="min-w-0 truncate">
                        {scopeDisplayName(currentScope)}
                    </span>
                    <Badge
                        variant="muted"
                        className="hidden shrink-0 sm:inline-flex"
                    >
                        {currentTypeLabel}
                    </Badge>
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
                        const depth = scopeDepth(scopeOption);

                        return (
                            <DropdownMenuRadioItem
                                key={scopeValue(scopeOption)}
                                value={scopeValue(scopeOption)}
                                className="gap-2 py-2"
                                aria-label={accessibleName}
                            >
                                <span
                                    aria-hidden="true"
                                    className={cn(
                                        'inline-block shrink-0',
                                        depth === 1 && 'w-4',
                                        depth === 2 && 'w-8',
                                    )}
                                />
                                <TypeIcon typeKey={typeKey} />
                                <span className="min-w-0 flex-1 truncate">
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
