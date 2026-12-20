import { Layers, Package } from 'lucide-react';
import { UserAvatar } from '@/components/admin/user-avatar';
import type { InstitutaScopeOption } from '@/types';

type ScopeLeadingKind = 'organisation' | 'company' | 'product';

/**
 * Leading mark for a brain scope option: layers for All companies, UserAvatar
 * (logo or initials) for companies, package for products. Matches the clients
 * list avatar for company rows (#679).
 */
export function ScopeOptionLeading({
    kind,
    scopeId,
    name,
    logoUrl,
    testId = 'scope-switcher-icon',
}: {
    kind: ScopeLeadingKind;
    scopeId: string;
    name: string;
    logoUrl?: string | null;
    testId?: string;
}) {
    // size-6 box matches UserAvatar `sm` so every row's leading mark shares a left edge.
    if (kind === 'organisation') {
        return (
            <span
                data-test={testId}
                className="inline-flex size-6 shrink-0 items-center justify-center text-muted-foreground"
            >
                <Layers className="size-4" aria-hidden />
            </span>
        );
    }

    if (kind === 'product') {
        return (
            <span
                data-test={testId}
                className="inline-flex size-6 shrink-0 items-center justify-center text-muted-foreground"
            >
                <Package className="size-4" aria-hidden />
            </span>
        );
    }

    return (
        <span data-test={testId} className="inline-flex size-6 shrink-0">
            <UserAvatar
                userId={scopeId}
                name={name}
                imageUrl={logoUrl}
                size="sm"
            />
        </span>
    );
}

/** Map a switcher scope_type onto the leading kind. */
export function scopeLeadingKind(
    scopeOption: Pick<InstitutaScopeOption, 'scope_type'>,
): ScopeLeadingKind {
    if (scopeOption.scope_type === 'organisation') {
        return 'organisation';
    }

    if (scopeOption.scope_type === 'product') {
        return 'product';
    }

    return 'company';
}
