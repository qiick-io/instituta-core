<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Models\User;
use Carbon\CarbonInterface;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Qiick\AiConversations\Services\ConversationAccessService;
use Qiick\AiConversations\Services\ConversationLifecycleService;

/**
 * The signed-in user's assistant conversations (#203). A conversation is only ever found for
 * its own participant inside the organisation in scope (#439), so another user's id, or the
 * user's own conversation from another organisation, answers "not found"; so does one without
 * a context row, and every conversation while no organisation is in scope.
 */
final class AiConversationService
{
    private const int LIST_LIMIT = 50;

    public function __construct(
        private readonly ConversationAccessService $access,
        private readonly ConversationLifecycleService $lifecycle,
    ) {}

    public function findOwned(User $user, string $conversationId): ?Conversation
    {
        return $this->access->find($user, $conversationId);
    }

    /**
     * Newest first.
     *
     * @return list<array{id: string, title: string|null, updated_at: string|null}>
     */
    public function listFor(User $user): array
    {
        $conversations = $this->access->visibleTo($user)
            ->orderByDesc('updated_at')
            ->limit(self::LIST_LIMIT)
            ->get();

        $rows = [];
        foreach ($conversations as $conversation) {
            $rows[] = [
                'id' => (string) $conversation->getKey(),
                'title' => $this->titleOf($conversation),
                'updated_at' => $this->isoDate($conversation->getAttribute('updated_at')),
            ];
        }

        return $rows;
    }

    public function titleOf(Conversation $conversation): ?string
    {
        $title = $conversation->getAttribute('title');

        return is_string($title) && $title !== '' ? $title : null;
    }

    /**
     * The messages of a conversation in order, with the tool steps the UI turns into answer parts.
     *
     * @return list<array{id: string, role: string, content: string, steps: mixed, usage: mixed, created_at: string|null}>
     */
    public function messagesOf(User $user, Conversation $conversation): array
    {
        $messages = ConversationMessage::query()
            ->useWritePdo()
            ->whereIn('conversation_id', $this->access->visibleTo($user)->whereKey($conversation->getKey())->select('id'))
            ->where('participant_id', $user->getKey())
            ->where('participant_type', $user->getMorphClass())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($messages as $message) {
            $rows[] = [
                'id' => (string) $message->getKey(),
                'role' => (string) $message->getAttribute('role'),
                'content' => (string) $message->getAttribute('content'),
                'steps' => $message->getAttribute('steps'),
                'usage' => $message->getAttribute('usage'),
                'created_at' => $this->isoDate($message->getAttribute('created_at')),
            ];
        }

        return $rows;
    }

    public function delete(User $user, string $conversationId): void
    {
        $this->lifecycle->deleteSelected($user, [$conversationId]);
    }

    private function isoDate(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? $value->toIso8601String() : null;
    }
}
