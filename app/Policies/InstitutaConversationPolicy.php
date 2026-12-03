<?php

declare(strict_types=1);

namespace App\Policies;

use App\Brain\Data\PerimeterData;
use App\Models\User;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SessionPerimeterService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\AiConversations\Data\ConversationActorData;

/** Captures the verified browser perimeter for the deferred SSE callback. */
final class InstitutaConversationPolicy implements ConversationPolicyContract
{
    private ?Request $request = null;

    private ?ConversationActorData $initialActor = null;

    public function __construct(
        private readonly SessionPerimeterService $sessions,
        private readonly PerimeterScopeColumnsService $scopeColumns,
    ) {}

    public function enterFromRequest(Request $request, ?PerimeterData $perimeter = null): ?string
    {
        $this->request = $request;
        $this->initialActor = $this->resolve($request, $perimeter);

        return $this->initialActor?->organisationId;
    }

    public function actor(): ?ConversationActorData
    {
        if ($this->request === null || $this->initialActor === null) {
            return null;
        }

        $current = $this->resolve($this->request);

        // A revoked perimeter may fall back to another organisation in the session.
        return $current == $this->initialActor ? $current : null;
    }

    public function lockActor(ConversationActorData $actor): void
    {
        $user = User::query()->whereKey($actor->participantId)->where('is_active', true)->lockForUpdate()->first();

        if ($user === null || $this->actor() != $actor) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }
    }

    private function resolve(Request $request, ?PerimeterData $perimeter = null): ?ConversationActorData
    {
        $user = $request->user();
        $verified = AccessContext::current();

        if (! $user instanceof User || ($verified !== null && ($verified->kind !== ActorKindEnum::WebSession
            || ! $verified->user instanceof User || ! $user->is($verified->user)))
            || ! User::query()->useWritePdo()->whereKey($user->getKey())->where('is_active', true)->exists()) {
            return null;
        }

        $perimeter ??= $this->sessions->optionalPerimeter($request);
        $organisationId = $perimeter === null ? null : $this->scopeColumns->columnsFor($perimeter)[0];

        return $organisationId === null ? null : ConversationActorData::forParticipant($user, $organisationId);
    }
}
