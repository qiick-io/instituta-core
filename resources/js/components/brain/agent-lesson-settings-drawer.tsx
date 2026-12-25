import { Form } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import AgentLessonSettingsController from '@/actions/App/Http/Controllers/Settings/AgentLessonSettingsController';
import {
    AgentLessonFields,
    useAgentLessonForm,
    type AgentLessonSettings,
} from '@/components/brain/agent-lesson-fields';
import { Button } from '@/components/ui/button';
import {
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';

/** The lesson settings of one product, opened from its row without leaving the list. */
export function AgentLessonSettingsDrawer({
    lessons,
    onCancel,
    onSuccess,
}: {
    lessons: AgentLessonSettings;
    onCancel: () => void;
    onSuccess: () => void;
}) {
    const { t } = useTranslation();
    const { values, setValues } = useAgentLessonForm(lessons);

    return (
        <DrawerContent data-test="agent-lesson-settings-drawer">
            <DrawerHeader>
                <DrawerTitle>
                    {t('settings.agentLessons.title', {
                        product: lessons.scope.name,
                    })}
                </DrawerTitle>
                <DrawerDescription>
                    {t('settings.agentLessons.description')}
                </DrawerDescription>
            </DrawerHeader>
            <Form
                {...AgentLessonSettingsController.update.form(lessons.scope.id)}
                transform={(data) => ({ ...data, ...values })}
                options={{ preserveScroll: true, preserveState: true }}
                className="flex min-h-0 flex-1 flex-col overflow-hidden"
                noValidate
                onSuccess={onSuccess}
            >
                {({ errors, processing, clearErrors }) => (
                    <>
                        <DrawerBody>
                            <AgentLessonFields
                                lessons={lessons}
                                values={values}
                                setValues={setValues}
                                errors={errors}
                                clearErrors={clearErrors}
                            />
                        </DrawerBody>
                        <DrawerFooter className="flex flex-row justify-end gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={onCancel}
                            >
                                {t('common.cancel')}
                            </Button>
                            <Button type="submit" disabled={processing}>
                                {t('common.save')}
                            </Button>
                        </DrawerFooter>
                    </>
                )}
            </Form>
        </DrawerContent>
    );
}
