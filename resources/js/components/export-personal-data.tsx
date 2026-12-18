import { Download } from 'lucide-react';
import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import PersonalDataExportController from '@/actions/App/Http/Controllers/Settings/PersonalDataExportController';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';

/**
 * Settings → Profile: the signed-in person downloads their personal data as JSON (fleet F37,
 * GDPR Art. 15 / 20). A plain link, not an Inertia visit: the server may first send them to the
 * password confirmation, then answers with a file download.
 */
export default function ExportPersonalData({
    startsDownload = false,
}: {
    startsDownload?: boolean;
}) {
    const { t } = useTranslation();

    // After confirming on the confirmation page the server returns here: an Inertia visit
    // cannot save a file, so the download starts as a native navigation.
    useEffect(() => {
        if (startsDownload) {
            window.location.assign(PersonalDataExportController.url());
        }
    }, [startsDownload]);

    return (
        <div className="space-y-6">
            <Heading
                variant="small"
                title={t('settings.exportData.title')}
                description={t('settings.exportData.description')}
            />
            <Button variant="outline" asChild>
                <a
                    href={PersonalDataExportController.url()}
                    data-test="export-personal-data-button"
                >
                    <Download aria-hidden="true" />
                    {t('settings.exportData.button')}
                </a>
            </Button>
        </div>
    );
}
