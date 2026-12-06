import { Link, usePage } from '@inertiajs/react';
import AppLogoIcon from '@/components/app-logo-icon';
import { SkipToContent } from '@/components/skip-to-content';
import { useAppearance } from '@/hooks/use-appearance';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

/**
 * Centered auth layout with logo, title, and description above the form.
 * Uploaded branding replaces the default mark when present.
 */
export default function AuthSimpleLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    const { name, projectAppearance } = usePage().props;
    const { resolvedAppearance } = useAppearance();
    const logoUrl =
        resolvedAppearance === 'dark'
            ? (projectAppearance?.logoDarkUrl ?? projectAppearance?.logoUrl)
            : projectAppearance?.logoUrl;

    return (
        <div className="flex min-h-svh flex-col items-center justify-center gap-6 bg-background p-6 md:p-12">
            <SkipToContent />
            <main id="main-content" tabIndex={-1} className="w-full max-w-sm">
                <div className="flex flex-col gap-8">
                    <div className="flex flex-col items-center gap-4">
                        <Link
                            href={home()}
                            className="flex flex-col items-center gap-2 font-medium"
                        >
                            <div className="mb-1 flex h-9 w-9 items-center justify-center rounded-md">
                                {logoUrl ? (
                                    <img
                                        src={logoUrl}
                                        alt={name}
                                        className="h-9 w-auto max-w-24 object-contain"
                                    />
                                ) : (
                                    <AppLogoIcon className="size-10" />
                                )}
                            </div>
                            <span className="sr-only">{name}</span>
                        </Link>

                        {title || description ? (
                            <div className="space-y-2 text-center">
                                {title ? (
                                    <h1 className="text-xl font-medium">
                                        {title}
                                    </h1>
                                ) : null}
                                {description ? (
                                    <p className="text-center text-sm text-muted-foreground">
                                        {description}
                                    </p>
                                ) : null}
                            </div>
                        ) : null}
                    </div>
                    {children}
                </div>
            </main>
        </div>
    );
}
