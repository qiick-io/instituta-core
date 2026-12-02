<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Ai\Storage\OrganisationScopedConversationStore;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;

/**
 * The assistant history of a person for the personal-data export (fleet F37, GDPR Art. 15 and
 * Art. 20): the read-only twin of the conversation erasure in DeleteUserAction, in the store shape
 * the export orchestrator assembles (one `{basis, rows}` per table).
 *
 * Every organisation is included: the perimeter limits what the assistant shows in a session, not
 * what the person may know about themselves. What the person typed is `provided` (portable), the
 * assistant's replies and the conversation records are `observed`. Tool steps and provider
 * metadata are left out: they hold brain content, not data about the person.
 *
 * @phpstan-type ExportRow array<string, scalar|null>
 * @phpstan-type ExportStore array{basis: 'provided'|'observed', rows: list<ExportRow>}
 */
final class AiConversationExportService
{
    private const string PROVIDED = 'provided';

    private const string OBSERVED = 'observed';

    /**
     * @return array{agent_conversations: ExportStore, agent_conversation_messages: ExportStore}
     */
    public function export(User $user): array
    {
        $table = (new Conversation)->getTable();
        $conversations = Conversation::query()
            ->leftJoin(OrganisationScopedConversationStore::CONTEXTS_TABLE.' as contexts', 'contexts.conversation_id', '=', $table.'.id')
            ->where($table.'.participant_type', $user->getMorphClass())
            ->where($table.'.participant_id', $user->getKey())
            ->orderBy($table.'.created_at')
            ->orderBy($table.'.id')
            ->get([$table.'.id', $table.'.title', $table.'.created_at', $table.'.updated_at', 'contexts.organisation_id']);

        $messages = ConversationMessage::query()
            ->whereIn('conversation_id', $conversations->pluck('id'))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['conversation_id', 'role', 'content', 'created_at']);

        return [
            'agent_conversations' => [
                'basis' => self::OBSERVED,
                'rows' => array_values($conversations->map(fn (Conversation $conversation): array => [
                    'id' => (string) $conversation->getKey(),
                    'organisation_id' => $this->nullableString($conversation->getAttribute('organisation_id')),
                    'title' => $this->nullableString($conversation->getAttribute('title')),
                    'created_at' => $this->instant($conversation->getAttribute('created_at')),
                    'updated_at' => $this->instant($conversation->getAttribute('updated_at')),
                ])->all()),
            ],
            'agent_conversation_messages' => [
                'basis' => self::OBSERVED,
                'rows' => array_values($messages->map(fn (ConversationMessage $message): array => [
                    'basis' => $message->getAttribute('role') === 'user' ? self::PROVIDED : self::OBSERVED,
                    'conversation_id' => (string) $message->getAttribute('conversation_id'),
                    'role' => (string) $message->getAttribute('role'),
                    'content' => (string) $message->getAttribute('content'),
                    'created_at' => $this->instant($message->getAttribute('created_at')),
                ])->all()),
            ],
        ];
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /** Stored timestamps are UTC (the app timezone); RFC 3339 UTC out. */
    private function instant(mixed $value): ?string
    {
        return $value instanceof DateTimeInterface ? Carbon::instance($value)->utc()->toRfc3339String() : null;
    }
}
