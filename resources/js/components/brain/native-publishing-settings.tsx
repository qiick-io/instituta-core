import { Save } from 'lucide-react';
import { useForm } from '@inertiajs/react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import NativePublishingRuleController from '@/actions/App/Http/Controllers/Brain/NativePublishingRuleController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';

export type NativePublishingSettingsData = {
    scopeId: string;
    canSetRule: boolean;
    canSetOverrides: boolean;
    mode: string;
    effectiveMode: string;
    fourEyes: boolean;
    sourceOverride: boolean;
    areas: string[];
    needsChoice: boolean;
};

const modes = ['inherit', 'direct', 'publishers', 'always_review'];

export function NativePublishingSettings({
    settings,
}: {
    settings: NativePublishingSettingsData;
}) {
    const { t } = useTranslation();
    const id = useId();
    const form = useForm({
        scope_id: settings.scopeId,
        mode: settings.mode,
        four_eyes: settings.fourEyes,
        source_override: settings.sourceOverride,
        areas: settings.areas.join('\n'),
    });

    return (
        <details
            className="mb-4 rounded-md border p-4"
            open={settings.needsChoice || undefined}
        >
            <summary id={id} className="cursor-pointer font-medium">
                {t('brain.proposals.publishing.title')}
            </summary>
            <form
                aria-labelledby={id}
                className="mt-4 grid max-w-lg gap-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.transform((data) => ({
                        ...data,
                        mode: data.mode === 'inherit' ? null : data.mode,
                        areas: data.areas
                            .split('\n')
                            .map((area) => area.trim())
                            .filter(Boolean),
                    }));
                    form.patch(NativePublishingRuleController.url(), {
                        preserveScroll: true,
                    });
                }}
            >
                {settings.needsChoice && (
                    <p className="text-sm text-muted-foreground">
                        {t('brain.proposals.publishing.choose')}
                    </p>
                )}
                <p className="text-sm text-muted-foreground">
                    {t('brain.proposals.publishing.effective', {
                        mode: t(
                            `brain.proposals.publishing.mode.${settings.effectiveMode}`,
                        ),
                    })}
                </p>
                {settings.canSetRule && (
                    <div className="grid gap-3">
                        <Label htmlFor={`${id}-mode`}>
                            {t('brain.proposals.publishing.rule')}
                        </Label>
                        <Select
                            value={form.data.mode}
                            onValueChange={(value) =>
                                form.setData('mode', value)
                            }
                            name="mode"
                        >
                            <SelectTrigger
                                id={`${id}-mode`}
                                aria-invalid={Boolean(form.errors.mode)}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {modes.map((mode) => (
                                    <SelectItem key={mode} value={mode}>
                                        {t(
                                            `brain.proposals.publishing.mode.${mode}`,
                                        )}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={form.errors.mode} />
                        {form.data.mode === 'always_review' && (
                            <Label>
                                <Checkbox
                                    name="four_eyes"
                                    checked={form.data.four_eyes}
                                    onCheckedChange={(checked) =>
                                        form.setData(
                                            'four_eyes',
                                            checked === true,
                                        )
                                    }
                                />
                                {t('brain.proposals.publishing.fourEyes')}
                            </Label>
                        )}
                    </div>
                )}
                {settings.canSetOverrides && (
                    <>
                        <Label>
                            <Checkbox
                                name="source_override"
                                checked={form.data.source_override}
                                onCheckedChange={(checked) =>
                                    form.setData(
                                        'source_override',
                                        checked === true,
                                    )
                                }
                            />
                            {t('brain.proposals.publishing.sourceOverride')}
                        </Label>
                        <div className="grid gap-2">
                            <Label htmlFor={`${id}-areas`}>
                                {t('brain.proposals.publishing.areas')}
                            </Label>
                            <Textarea
                                id={`${id}-areas`}
                                name="areas"
                                value={form.data.areas}
                                onChange={(event) =>
                                    form.setData('areas', event.target.value)
                                }
                                aria-invalid={Boolean(form.errors.areas)}
                            />
                            <InputError
                                message={
                                    form.errors.areas ??
                                    Object.entries(form.errors).find(
                                        ([field]) => field.startsWith('areas.'),
                                    )?.[1]
                                }
                            />
                        </div>
                    </>
                )}
                <Button
                    type="submit"
                    className="justify-self-start"
                    variant="primary-outline"
                    disabled={form.processing}
                >
                    <Save aria-hidden="true" />
                    {t('brain.proposals.publishing.save')}
                </Button>
            </form>
        </details>
    );
}
