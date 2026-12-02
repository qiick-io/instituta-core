<?php

declare(strict_types=1);

namespace App\Ai\Storage;

use App\Services\Ai\AiConversationScopeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Connection;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Contracts\PaginatesConversations;
use Laravel\Ai\Contracts\ResolvesPendingApprovals;
use Laravel\Ai\Contracts\VerifiesConversationOwnership;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Storage\DatabaseConversationStore;
use Throwable;

/**
 * Decorates the AI SDK's conversation store so the SDK tables, which know only the participant,
 * follow the organisation perimeter (#439).
 *
 * A new conversation gets its `agent_conversation_contexts` row in the same transaction, naming
 * the organisation in scope ({@see AiConversationScopeService}). Every read and write afterwards
 * requires that row to name the organisation in scope, so a member of two organisations cannot
 * resume in one a conversation opened in the other, and a conversation without a row (or a request
 * without an organisation) is denied. The SDK stays unforked: only the binding is decorated.
 */
final class OrganisationScopedConversationStore implements ConversationStore, PaginatesConversations, ResolvesPendingApprovals, VerifiesConversationOwnership
{
    public const CONTEXTS_TABLE = 'agent_conversation_contexts';

    public function __construct(
        private readonly DatabaseConversationStore $store,
        private readonly Container $container,
    ) {}

    /**
     * The participant's latest conversation with the agent, among those of the organisation in scope.
     */
    public function latestConversationId(string $participantType, string|int $participantId, string $agent): ?string
    {
        $organisationId = $this->organisationId();

        if ($organisationId === null) {
            return null;
        }

        $messagesTable = (string) config('ai.conversations.tables.messages', 'agent_conversation_messages');
        $conversationId = $this->connection()->table($messagesTable)
            ->join(self::CONTEXTS_TABLE, self::CONTEXTS_TABLE.'.conversation_id', '=', $messagesTable.'.conversation_id')
            ->where(self::CONTEXTS_TABLE.'.organisation_id', $organisationId)
            ->where($messagesTable.'.participant_type', $participantType)
            ->where($messagesTable.'.participant_id', $participantId)
            ->where($messagesTable.'.agent', $agent)
            ->orderByDesc($messagesTable.'.id')
            ->value($messagesTable.'.conversation_id');

        return is_string($conversationId) ? $conversationId : null;
    }

    public function conversationBelongsTo(string $conversationId, ?string $participantType, string|int|null $participantId): bool
    {
        return $this->isInScope($conversationId) && $this->store->conversationBelongsTo($conversationId, $participantType, $participantId);
    }

    /**
     * @throws AuthorizationException When no organisation is in scope: an unattributed conversation is never created.
     */
    public function storeConversation(?string $participantType, string|int|null $participantId, string $title, ?string $id = null): string
    {
        $organisationId = $this->organisationId() ?? throw new AuthorizationException('No organisation in scope for the conversation.');

        return $this->connection()->transaction(function () use ($participantType, $participantId, $title, $id, $organisationId): string {
            $conversationId = $this->store->storeConversation($participantType, $participantId, $title, $id);
            $now = now()->utc();

            $this->connection()->table(self::CONTEXTS_TABLE)->insert([
                'public_id' => (string) Str::uuid7(),
                'conversation_id' => $conversationId,
                'organisation_id' => $organisationId,
                'schema_version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return $conversationId;
        });
    }

    public function storeUserMessage(string $conversationId, ?string $participantType, string|int|null $participantId, string $agent, UserMessage $message): string
    {
        $this->authorizeParticipant($conversationId, $participantType, $participantId);

        return $this->store->storeUserMessage($conversationId, $participantType, $participantId, $agent, $message);
    }

    public function storeAssistantMessage(string $conversationId, ?string $participantType, string|int|null $participantId, AgentPrompt $prompt, AgentResponse $response, ?Throwable $exception = null): ?string
    {
        $this->authorizeParticipant($conversationId, $participantType, $participantId);

        return $this->store->storeAssistantMessage($conversationId, $participantType, $participantId, $prompt, $response, $exception);
    }

    public function getLatestConversationMessages(string $conversationId, int $limit): Collection
    {
        $this->authorize($conversationId);

        return $this->store->getLatestConversationMessages($conversationId, $limit);
    }

    public function storeApprovalResults(string $conversationId, array $toolResults): void
    {
        $this->authorize($conversationId);

        $this->store->storeApprovalResults($conversationId, $toolResults);
    }

    public function paginateConversationMessages(string $conversationId, int $perPage = 15, string $cursorName = 'cursor', Cursor|string|null $cursor = null): CursorPaginator
    {
        $this->authorize($conversationId);

        return $this->store->paginateConversationMessages($conversationId, $perPage, $cursorName, $cursor);
    }

    public function pendingApprovalsFor(string $conversationId): array
    {
        $this->authorize($conversationId);

        return $this->store->pendingApprovalsFor($conversationId);
    }

    /**
     * @throws AuthorizationException When the conversation is outside the organisation in scope or has another owner.
     */
    private function authorizeParticipant(string $conversationId, ?string $participantType, string|int|null $participantId): void
    {
        $this->authorize($conversationId);

        if ($participantType !== null && ! $this->store->conversationBelongsTo($conversationId, $participantType, $participantId)) {
            throw new AuthorizationException('The conversation belongs to another participant.');
        }
    }

    /**
     * @throws AuthorizationException When the conversation is outside the organisation in scope.
     */
    private function authorize(string $conversationId): void
    {
        if (! $this->isInScope($conversationId)) {
            throw new AuthorizationException('The conversation is outside the organisation in scope.');
        }
    }

    private function isInScope(string $conversationId): bool
    {
        $organisationId = $this->organisationId();

        return $organisationId !== null && $this->connection()->table(self::CONTEXTS_TABLE)
            ->where('conversation_id', $conversationId)
            ->where('organisation_id', $organisationId)
            ->exists();
    }

    /**
     * Resolved on every call: the store is a singleton, the scope is per request.
     */
    private function organisationId(): ?string
    {
        return $this->container->make(AiConversationScopeService::class)->organisationId();
    }

    private function connection(): Connection
    {
        $connection = config('ai.conversations.connection');

        return DB::connection(is_string($connection) ? $connection : null);
    }
}
