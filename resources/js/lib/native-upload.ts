import { csrfHeaders } from '@/lib/identity-confirmation';
import { store as documentsStore } from '@/routes/review/proposals/documents';

/** Mirrors `UploadNativeDocumentAction`: the server checks again and has the last word. */
export const UPLOAD_LIMITS = {
    MAX_FILE_BYTES: 20 * 1024 * 1024,
    /** Every native document, uploaded or written, holds at most 64 KiB of Markdown. */
    MAX_TEXT_BYTES: 64 * 1024,
    MAX_FILES_PER_DROP: 10,
    EXTENSIONS: ['md', 'markdown', 'txt'],
    EXTRACT_WITH_AI: ['pdf', 'docx', 'doc', 'pptx', 'xlsx', 'odt', 'rtf'],
} as const;

export type UploadReason =
    | 'extract_with_ai'
    | 'unsupported_type'
    | 'too_large'
    | 'text_too_long'
    | 'unreadable'
    | 'already_waiting'
    | 'refused'
    | 'failed';

export type UploadResult =
    | { status: 'published' | 'in_review'; url: string; stable_key: string }
    | { status: 'rejected'; reason: UploadReason; message?: string };

/** The native item a file replaces, pinned to the version the person was reading. */
export type UploadReplacement = {
    stable_key: string;
    source_id: string;
    path: string;
    title: string;
    base_content_hash: string;
    base_revision_id: string;
};

function extensionOf(name: string): string {
    const dot = name.lastIndexOf('.');

    return dot === -1 ? '' : name.slice(dot + 1).toLowerCase();
}

/**
 * A reason known before sending, so a PDF or a file the server would refuse is not uploaded for
 * nothing. It also covers files larger than the web server accepts, which never reach Laravel.
 */
export async function precheckUpload(file: File): Promise<UploadReason | null> {
    const extension = extensionOf(file.name);

    if (
        (UPLOAD_LIMITS.EXTRACT_WITH_AI as readonly string[]).includes(extension)
    ) {
        return 'extract_with_ai';
    }

    if (!(UPLOAD_LIMITS.EXTENSIONS as readonly string[]).includes(extension)) {
        return 'unsupported_type';
    }

    if (file.size > UPLOAD_LIMITS.MAX_FILE_BYTES) {
        return 'too_large';
    }

    if (file.size <= UPLOAD_LIMITS.MAX_TEXT_BYTES) {
        return null;
    }

    // The server stores the text without a byte order mark and with Unix line ends.
    const text = (await file.text())
        .replace(/^\uFEFF/, '')
        .replace(/\r\n?/g, '\n')
        .trim();

    return new TextEncoder().encode(text).length > UPLOAD_LIMITS.MAX_TEXT_BYTES
        ? 'text_too_long'
        : null;
}

/** Sends one file. Any answer other than a saved file or a known refusal reads as `failed`. */
export async function uploadDocument(
    file: File,
    replacement?: UploadReplacement,
): Promise<UploadResult> {
    const body = new FormData();
    body.append('file', file);
    Object.entries(replacement ?? {}).forEach(([key, value]) =>
        body.append(key, value),
    );

    try {
        const response = await fetch(documentsStore.url(), {
            method: 'POST',
            body,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...csrfHeaders(),
            },
        });
        const result = (await response.json()) as Partial<UploadResult>;

        if (
            result.status === 'published' ||
            result.status === 'in_review' ||
            result.status === 'rejected'
        ) {
            return result as UploadResult;
        }
    } catch {
        // A network error, a time-out or a non-JSON answer falls through.
    }

    return { status: 'rejected', reason: response413Reason(file) };
}

/** The web server may refuse a large body before Laravel sees it. */
function response413Reason(file: File): UploadReason {
    return file.size > UPLOAD_LIMITS.MAX_FILE_BYTES ? 'too_large' : 'failed';
}
