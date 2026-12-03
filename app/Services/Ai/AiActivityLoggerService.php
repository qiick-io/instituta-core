<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Models\User;

/**
 * Activity rows for the assistant (log name `ai`), copied from externa-core's AiActivityLogger.
 *
 * The daily prompt cap counts these events. Conversation content stays in the conversation store.
 */
final class AiActivityLoggerService
{
    /**
     * @param  array<string, mixed>  $extra  e.g. `surface` and token `usage` for drafts, which keep no conversation
     */
    public function prompt(User $user, ?string $organisationId, ?string $publicId = null, array $extra = []): void
    {
        activity('ai')
            ->causedBy($user)
            ->event('ai_prompt')
            ->withProperties([
                'organisation_id' => $organisationId,
                'public_id' => $publicId,
                ...$extra,
            ])
            ->log('ai_prompt');
    }

    public function response(User $user, ?string $organisationId, ?string $publicId, ?string $provider, ?string $model): void
    {
        activity('ai')
            ->causedBy($user)
            ->event('ai_response')
            ->withProperties([
                'organisation_id' => $organisationId,
                'public_id' => $publicId,
                'provider' => $provider,
                'model' => $model,
            ])
            ->log('ai_response');
    }
}
