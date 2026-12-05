import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { ErrorPage as RegistryErrorPage } from '@/components/error-page';
import { PageLayout } from '@/components/layout/page-layout';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import type { BreadcrumbItem } from '@/types';

type ErrorPageProps = {
    status: 403 | 404 | 500 | 503;
    homeUrl: string;
    requestId?: string;
};

/**
 * Shared 403 / 404 / 500 / 503 page (app-ui `error-pages.md`).
 * App shell when signed in; auth layout when not. Body from `@qiick/error-page`.
 */
export default function ErrorPage({
    status,
    homeUrl,
    requestId,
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
                </div>
            </PageLayout>
        </>
    );

    if (isSignedIn) {
        return <AppLayout breadcrumbs={breadcrumbs}>{body}</AppLayout>;
    }

    return <AuthLayout>{body}</AuthLayout>;
}
