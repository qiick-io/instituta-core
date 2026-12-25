import { Form, Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import AgentLessonSettingsController from '@/actions/App/Http/Controllers/Settings/AgentLessonSettingsController';
import { Combobox } from '@/components/admin/combobox';
import {
    AgentLessonFields,
    useAgentLessonForm,
    type AgentLessonSettings,
} from '@/components/brain/agent-lesson-fields';
import {
    ScopeOptionLeading,
    scopeLeadingKind,
} from '@/components/brain/scope-option-leading';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import Heading from '@/components/heading';
import { SettingsFormActions } from '@/components/settings-form-actions';
import { Button } from '@/components/ui/button';
import { Field, FieldDescription, FieldLabel } from '@/components/ui/field';
import { UnsavedChangesGuard } from '@/components/unsaved-changes-guard';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editAgentLessons } from '@/routes/agent-lessons';
import { edit as editProfile } from '@/routes/profile';
import type { InstitutaScopeOption } from '@/types';

type Props = {
    options: InstitutaScopeOption[];
    lessons: AgentLessonSettings;
};

/** Chooses the product, or the defaults it follows, without touching the scope in the header. */
function LessonScopePicker({
    options,
    scopeId,
}: {
    options: InstitutaScopeOption[];
    scopeId: string;
}) {
    const { t } = useTranslation();

    return (
        <Field>
            <FieldLabel htmlFor="agent_lesson_scope">
                {t('settings.agentLessons.scope')}
            </FieldLabel>
            <Combobox
                id="agent_lesson_scope"
                value={scopeId}
                aria-describedby="agent_lesson_scope-hint"
                options={options.map((option) => ({
                    value: option.scope_id,
                    label:
                        option.scope_type === 'product'
                            ? option.label
                            : t(
                                  `settings.agentLessons.scopeDefaults.${option.scope_type}`,
                                  { name: option.label },
                              ),
                    leading: (
                        <ScopeOptionLeading
                            kind={scopeLeadingKind(option)}
                            scopeId={option.scope_id}
                            name={option.label}
                            logoUrl={option.logo_url}
                            testId="agent-lesson-scope-leading"
                        />
                    ),
                }))}
                onValueChange={(selectedId) => {
                    if (selectedId !== scopeId) {
                        router.visit(editAgentLessons.url(selectedId));
                    }
                }}
            />
            <FieldDescription id="agent_lesson_scope-hint">
                {t('settings.agentLessons.scopeHint')}
            </FieldDescription>
        </Field>
    );
}

/** Makes every client and product below follow these defaults, after a confirmation. */
function ApplyBelow({
    lessons,
    values,
}: {
    lessons: AgentLessonSettings;
    values: ReturnType<typeof useAgentLessonForm>['values'];
}) {
    const { t } = useTranslation();
    const [isOpen, setIsOpen] = useState(false);
    const [isApplying, setIsApplying] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const { overrideCount, scope } = lessons;
    const context =
        scope.type === 'organisation' ? 'applyOrganisation' : 'applyClient';

    const apply = () =>
        router.put(
            AgentLessonSettingsController.update.url(scope.id),
            { ...values, should_apply_below: true },
            {
                preserveScroll: true,
                onStart: () => setIsApplying(true),
                onSuccess: () => setIsOpen(false),
                onError: (errors) => setError(Object.values(errors)[0] ?? null),
                onFinish: () => setIsApplying(false),
            },
        );

    return (
        <div className="space-y-4">
            <Heading
                variant="small"
                title={t(`settings.agentLessons.${context}.title`)}
                description={
                    overrideCount === 0
                        ? t('settings.agentLessons.applyNone')
                        : t(`settings.agentLessons.${context}.count`, {
                              count: overrideCount,
                          })
                }
            />
            {overrideCount > 0 && (
                <Field className="items-start">
                    <Button
                        type="button"
                        variant="outline"
                        aria-describedby="agent_lesson_apply-hint"
                        data-test="agent-lesson-apply"
                        onClick={() => {
                            setError(null);
                            setIsOpen(true);
                        }}
                    >
                        {t(`settings.agentLessons.${context}.action`, {
                            name: scope.name,
                        })}
                    </Button>
                    <FieldDescription id="agent_lesson_apply-hint">
                        {t(`settings.agentLessons.${context}.hint`, {
                            count: overrideCount,
                        })}
                    </FieldDescription>
                </Field>
            )}
            <ConfirmDestructiveDialog
                open={isOpen}
                onOpenChange={setIsOpen}
                title={t(`settings.agentLessons.${context}.action`, {
                    name: scope.name,
                })}
                description={t(`settings.agentLessons.${context}.confirm`, {
                    count: overrideCount,
                    name: scope.name,
                })}
                confirmLabel={t('settings.agentLessons.applyConfirm')}
                confirming={isApplying}
                error={error}
                onConfirm={apply}
            />
        </div>
    );
}

function LessonSettingsForm({ lessons }: { lessons: AgentLessonSettings }) {
    const { t } = useTranslation();
    const { scope } = lessons;
    const { values, setValues, isDirty, reset } = useAgentLessonForm(lessons);

    return (
        <UnsavedChangesGuard isDirty={isDirty} onDiscard={reset}>
            {() => (
                <Form
                    {...AgentLessonSettingsController.update.form(scope.id)}
                    transform={(data) => ({ ...data, ...values })}
                    options={{ preserveScroll: true }}
                    className="space-y-12"
                    noValidate
                >
                    {({
                        errors,
                        processing,
                        recentlySuccessful,
                        clearErrors,
                    }) => (
                        <>
                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title={
                                        scope.type === 'product'
                                            ? t('settings.agentLessons.title', {
                                                  product: scope.name,
                                              })
                                            : t(
                                                  `settings.agentLessons.defaultsTitle.${scope.type}`,
                                                  { name: scope.name },
                                              )
                                    }
                                    description={t(
                                        'settings.agentLessons.description',
                                    )}
                                />
                                <AgentLessonFields
                                    lessons={lessons}
                                    values={values}
                                    setValues={setValues}
                                    errors={errors}
                                    clearErrors={clearErrors}
                                />
                            </div>

                            {scope.type !== 'product' && (
                                <ApplyBelow lessons={lessons} values={values} />
                            )}

                            <SettingsFormActions
                                processing={processing}
                                recentlySuccessful={recentlySuccessful}
                                data-test="agent-lesson-settings-save"
                            />
                        </>
                    )}
                </Form>
            )}
        </UnsavedChangesGuard>
    );
}

/**
 * Brain → Agent lessons: what agents may learn and propose in a product, and the defaults that
 * its client and organisation give it.
 */
export default function AgentLessonSettingsPage({ options, lessons }: Props) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.agent-lessons');

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settingsNavigation.title'), href: editProfile() },
                { title, href: editAgentLessons.url() },
            ]}
        >
            <SettingsLayout>
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <div className="space-y-12">
                    <LessonScopePicker
                        options={options}
                        scopeId={lessons.scope.id}
                    />
                    <LessonSettingsForm
                        key={lessons.scope.id}
                        lessons={lessons}
                    />
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
