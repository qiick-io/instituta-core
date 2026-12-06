import { usePage } from '@inertiajs/react';

import AppLogoIcon from '@/components/app-logo-icon';
import { useAppearance } from '@/hooks/use-appearance';

/**
 * Brand mark and application name for sidebar chrome. Uploaded logos replace the
 * default mark; dark mode prefers logoDarkUrl when set.
 */
export default function AppLogo() {
    const { name, projectAppearance } = usePage().props;
    const { resolvedAppearance } = useAppearance();
    const logoUrl =
        resolvedAppearance === 'dark'
            ? (projectAppearance?.logoDarkUrl ?? projectAppearance?.logoUrl)
            : projectAppearance?.logoUrl;

    return (
        <>
            {logoUrl ? (
                <img
                    src={logoUrl}
                    alt={name}
                    className="h-8 w-auto max-w-24 object-contain"
                />
            ) : (
                <div className="flex aspect-square size-8 items-center justify-center">
                    <AppLogoIcon className="size-7" />
                </div>
            )}
            <div className="ml-1 grid flex-1 text-left text-sm">
                <span className="mb-0.5 truncate leading-tight font-semibold">
                    {name}
                </span>
            </div>
        </>
    );
}
