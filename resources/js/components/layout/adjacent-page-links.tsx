import { router } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';

export type AdjacentPages = {
    previous: string | null;
    next: string | null;
};

/** Page controls for lists that only compute the adjacent links. */
export function AdjacentPageLinks({
    pagination,
    preserveState = false,
}: {
    pagination: AdjacentPages;
    preserveState?: boolean;
}) {
    const { t } = useTranslation();

    if (!pagination.previous && !pagination.next) {
        return null;
    }

    return (
        <div className="flex justify-end gap-2">
            {(['previous', 'next'] as const).map((direction) => {
                const url = pagination[direction];

                return (
                    <Button
                        key={direction}
                        type="button"
                        variant="ghost"
                        className="min-w-0 px-2.5"
                        disabled={!url}
                        onClick={() =>
                            url && router.visit(url, { preserveState })
                        }
                    >
                        {t(`pagination.${direction}`)}
                    </Button>
                );
            })}
        </div>
    );
}
