import { Head, router, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { ErrorPage as RegistryErrorPage } from '@/components/error-page';
import { PageLayout } from '@/components/layout/page-layout';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import type { BreadcrumbItem } from '@/types';

type ErrorPageProps = {
    status: 403 | 404 | 500 | 503;
    homeUrl: string;
    requestId?: string;
    /** The deployed build, so a report names the code that failed. */
    buildId?: string | null;
    /** False after a form post or other change: a retry would repeat it as a GET. */
    isRetryable?: boolean;
};

/**
 * Shared 403 / 404 / 500 / 503 page (app-ui `error-pages.md`), with a retry for a server failure.
 * App shell when signed in; auth layout when not. Body from `@qiick/error-page`.
 */
export default function ErrorPage({
    status,
    homeUrl,
    requestId,
    buildId,
    isRetryable = false,
}: ErrorPageProps) {
    const { t } = useTranslation();
    const page = usePage();
    const isSignedIn = Boolean(
        (page.props.auth as { user?: unknown } | undefined)?.user,
    );

    const breadcrumbs: BreadcrumbItem[] = [
        {
            title: t(`errors.${status}.title`),
            href: homeUrl,
        },
    ];

    const body = (
        <>
            <Head title={t(`errors.${status}.title`)} />
            <PageLayout>
                <div data-test={`error-${status}`}>
                    <RegistryErrorPage
                        status={status}
                        recoveryHref={homeUrl}
                        isSignedIn={isSignedIn}
                        requestId={requestId}
                    />
                    {/* A server failure may pass: retry the same page. After a change, the recovery link above stays the only action. */}
                    {status >= 500 && isRetryable && (
                        <div className="flex justify-center">
                            <Button
                                variant="outline"
                                onClick={() => router.reload()}
                            >
                                {t('errors.tryAgain')}
                            </Button>
                        </div>
                    )}
                    {buildId && (
                        <p className="mt-4 text-center text-xs text-muted-foreground">
                            {t('errors.build', { id: buildId })}
                        </p>
                    )}
                </div>
            </PageLayout>
        </>
    );

    if (isSignedIn) {
        return <AppLayout breadcrumbs={breadcrumbs}>{body}</AppLayout>;
    }

    return <AuthLayout>{body}</AuthLayout>;
}
