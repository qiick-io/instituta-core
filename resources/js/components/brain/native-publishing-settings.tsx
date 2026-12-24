import { Pencil } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { NativePublishingFormDrawer } from '@/components/brain/native-publishing-form-drawer';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';

export type NativePublishingSettingsData = {
    scopeId: string;
    canSetRule: boolean;
    canSetOverrides: boolean;
    mode: string;
    effectiveMode: string;
    fourEyes: boolean;
    isEffectiveFourEyes: boolean;
    sourceOverride: boolean;
    areas: { id: string; label: string }[];
    needsChoice: boolean;
};

/** The publishing rule in force in this scope. Editing it happens in the drawer. */
export function NativePublishingSettings({
    settings,
}: {
    settings: NativePublishingSettingsData;
}) {
    const { t } = useTranslation();
    const titleId = useId();
    const [isEditing, setIsEditing] = useState(false);
    const summary = [
        {
            label: t('brain.proposals.publishing.effective'),
            value: t(
                `brain.proposals.publishing.mode.${settings.effectiveMode}`,
            ),
        },
        ...(settings.effectiveMode === 'always_review'
            ? [
                  {
                      label: t('brain.proposals.publishing.secondReviewer'),
                      value: settings.isEffectiveFourEyes
                          ? t('brain.proposals.publishing.required')
                          : t('brain.proposals.publishing.notRequired'),
                  },
              ]
            : []),
        {
            label: t('brain.proposals.publishing.source'),
            value: settings.sourceOverride
                ? t('brain.proposals.publishing.sourceAlways')
                : t('brain.proposals.publishing.sourceRule'),
        },
        {
            label: t('brain.proposals.publishing.areas'),
            value:
                settings.areas.map((area) => area.label).join(', ') ||
                t('brain.proposals.publishing.noAreas'),
        },
    ];

    return (
        <section aria-labelledby={titleId} className="mb-4">
            <Card className="gap-4 py-4">
                <CardHeader className="items-center px-4">
                    <CardTitle>
                        <h2 id={titleId}>
                            {t('brain.proposals.publishing.title')}
                        </h2>
                    </CardTitle>
                    <CardAction>
                        <Button
                            type="button"
                            variant="primary-outline"
                            onClick={() => setIsEditing(true)}
                        >
                            <Pencil aria-hidden="true" />
                            {t('brain.proposals.publishing.edit')}
                        </Button>
                    </CardAction>
                </CardHeader>
                <CardContent className="grid gap-4 px-4">
                    {settings.needsChoice ? (
                        <p className="text-sm">
                            {t('brain.proposals.publishing.choose')}
                        </p>
                    ) : null}
                    <dl className="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                        {summary.map(({ label, value }) => (
                            <div
                                key={label}
                                className="grid content-start gap-1"
                            >
                                <dt className="text-muted-foreground">
                                    {label}
                                </dt>
                                <dd className="font-medium wrap-anywhere">
                                    {value}
                                </dd>
                            </div>
                        ))}
                    </dl>
                </CardContent>
            </Card>
            <NativePublishingFormDrawer
                settings={settings}
                open={isEditing}
                onClose={() => setIsEditing(false)}
            />
        </section>
    );
}
