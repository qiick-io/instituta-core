import { useForm, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { FormFooterActions } from '@/components/form-footer-actions';
import {
    Drawer,
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { UnsavedChangesGuard } from '@/components/unsaved-changes-guard';
import { useReturnFocus } from '@/hooks/use-return-focus';
import { STRING_LIMITS } from '@/lib/string-limits';
import { store as proposalsStore } from '@/routes/review/proposals';
import { MarkdownEditorField } from './markdown-editor-field';

const MAX_SLUG_LENGTH = 100;

/** A portable native path from the title; the store generates the note's stable ID. */
export function notePath(title: string): string {
    const slug = title
        .normalize('NFKD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .slice(0, MAX_SLUG_LENGTH)
        .replace(/^-+|-+$/g, '');

    return `notes/${slug || 'note'}.md`;
}

/**
 * **New note** in Sources (#343): Markdown with a preview, saved as a native create in the current
 * scope through the same proposal as every other surface, so the scope's publishing rule applies.
 */
export function NoteEditorDrawer({
    open,
    onClose,
    destination,
}: {
    open: boolean;
    onClose: () => void;
    destination: string;
}) {
    const { t } = useTranslation();
    const { onOpenAutoFocus, onCloseAutoFocus } = useReturnFocus();
    const form = useForm({ title: '', body: '' });
    // The scope this page shows: the server refuses the save if another tab switched it.
    const scopeId = usePage().props.instituta?.perimeter?.scope_id;
    // The server reports a refused path (a note with this title exists) under its own key.
    const errors: Partial<Record<string, string>> = form.errors;
    const error = errors.body ?? errors.path;

    return (
        <UnsavedChangesGuard
            isDirty={open && form.isDirty}
            onDiscard={() => form.reset()}
        >
            {(confirmLeave) => (
                <Drawer
                    direction="right"
                    open={open}
                    onOpenChange={(isOpen) =>
                        !isOpen && !form.processing && confirmLeave(onClose)
                    }
                >
                    <DrawerContent
                        onOpenAutoFocus={onOpenAutoFocus}
                        onCloseAutoFocus={onCloseAutoFocus}
                    >
                        <DrawerHeader>
                            <DrawerTitle>
                                {t('brain.editor.newNote')}
                            </DrawerTitle>
                            <DrawerDescription>
                                {t('brain.editor.newNoteDescription', {
                                    destination,
                                })}
                            </DrawerDescription>
                        </DrawerHeader>
                        <form
                            className="flex min-h-0 flex-1 flex-col overflow-hidden"
                            noValidate
                            onSubmit={(event) => {
                                event.preventDefault();
                                form.transform((data) => ({
                                    action: 'create',
                                    target: 'native',
                                    scope_id: scopeId,
                                    title: data.title.trim(),
                                    path: notePath(data.title),
                                    body: data.body,
                                }));
                                // A refused save keeps the text in the form, so nothing typed is lost.
                                form.post(proposalsStore.url(), {
                                    preserveScroll: true,
                                });
                            }}
                        >
                            <DrawerBody>
                                <FieldGroup className="gap-4">
                                    <Field
                                        data-invalid={
                                            form.errors.title ? true : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="note_title">
                                            {t('brain.propose.fieldTitle')} *
                                        </FieldLabel>
                                        <Input
                                            id="note_title"
                                            value={form.data.title}
                                            onChange={(event) =>
                                                form.setData(
                                                    'title',
                                                    event.target.value,
                                                )
                                            }
                                            required
                                            maxLength={STRING_LIMITS.NAME}
                                            aria-invalid={
                                                form.errors.title
                                                    ? true
                                                    : undefined
                                            }
                                            aria-describedby="note-title-error"
                                        />
                                        <FieldError id="note-title-error">
                                            {form.errors.title}
                                        </FieldError>
                                    </Field>
                                    <Field
                                        data-invalid={error ? true : undefined}
                                    >
                                        <FieldLabel htmlFor="note_body">
                                            {t('brain.propose.fieldMarkdown')} *
                                        </FieldLabel>
                                        <MarkdownEditorField
                                            id="note_body"
                                            value={form.data.body}
                                            onChange={(value) =>
                                                form.setData('body', value)
                                            }
                                            isInvalid={Boolean(error)}
                                            describedBy="note-body-hint note-body-error"
                                        />
                                        <FieldDescription id="note-body-hint">
                                            {t('brain.editor.evidenceOnly')}
                                        </FieldDescription>
                                        <FieldError id="note-body-error">
                                            {error}
                                        </FieldError>
                                    </Field>
                                </FieldGroup>
                            </DrawerBody>
                            <DrawerFooter>
                                <FormFooterActions
                                    primaryLabel={t('brain.editor.save')}
                                    isProcessing={form.processing}
                                    onCancel={() => confirmLeave(onClose)}
                                />
                            </DrawerFooter>
                        </form>
                    </DrawerContent>
                </Drawer>
            )}
        </UnsavedChangesGuard>
    );
}
