import { Head } from '@inertiajs/react';
import { Plus, Sparkles } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { AiChatMessages, AiChatStatus } from '@/components/ai/ai-chat-messages';
import { ChatComposer, ChatThread } from '@/components/layout/chat-layout';
import { PageLayout } from '@/components/layout/page-layout';
import { Button } from '@/components/ui/button';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { useAiChat } from '@/hooks/use-ai-chat';
import AppLayout from '@/layouts/app-layout';
import type { AiStatus } from '@/lib/ai-chat';
import { index as assistantIndex } from '@/routes/ai';

type Props = {
    status: AiStatus;
};

/**
 * The Assistant page (#203), after app-ui `docs/chat-and-assistant.md`: the thread and the
 * composer, "New chat" in the header to clear them. Each question is answered on its own; the
 * questions and answers of this page view stay in the browser and are never stored or sent back.
 * Without a configured provider, or while the switch is off, it says how to turn it on.
 */
export default function AssistantPage({ status }: Props) {
    const { t } = useTranslation();
    const [draft, setDraft] = useState('');
    const chat = useAiChat();
    const isUsable = status.enabled && status.configured;

    const submit = (): void => {
        const prompt = draft;
        setDraft('');
        void chat.send(prompt);
    };

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('assistant.title'), href: assistantIndex() },
            ]}
            headerActions={
                isUsable ? (
                    <Button type="button" onClick={chat.clear}>
                        <Plus className="mr-1 size-4" />
                        {t('assistant.newChat')}
                    </Button>
                ) : undefined
            }
        >
            <Head title={t('assistant.title')} />
            <PageLayout className="flex min-h-0 flex-col">
                <ChatThread
                    composer={
                        <ChatComposer
                            value={draft}
                            onChange={setDraft}
                            onSubmit={submit}
                            label={t('assistant.composerLabel')}
                            sendLabel={t('assistant.send')}
                            placeholder={t('assistant.placeholder')}
                            disabled={!isUsable || chat.isStreaming}
                        />
                    }
                >
                    <AiChatStatus status={chat.turnStatus} />
                    {!isUsable ? (
                        <AssistantEmptyState
                            title={t('assistant.offTitle')}
                            description={t('assistant.offDescription')}
                        />
                    ) : chat.messages.length === 0 ? (
                        <AssistantEmptyState
                            title={t('assistant.emptyTitle')}
                            description={`${t(
                                status.online
                                    ? 'assistant.emptyDescription'
                                    : 'assistant.offlineDescription',
                            )} ${t('assistant.notStoredHint')}`}
                        />
                    ) : (
                        <AiChatMessages
                            messages={chat.messages}
                            isStreaming={chat.isStreaming}
                        />
                    )}
                </ChatThread>
            </PageLayout>
        </AppLayout>
    );
}

/**
 * The Assistant's empty and "off" states with the violet AI tile (app-ui
 * `docs/chat-and-assistant.md`: AI surfaces use the `ai` tokens, never the brand primary).
 */
function AssistantEmptyState({
    title,
    description,
}: {
    title: string;
    description: string;
}) {
    return (
        <Empty className="m-auto">
            <EmptyHeader>
                <EmptyMedia variant="icon" className="bg-ai/10 text-ai">
                    <Sparkles />
                </EmptyMedia>
                <EmptyTitle>{title}</EmptyTitle>
                <EmptyDescription>{description}</EmptyDescription>
            </EmptyHeader>
        </Empty>
    );
}
