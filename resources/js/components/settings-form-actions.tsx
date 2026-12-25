import { Save } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { FormFooterActions } from '@/components/form-footer-actions';
import { FieldError } from '@/components/ui/field';
import { useSettingsRevision } from '@/hooks/use-settings-revision';

type SettingsFormActionsProps = {
    processing: boolean;
    recentlySuccessful: boolean;
    /** When supplied, disable Save while the form is clean. */
    isDirty?: boolean;
    'data-test'?: string;
};

/**
 * Sticky Save bar for settings forms — pinned to the bottom of the
 * settings content scroll pane while the form scrolls underneath. Uses the
 * shared {@link FormFooterActions} button rule (`docs/forms.md`). Also sends the settings revision
 * the form was opened with and shows the error when the settings changed since.
 */
export function SettingsFormActions({
    processing,
    recentlySuccessful,
    isDirty,
    'data-test': dataTest,
}: SettingsFormActionsProps) {
    const { t } = useTranslation();
    const { revision, error } = useSettingsRevision();

    return (
        <div className="sticky bottom-0 z-10 -mx-1 border-t border-border/80 bg-background/90 px-1 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] backdrop-blur-md supports-backdrop-filter:bg-background/75">
            {revision !== undefined && (
                <input
                    type="hidden"
                    name="settings_revision"
                    value={revision}
                />
            )}
            <FieldError role="alert" className="pb-3">
                {error}
            </FieldError>
            <FormFooterActions
                primaryLabel={t('common.save')}
                primaryIcon={<Save className="size-4" aria-hidden="true" />}
                primaryType="submit"
                isProcessing={processing}
                isPrimaryDisabled={isDirty === false}
                primaryDataTest={dataTest}
                status={
                    recentlySuccessful ? (
                        <p className="text-sm text-muted-foreground">
                            {t('common.saved')}
                        </p>
                    ) : processing ? (
                        <span className="sr-only">{t('a11y.saving')}</span>
                    ) : null
                }
            />
        </div>
    );
}
