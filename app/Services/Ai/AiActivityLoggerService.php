<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Models\User;

/**
 * Activity rows for the assistant (log name `ai`), copied from externa-core's AiActivityLogger.
 *
 * The daily prompt cap counts the prompts and the token budget the usage on the responses. The
 * question and the answer are never stored: each question stands alone.
 */
final class AiActivityLoggerService
{
    /**
     * @param  array<string, mixed>  $extra  e.g. `surface`
     */
    public function prompt(User $user, ?string $organisationId, array $extra = []): void
    {
        activity('ai')
            ->causedBy($user)
            ->event('ai_prompt')
            ->withProperties([
                'organisation_id' => $organisationId,
                ...$extra,
            ])
            ->log('ai_prompt');
    }

    /**
     * @param  array{input: int, output: int}  $usage  Token counts. The audit log redacts keys that name tokens, so the keys do not.
     */
    public function response(User $user, ?string $organisationId, ?string $provider, ?string $model, array $usage): void
    {
        activity('ai')
            ->causedBy($user)
            ->event('ai_response')
            ->withProperties([
                'organisation_id' => $organisationId,
                'provider' => $provider,
                'model' => $model,
                'usage' => $usage,
            ])
            ->log('ai_response');
    }
}
