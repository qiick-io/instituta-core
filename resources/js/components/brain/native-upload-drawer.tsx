import { Link, usePage } from '@inertiajs/react';
import { CircleAlert, CircleCheck, Clock, Upload } from 'lucide-react';
import { useId, useState } from 'react';
import type { DragEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import {
    Drawer,
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import { Spinner } from '@/components/ui/spinner';
import { useReturnFocus } from '@/hooks/use-return-focus';
import {
    precheckUpload,
    UPLOAD_LIMITS,
    uploadDocument,
    type UploadReason,
    type UploadReplacement,
} from '@/lib/native-upload';

/** Where a person learns to let their connected AI save the text of a PDF or Word file. */
export const EXTRACT_WITH_AI_DOCS_URL =
    'https://github.com/qiick-io/instituta-core/blob/develop/docs/working-with-your-agent.md#save-a-pdf-or-word-file';

type UploadEntry = {
    /** The request ID: kept for the life of the entry, so a retry is the same request to the server. */
    id: string;
    name: string;
    status: 'queued' | 'uploading' | 'published' | 'in_review' | 'rejected';
    reason?: UploadReason;
    message?: string;
    url?: string;
    /** What a retry resends unchanged: the file, the scope shown when it was added and the replacement base. */
    file: File;
    scopeId: string;
    replacement?: UploadReplacement;
};

/** Refusals where sending the same request again can succeed. */
const RETRYABLE: ReadonlyArray<UploadReason> = ['failed', 'in_progress'];

/**
 * Drop zone for Markdown and text files (#338). Each file is sent on its own and gets its own status;
 * the server keeps only the text, as Evidence only content in the scope's native store.
 */
export function NativeUploadDrawer({
    open,
    onClose,
    destination,
    replacement,
}: {
    open: boolean;
    onClose: () => void;
    /** The scope whose native store receives new files. */
    destination?: string;
    /** Replace one document instead of adding new ones. */
    replacement?: UploadReplacement;
}) {
    const { t } = useTranslation();
    // The scope this page shows: a switch in another tab makes the server refuse instead of moving the file.
    const scopeId = usePage().props.instituta?.perimeter?.scope_id ?? '';
    const inputId = useId();
    const [entries, setEntries] = useState<UploadEntry[]>([]);
    const [skipped, setSkipped] = useState(0);
    const [isDragging, setIsDragging] = useState(false);
    const { onOpenAutoFocus, onCloseAutoFocus } = useReturnFocus();
    const isUploading = entries.some(
        (entry) => entry.status === 'queued' || entry.status === 'uploading',
    );

    const update = (id: string, changes: Partial<UploadEntry>): void =>
        setEntries((current) =>
            current.map((entry) =>
                entry.id === id ? { ...entry, ...changes } : entry,
            ),
        );

    const send = async (entry: UploadEntry): Promise<void> => {
        update(entry.id, { status: 'uploading', reason: undefined });
        const result = await uploadDocument(
            entry.file,
            entry.id,
            entry.scopeId,
            entry.replacement,
        );
        update(
            entry.id,
            result.status === 'rejected'
                ? {
                      status: 'rejected',
                      reason: result.reason,
                      message: result.message,
                  }
                : { status: result.status, url: result.url },
        );
    };

    const add = async (files: File[]): Promise<void> => {
        const limit = replacement ? 1 : UPLOAD_LIMITS.MAX_FILES_PER_DROP;
        const accepted = files.slice(0, limit);
        setSkipped(files.length - accepted.length);
        const queued = accepted.map((file): UploadEntry => ({
            id: crypto.randomUUID(),
            name: file.name,
            status: 'queued',
            file,
            scopeId,
            replacement,
        }));
        setEntries((current) => [...queued, ...current]);

        // One at a time, so the rate limit and the publishing lock see a steady flow.
        for (const entry of queued) {
            const reason = await precheckUpload(entry.file);

            if (reason !== null) {
                update(entry.id, { status: 'rejected', reason });
                continue;
            }

            await send(entry);
        }
    };

    const drop = (event: DragEvent<HTMLLabelElement>): void => {
        event.preventDefault();
        setIsDragging(false);

        if (!isUploading) {
            void add(Array.from(event.dataTransfer.files));
        }
    };

    return (
        <Drawer
            direction="right"
            open={open}
            onOpenChange={(isOpen) => !isOpen && !isUploading && onClose()}
        >
            <DrawerContent
                onOpenAutoFocus={onOpenAutoFocus}
                onCloseAutoFocus={onCloseAutoFocus}
            >
                <DrawerHeader>
                    <DrawerTitle>
                        {t(
                            replacement
                                ? 'brain.upload.replaceTitle'
                                : 'brain.upload.title',
                        )}
                    </DrawerTitle>
                    <DrawerDescription>
                        {replacement
                            ? t('brain.upload.replaceDescription', {
                                  title: replacement.title,
                              })
                            : t('brain.upload.description', { destination })}
                    </DrawerDescription>
                </DrawerHeader>
                <DrawerBody className="grid content-start gap-4">
                    <label
                        htmlFor={inputId}
                        onDragOver={(event) => {
                            event.preventDefault();
                            setIsDragging(true);
                        }}
                        onDragLeave={() => setIsDragging(false)}
                        onDrop={drop}
                        data-dragging={isDragging ? true : undefined}
                        className="grid cursor-pointer justify-items-center gap-2 rounded-lg border border-dashed p-6 text-center text-sm focus-within:ring-2 focus-within:ring-ring data-dragging:border-primary data-dragging:bg-muted"
                    >
                        <Upload
                            aria-hidden="true"
                            className="size-6 text-muted-foreground"
                        />
                        <span className="font-medium">
                            {t('brain.upload.dropZone')}
                        </span>
                        <span className="text-muted-foreground">
                            {t('brain.upload.limits', {
                                count: replacement
                                    ? 1
                                    : UPLOAD_LIMITS.MAX_FILES_PER_DROP,
                            })}
                        </span>
                        <input
                            id={inputId}
                            type="file"
                            multiple={!replacement}
                            accept=".md,.markdown,.txt,text/markdown,text/plain"
                            className="sr-only"
                            disabled={isUploading}
                            onChange={(event) => {
                                void add(Array.from(event.target.files ?? []));
                                event.target.value = '';
                            }}
                        />
                    </label>
                    <p className="text-sm text-muted-foreground">
                        {t('brain.upload.evidenceOnly')}
                    </p>
                    {skipped > 0 ? (
                        <p role="status" className="text-sm text-warning">
                            {t('brain.upload.skipped', { count: skipped })}
                        </p>
                    ) : null}
                    {entries.length > 0 ? (
                        <ul
                            aria-label={t('brain.upload.statusList')}
                            aria-live="polite"
                            className="grid gap-2"
                        >
                            {entries.map((entry) => (
                                <UploadStatusRow
                                    key={entry.id}
                                    entry={entry}
                                    onRetry={
                                        !isUploading &&
                                        entry.reason &&
                                        RETRYABLE.includes(entry.reason)
                                            ? () => void send(entry)
                                            : undefined
                                    }
                                />
                            ))}
                        </ul>
                    ) : null}
                </DrawerBody>
                <DrawerFooter>
                    <div className="flex justify-end">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={isUploading}
                            onClick={onClose}
                        >
                            {t('brain.upload.done')}
                        </Button>
                    </div>
                </DrawerFooter>
            </DrawerContent>
        </Drawer>
    );
}

/** One file's state, with the next step: open it, review it, or why it was refused. */
function UploadStatusRow({
    entry,
    onRetry,
}: {
    entry: UploadEntry;
    onRetry?: () => void;
}) {
    const { t } = useTranslation();
    const isSaved =
        entry.status === 'published' || entry.status === 'in_review';

    return (
        <li className="grid gap-1 rounded-md border p-3 text-sm">
            <span className="flex items-center gap-2">
                {entry.status === 'uploading' ? (
                    <Spinner aria-hidden="true" />
                ) : entry.status === 'queued' ? (
                    <Clock aria-hidden="true" className="size-4" />
                ) : isSaved ? (
                    <CircleCheck
                        aria-hidden="true"
                        className="size-4 text-success"
                    />
                ) : (
                    <CircleAlert
                        aria-hidden="true"
                        className="size-4 text-destructive"
                    />
                )}
                <span className="min-w-0 flex-1 truncate font-medium">
                    {entry.name}
                </span>
                <span className="text-muted-foreground">
                    {t(`brain.upload.status.${entry.status}`)}
                </span>
            </span>
            {isSaved && entry.url ? (
                <Link href={entry.url} className="text-primary underline">
                    {t(
                        entry.status === 'published'
                            ? 'brain.upload.open'
                            : 'brain.upload.openReview',
                    )}
                </Link>
            ) : null}
            {entry.status === 'rejected' && entry.reason ? (
                <span className="text-muted-foreground">
                    {entry.reason === 'refused' && entry.message
                        ? entry.message
                        : t(`brain.upload.reasons.${entry.reason}`)}
                    {entry.reason === 'extract_with_ai' ? (
                        <>
                            {' '}
                            <a
                                href={EXTRACT_WITH_AI_DOCS_URL}
                                target="_blank"
                                rel="noreferrer"
                                className="text-primary underline"
                            >
                                {t('brain.upload.extractWithAiLink')}
                            </a>
                        </>
                    ) : null}
                </span>
            ) : null}
            {onRetry ? (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="justify-self-start"
                    onClick={onRetry}
                >
                    {t('brain.upload.retry')}
                </Button>
            ) : null}
        </li>
    );
}
