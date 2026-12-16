import { useForm } from '@inertiajs/react';
import { Sparkles } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import {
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { draftProposalMarkdown } from '@/lib/ai-chat';
import { STRING_LIMITS } from '@/lib/string-limits';
import { store as proposalsStore } from '@/routes/review/proposals';

/**
 * What the drawer proposes: a new item, a whole existing item, or one section of it. The base
 * hashes and revision ID pin the versions the person is reading so a stale edit is refused.
 */
export type ProposeChangeTarget =
    | {
          mode: 'create';
          area: string | null;
          /** Prefill from a gap report (#229): its summary as title and AI request. */
          title?: string;
          draftRequest?: string;
          /** The gap report this proposal answers; storing the proposal closes it. */
          gapReportId?: string;
      }
    | {
          mode: 'item';
          stableKey: string;
          path: string;
          area: string;
          title: string;
          baseContentHash: string;
          baseRevisionId?: string;
          sourceId?: string;
          markdown: string;
      }
    | {
          mode: 'section';
          stableKey: string;
          path: string;
          area: string;
          title: string;
          heading: string;
          sectionAnchor: string;
          baseSectionHash: string;
          baseRevisionId?: string;
          sourceId?: string;
          markdown: string;
      };

type ProposeChangeForm = {
    action: 'create' | 'update';
    title: string;
    stable_key: string;
    path: string;
    area: string;
    body: string;
    base_content_hash: string;
    base_revision_id: string;
    source_id: string;
    section_anchor: string;
    base_section_hash: string;
    /** '' keeps the current status (#219). */
    status: string;
    superseded_by: string;
    /** '' when the proposal answers no gap report (#229). */
    gap_report_id: string;
};

function initialForm(
    target: ProposeChangeTarget,
    defaultTitle: string,
): ProposeChangeForm {
    if (target.mode === 'create') {
        return {
            action: 'create',
            title: target.title ?? '',
            stable_key: '',
            path: target.area ? `${target.area}/` : '',
            area: target.area ?? '',
            body: '',
            base_content_hash: '',
            base_revision_id: '',
            source_id: '',
            section_anchor: '',
            base_section_hash: '',
            status: '',
            superseded_by: '',
            gap_report_id: target.gapReportId ?? '',
        };
    }

    return {
        action: 'update',
        title: defaultTitle,
        stable_key: target.stableKey,
        path: target.path,
        area: target.area,
        body: target.markdown,
        base_content_hash: target.mode === 'item' ? target.baseContentHash : '',
        base_revision_id: target.baseRevisionId ?? '',
        source_id: target.sourceId ?? '',
        section_anchor: target.mode === 'section' ? target.sectionAnchor : '',
        base_section_hash:
            target.mode === 'section' ? target.baseSectionHash : '',
        status: '',
        superseded_by: '',
        gap_report_id: '',
    };
}

/**
 * Drawer form to propose a change from the web UI through the same action as MCP and REST.
 */
export function ProposeChangeDrawer({
    target,
    open,
    onCancel,
}: {
    target: ProposeChangeTarget | null;
    open: boolean;
    onCancel: () => void;
}) {
    const { t } = useTranslation();
    const form = useForm<ProposeChangeForm>(
        initialForm({ mode: 'create', area: null }, ''),
    );
    const isCreate = target === null || target.mode === 'create';
    const { can } = useCan();
    const canDraftWithAi = can(PermissionEnum.CanUseAi);
    const [draftRequest, setDraftRequest] = useState('');
    const [draftError, setDraftError] = useState<string | null>(null);
    const [isDrafting, setIsDrafting] = useState(false);

    /** Fills the markdown with an AI draft (#203); the person still reviews and submits it. */
    const draftWithAi = (): void => {
        setIsDrafting(true);
        setDraftError(null);
        void draftProposalMarkdown(
            draftRequest,
            form.data.action === 'update' ? form.data.stable_key : null,
            form.data.section_anchor !== '' ? form.data.section_anchor : null,
        )
            .then((markdown) => form.setData('body', markdown))
            .catch((error: Error) => setDraftError(error.message))
            .finally(() => setIsDrafting(false));
    };

    useEffect(() => {
        if (!open || target === null) {
            return;
        }

        const defaultTitle =
            target.mode !== 'create' && target.baseRevisionId !== undefined
                ? target.title
                : target.mode === 'section'
                  ? t('brain.propose.defaultSectionTitle', {
                        heading: target.heading,
                        title: target.title,
                    })
                  : target.mode === 'item'
                    ? t('brain.propose.defaultItemTitle', {
                          title: target.title,
                      })
                    : '';
        const payload = initialForm(target, defaultTitle);
        form.setDefaults({ ...payload });
        form.setData(payload);
        form.clearErrors();
        setDraftRequest(
            target.mode === 'create' ? (target.draftRequest ?? '') : '',
        );
        setDraftError(null);
        // eslint-disable-next-line react-hooks/exhaustive-deps -- Inertia form identity is unstable
    }, [target, open]);

    const description =
        target?.mode === 'section'
            ? t('brain.propose.sectionDescription', {
                  heading: target.heading,
              })
            : target?.mode === 'item'
              ? t('brain.propose.itemDescription')
              : t('brain.propose.createDescription');

    return (
        <DrawerContent>
            <DrawerHeader>
                <DrawerTitle>
                    {isCreate
                        ? t('brain.propose.createTitle')
                        : t('brain.propose.editTitle')}
                </DrawerTitle>
                <DrawerDescription>{description}</DrawerDescription>
            </DrawerHeader>

            <form
                className="flex min-h-0 flex-1 flex-col overflow-hidden"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    // Metadata changes travel as `frontmatter` (#219).
                    form.transform((data) => {
                        const frontmatter: Record<string, string> = {};

                        if (data.status !== '') {
                            frontmatter.status = data.status;
                        }

                        if (data.superseded_by.trim() !== '') {
                            frontmatter.superseded_by =
                                data.superseded_by.trim();
                        }

                        return Object.keys(frontmatter).length > 0
                            ? { ...data, frontmatter }
                            : data;
                    });
                    form.post(proposalsStore.url(), { preserveScroll: true });
                }}
            >
                <DrawerBody>
                    <FieldGroup className="gap-4">
                        <Field
                            data-invalid={form.errors.title ? true : undefined}
                        >
                            <FieldLabel htmlFor="proposal_title">
                                {t('brain.propose.fieldTitle')} *
                            </FieldLabel>
                            <Input
                                id="proposal_title"
                                value={form.data.title}
                                onChange={(event) =>
                                    form.setData('title', event.target.value)
                                }
                                required
                                maxLength={STRING_LIMITS.NAME}
                                aria-invalid={
                                    form.errors.title ? true : undefined
                                }
                                aria-describedby={
                                    form.errors.title
                                        ? 'proposal-title-error'
                                        : undefined
                                }
                            />
                            <FieldError id="proposal-title-error">
                                {form.errors.title}
                            </FieldError>
                        </Field>

                        {isCreate ? (
                            <>
                                <Field
                                    data-invalid={
                                        form.errors.path ? true : undefined
                                    }
                                >
                                    <FieldLabel htmlFor="proposal_path">
                                        {t('brain.propose.fieldPath')} *
                                    </FieldLabel>
                                    <Input
                                        id="proposal_path"
                                        value={form.data.path}
                                        onChange={(event) =>
                                            form.setData(
                                                'path',
                                                event.target.value,
                                            )
                                        }
                                        required
                                        className="font-mono text-sm"
                                        placeholder={t(
                                            'brain.propose.fieldPathPlaceholder',
                                        )}
                                        aria-invalid={
                                            form.errors.path ? true : undefined
                                        }
                                        aria-describedby="proposal-path-hint proposal-path-error"
                                    />
                                    <FieldDescription id="proposal-path-hint">
                                        {t('brain.propose.pathHint')}
                                    </FieldDescription>
                                    <FieldError id="proposal-path-error">
                                        {form.errors.path}
                                    </FieldError>
                                </Field>

                                <Field
                                    data-invalid={
                                        form.errors.stable_key
                                            ? true
                                            : undefined
                                    }
                                >
                                    <FieldLabel htmlFor="proposal_stable_key">
                                        {t('brain.propose.fieldStableKey')} *
                                    </FieldLabel>
                                    <Input
                                        id="proposal_stable_key"
                                        value={form.data.stable_key}
                                        onChange={(event) =>
                                            form.setData(
                                                'stable_key',
                                                event.target.value,
                                            )
                                        }
                                        required
                                        className="font-mono text-sm"
                                        placeholder={t(
                                            'brain.propose.fieldStableKeyPlaceholder',
                                        )}
                                        aria-invalid={
                                            form.errors.stable_key
                                                ? true
                                                : undefined
                                        }
                                        aria-describedby="proposal-stable-key-error"
                                    />
                                    <FieldError id="proposal-stable-key-error">
                                        {form.errors.stable_key}
                                    </FieldError>
                                </Field>
                            </>
                        ) : (
                            <p className="font-mono text-xs text-muted-foreground">
                                {form.data.path}
                                {form.data.section_anchor
                                    ? ` #${form.data.section_anchor}`
                                    : ''}
                            </p>
                        )}

                        {target?.mode === 'item' ? (
                            <div className="grid gap-4 sm:grid-cols-2">
                                <Field
                                    data-invalid={Boolean(form.errors.status)}
                                >
                                    <FieldLabel htmlFor="proposal_status">
                                        {t('brain.propose.fieldStatus')}
                                    </FieldLabel>
                                    <Select
                                        name="status"
                                        value={form.data.status || 'none'}
                                        onValueChange={(value) =>
                                            form.setData(
                                                'status',
                                                value === 'none' ? '' : value,
                                            )
                                        }
                                    >
                                        <SelectTrigger
                                            id="proposal_status"
                                            aria-invalid={Boolean(
                                                form.errors.status,
                                            )}
                                            aria-describedby={
                                                form.errors.status
                                                    ? 'proposal-status-error'
                                                    : undefined
                                            }
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="none">
                                                {t(
                                                    'brain.propose.statusUnchanged',
                                                )}
                                            </SelectItem>
                                            {(
                                                [
                                                    'active',
                                                    'draft',
                                                    'deprecated',
                                                    'superseded',
                                                ] as const
                                            ).map((status) => (
                                                <SelectItem
                                                    key={status}
                                                    value={status}
                                                >
                                                    {t(
                                                        `brain.itemStatus.${status}`,
                                                    )}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <FieldError id="proposal-status-error">
                                        {form.errors.status}
                                    </FieldError>
                                </Field>
                                <Field>
                                    <FieldLabel htmlFor="proposal_superseded_by">
                                        {t('brain.propose.fieldSupersededBy')}
                                    </FieldLabel>
                                    <Input
                                        id="proposal_superseded_by"
                                        value={form.data.superseded_by}
                                        onChange={(event) =>
                                            form.setData(
                                                'superseded_by',
                                                event.target.value,
                                            )
                                        }
                                        className="font-mono text-sm"
                                        aria-describedby="proposal-superseded-by-hint"
                                    />
                                    <FieldDescription id="proposal-superseded-by-hint">
                                        {t('brain.propose.supersededByHint')}
                                    </FieldDescription>
                                </Field>
                            </div>
                        ) : null}

                        {canDraftWithAi ? (
                            <Field
                                data-invalid={draftError ? true : undefined}
                                className="rounded-lg border border-ai-border bg-ai-bg p-3"
                            >
                                <FieldLabel htmlFor="proposal_ai_request">
                                    <Sparkles className="size-4 text-ai-text" />
                                    {t('brain.propose.aiLabel')}
                                </FieldLabel>
                                <div className="flex gap-2">
                                    <Input
                                        id="proposal_ai_request"
                                        value={draftRequest}
                                        onChange={(event) =>
                                            setDraftRequest(event.target.value)
                                        }
                                        placeholder={t(
                                            'brain.propose.aiPlaceholder',
                                        )}
                                        aria-describedby="proposal-ai-hint proposal-ai-error"
                                    />
                                    <Button
                                        type="button"
                                        variant="primary-outline"
                                        disabled={
                                            isDrafting ||
                                            draftRequest.trim() === ''
                                        }
                                        onClick={draftWithAi}
                                    >
                                        <Sparkles aria-hidden="true" />
                                        {isDrafting
                                            ? t('brain.propose.aiDrafting')
                                            : t('brain.propose.aiDraft')}
                                    </Button>
                                </div>
                                <FieldDescription id="proposal-ai-hint">
                                    {t('brain.propose.aiHint')}
                                </FieldDescription>
                                <FieldError id="proposal-ai-error">
                                    {draftError}
                                </FieldError>
                            </Field>
                        ) : null}

                        <Field
                            data-invalid={form.errors.body ? true : undefined}
                        >
                            <FieldLabel htmlFor="proposal_body">
                                {t('brain.propose.fieldMarkdown')} *
                            </FieldLabel>
                            <Textarea
                                id="proposal_body"
                                value={form.data.body}
                                onChange={(event) =>
                                    form.setData('body', event.target.value)
                                }
                                required
                                rows={16}
                                className="font-mono text-sm"
                                aria-invalid={
                                    form.errors.body ? true : undefined
                                }
                                aria-describedby="proposal-body-hint proposal-body-error"
                            />
                            <FieldDescription id="proposal-body-hint">
                                {t('brain.propose.markdownHint')}
                            </FieldDescription>
                            <FieldError id="proposal-body-error">
                                {form.errors.body}
                            </FieldError>
                        </Field>
                    </FieldGroup>
                </DrawerBody>

                <DrawerFooter className="flex flex-row justify-end gap-2">
                    <Button type="button" variant="outline" onClick={onCancel}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" disabled={form.processing}>
                        {t('brain.propose.submit')}
                    </Button>
                </DrawerFooter>
            </form>
        </DrawerContent>
    );
}
