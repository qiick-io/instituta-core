import { ExternalLink } from '@/components/external-link';
import { useTranslation } from 'react-i18next';
import {
    GITHUB_FINE_GRAINED_TOKEN_URL,
    gitCredentialHostGuideId,
} from '@/lib/git-credential-host-guide';

/** Short per-host steps for creating a token that Instituta can use (#496). */
export function GitCredentialHostGuide({
    host,
    expiresAt,
    owner,
    isOnboarding = false,
}: {
    host: string;
    expiresAt: string;
    owner?: string;
    isOnboarding?: boolean;
}) {
    const { t } = useTranslation();
    const guideId = gitCredentialHostGuideId(host);
    const githubUrl = new URL(GITHUB_FINE_GRAINED_TOKEN_URL);
    if (owner && /^[\w-]+$/.test(owner)) {
        githubUrl.searchParams.set('target_name', owner);
        githubUrl.searchParams.set('contents', 'read');
    }
    const expiryMarker = '{expiry}';
    const steps = t(`gitCredentials.guides.${guideId}.steps`, {
        returnObjects: true,
        expiry: isOnboarding
            ? expiryMarker
            : expiresAt || t('gitCredentials.guides.expiryPlaceholder'),
    });
    const stepList = Array.isArray(steps)
        ? steps
              .filter((step): step is string => typeof step === 'string')
              .map((step) =>
                  step.includes(expiryMarker)
                      ? t('brain.sources.wizard.chooseTokenExpiry')
                      : step,
              )
        : [];

    return (
        <div className="rounded-md border border-border bg-muted/30 p-3 text-sm">
            <p className="font-medium">
                {t(`gitCredentials.guides.${guideId}.title`)}
            </p>
            {guideId === 'github' ? (
                <p className="mt-2">
                    <ExternalLink
                        href={githubUrl.toString()}
                        className="inline-flex items-center gap-1 text-primary underline-offset-4 hover:underline"
                    >
                        {t('gitCredentials.guides.github.openLink')}
                    </ExternalLink>
                </p>
            ) : null}
            {stepList.length > 0 ? (
                <ol className="mt-2 list-decimal space-y-1 ps-4 text-muted-foreground">
                    {stepList.map((step) => (
                        <li key={step}>{step}</li>
                    ))}
                </ol>
            ) : null}
            <p className="mt-2 text-muted-foreground">
                {t(`gitCredentials.guides.${guideId}.note`)}
            </p>
        </div>
    );
}
