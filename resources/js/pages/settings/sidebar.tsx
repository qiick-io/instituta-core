import { Form, Head } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Lock } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import SidebarSettingsController from '@/actions/App/Http/Controllers/Settings/SidebarSettingsController';
import Heading from '@/components/heading';
import { SettingsFormActions } from '@/components/settings-form-actions';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Switch } from '@/components/ui/switch';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { cn } from '@/lib/utils';
import { edit as editSidebar } from '@/routes/instance/sidebar';
import { edit as editProfile } from '@/routes/profile';
import type { BreadcrumbItem } from '@/types';

type SidebarModuleSetting = {
    id: string;
    enabled: boolean;
    locked: boolean;
};

type Props = {
    project: {
        sidebar_modules: SidebarModuleSetting[];
    };
};

/**
 * Instance → Sidebar: module order and visibility (up/down controls; no drag dependency).
 */
export default function InstanceSidebarSettingsPage({ project }: Props) {
    const { t } = useTranslation();
    const [modules, setModules] = useState<SidebarModuleSetting[]>(
        () => project.sidebar_modules,
    );

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('settingsNavigation.title'), href: editProfile() },
        {
            title: t('settingsNavigation.items.sidebar'),
            href: editSidebar.url(),
        },
    ];

    const moduleLabel = (id: string): string => {
        const key = `settings.sidebar.modules.${id}`;
        const translated = t(key);

        return translated === key ? id : translated;
    };

    const moveModule = (index: number, offset: -1 | 1): void => {
        const target = index + offset;

        if (target < 0 || target >= modules.length) {
            return;
        }

        setModules((current) => {
            const next = [...current];
            const [row] = next.splice(index, 1);
            next.splice(target, 0, row);

            return next;
        });
    };

    const toggleModule = (id: string, enabled: boolean): void => {
        setModules((current) =>
            current.map((module) =>
                module.id === id && !module.locked
                    ? { ...module, enabled }
                    : module,
            ),
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <SettingsLayout>
                <Head title={t('settingsNavigation.items.sidebar')} />
                <h1 className="sr-only">
                    {t('settingsNavigation.items.sidebar')}
                </h1>
                <Heading
                    variant="small"
                    title={t('settingsNavigation.items.sidebar')}
                    description={t('settings.sidebar.description')}
                />
                <Form
                    {...SidebarSettingsController.update.form()}
                    options={{ preserveScroll: true }}
                    className="space-y-6"
                    noValidate
                >
                    {({ processing, recentlySuccessful, errors }) => (
                        <>
                            <input
                                type="hidden"
                                name="sidebar_modules"
                                value={JSON.stringify(modules)}
                            />
                            <Field
                                data-invalid={
                                    errors.sidebar_modules ? true : undefined
                                }
                            >
                                <FieldLabel className="sr-only">
                                    {t('settings.sidebar.modulesLabel')}
                                </FieldLabel>
                                <div className="space-y-2">
                                    {modules.map((module, index) => {
                                        const label = moduleLabel(module.id);

                                        return (
                                            <div
                                                key={module.id}
                                                className="flex items-center gap-3 rounded-md border px-3 py-2"
                                            >
                                                <span
                                                    className="flex size-4 items-center justify-center text-muted-foreground/40"
                                                    aria-hidden
                                                >
                                                    <Lock className="size-3.5" />
                                                </span>
                                                <Switch
                                                    id={`module-${module.id}`}
                                                    checked={module.enabled}
                                                    disabled={module.locked}
                                                    onCheckedChange={(
                                                        checked,
                                                    ) =>
                                                        toggleModule(
                                                            module.id,
                                                            checked,
                                                        )
                                                    }
                                                />
                                                <FieldLabel
                                                    htmlFor={`module-${module.id}`}
                                                    className={cn(
                                                        'flex-1 font-normal',
                                                        module.locked &&
                                                            'text-muted-foreground',
                                                    )}
                                                >
                                                    {label}
                                                    {module.locked ? ' *' : ''}
                                                </FieldLabel>
                                                <div className="flex shrink-0 gap-1">
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon-sm"
                                                        aria-label={t(
                                                            'settings.sidebar.moveModuleUp',
                                                            { module: label },
                                                        )}
                                                        aria-disabled={
                                                            index === 0
                                                        }
                                                        className="aria-disabled:cursor-default aria-disabled:opacity-50"
                                                        onClick={() => {
                                                            if (index > 0) {
                                                                moveModule(
                                                                    index,
                                                                    -1,
                                                                );
                                                            }
                                                        }}
                                                    >
                                                        <ArrowUp aria-hidden />
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon-sm"
                                                        aria-label={t(
                                                            'settings.sidebar.moveModuleDown',
                                                            { module: label },
                                                        )}
                                                        aria-disabled={
                                                            index ===
                                                            modules.length - 1
                                                        }
                                                        className="aria-disabled:cursor-default aria-disabled:opacity-50"
                                                        onClick={() => {
                                                            if (
                                                                index <
                                                                modules.length -
                                                                    1
                                                            ) {
                                                                moveModule(
                                                                    index,
                                                                    1,
                                                                );
                                                            }
                                                        }}
                                                    >
                                                        <ArrowDown
                                                            aria-hidden
                                                        />
                                                    </Button>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                                <FieldError id="sidebar-modules-error">
                                    {errors.sidebar_modules}
                                </FieldError>
                            </Field>
                            <SettingsFormActions
                                processing={processing}
                                recentlySuccessful={recentlySuccessful}
                                data-test="sidebar-save"
                            />
                        </>
                    )}
                </Form>
            </SettingsLayout>
        </AppLayout>
    );
}
