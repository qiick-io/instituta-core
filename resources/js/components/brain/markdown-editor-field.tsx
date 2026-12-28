import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { BrainMarkdown } from '@/components/brain/brain-markdown';
import { Spinner } from '@/components/ui/spinner';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { csrfHeaders } from '@/lib/identity-confirmation';
import { preview as previewRoute } from '@/routes/review/proposals';

/** The server renders the preview with the reading view's safe renderer, so it matches the saved note. */
async function renderPreview(body: string): Promise<string> {
    const response = await fetch(previewRoute.url(), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...csrfHeaders(),
        },
        body: JSON.stringify({ body }),
    });

    if (!response.ok) {
        throw new Error(String(response.status));
    }

    return ((await response.json()) as { html: string }).html;
}

/**
 * Markdown textarea with a Preview tab (#343). Markdown stays the stored format; the preview is
 * only a view, so switching back keeps every character the person wrote.
 */
export function MarkdownEditorField({
    id,
    value,
    onChange,
    rows = 16,
    describedBy,
    isInvalid,
}: {
    id: string;
    value: string;
    onChange: (value: string) => void;
    rows?: number;
    describedBy?: string;
    isInvalid?: boolean;
}) {
    const { t } = useTranslation();
    const [html, setHtml] = useState<string | null>(null);
    const [isLoading, setIsLoading] = useState(false);
    const [hasFailed, setHasFailed] = useState(false);

    const showPreview = (): void => {
        setIsLoading(true);
        setHasFailed(false);
        renderPreview(value)
            .then(setHtml)
            .catch(() => setHasFailed(true))
            .finally(() => setIsLoading(false));
    };

    return (
        <Tabs
            defaultValue="write"
            onValueChange={(tab) => tab === 'preview' && showPreview()}
        >
            <TabsList variant="line" aria-label={t('brain.editor.modes')}>
                <TabsTrigger value="write">
                    {t('brain.editor.write')}
                </TabsTrigger>
                <TabsTrigger value="preview">
                    {t('brain.editor.preview')}
                </TabsTrigger>
            </TabsList>
            <TabsContent value="write">
                <Textarea
                    id={id}
                    value={value}
                    onChange={(event) => onChange(event.target.value)}
                    required
                    rows={rows}
                    className="font-mono text-sm"
                    aria-invalid={isInvalid ? true : undefined}
                    aria-describedby={describedBy}
                />
            </TabsContent>
            <TabsContent
                value="preview"
                className="min-h-40 rounded-md border p-3"
                aria-busy={isLoading}
            >
                {isLoading ? (
                    <Spinner aria-label={t('brain.editor.previewLoading')} />
                ) : hasFailed ? (
                    <p role="alert" className="text-sm text-destructive">
                        {t('brain.editor.previewFailed')}
                    </p>
                ) : html ? (
                    <BrainMarkdown html={html} />
                ) : (
                    <p className="text-sm text-muted-foreground">
                        {t('brain.editor.previewEmpty')}
                    </p>
                )}
            </TabsContent>
        </Tabs>
    );
}
