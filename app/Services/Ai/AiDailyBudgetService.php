<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Models\Activity;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Per-user daily AI budget (#203): the prompt cap (`ai.daily_prompt_limit`) and the token budget
 * (`ai.daily_token_budget`), both 0 = off. Copied from externa-core's AiDailyBudgetService.
 *
 * "Today" starts at midnight in the app timezone. Prompts are today's `ai_prompt` activity rows
 * (chat). Tokens are the input + output tokens recorded on today's `ai_response` rows.
 */
final class AiDailyBudgetService
{
    public const string SURFACE_CHAT = 'chat';

    public function promptLimit(): int
    {
        return max(0, (int) config('ai.daily_prompt_limit', 0));
    }

    public function tokenBudget(): int
    {
        return max(0, (int) config('ai.daily_token_budget', 0));
    }

    /**
     * Why the user cannot send another prompt today, or null while within budget.
     */
    public function exhaustedMessage(User $user): ?string
    {
        $promptLimit = $this->promptLimit();
        if ($promptLimit > 0 && $this->promptsUsedToday($user) >= $promptLimit) {
            return __('Daily AI prompt limit reached.');
        }

        $tokenBudget = $this->tokenBudget();
        if ($tokenBudget > 0 && $this->tokensUsedToday($user) >= $tokenBudget) {
            return __('Daily AI token budget reached.');
        }

        return null;
    }

    /**
     * Today's usage against the configured limits, or null when no limit is set.
     *
     * @return array{prompts_used: int, prompt_limit: int|null, tokens_used: int, token_budget: int|null}|null
     */
    public function usage(User $user): ?array
    {
        $promptLimit = $this->promptLimit();
        $tokenBudget = $this->tokenBudget();

        if ($promptLimit === 0 && $tokenBudget === 0) {
            return null;
        }

        return [
            'prompts_used' => $this->promptsUsedToday($user),
            'prompt_limit' => $promptLimit > 0 ? $promptLimit : null,
            'tokens_used' => $this->tokensUsedToday($user),
            'token_budget' => $tokenBudget > 0 ? $tokenBudget : null,
        ];
    }

    public function promptsUsedToday(User $user): int
    {
        return $this->todaysEvents($user, 'ai_prompt')->count();
    }

    public function tokensUsedToday(User $user): int
    {
        return (int) $this->todaysEvents($user, 'ai_response')
            ->get(['properties'])
            ->sum(function (Activity $response): int {
                $usage = $response->properties?->get('usage');

                return is_array($usage) ? $this->count($usage['input'] ?? 0) + $this->count($usage['output'] ?? 0) : 0;
            });
    }

    /**
     * @return Builder<Activity>
     */
    private function todaysEvents(User $user, string $event): Builder
    {
        return Activity::query()
            ->where('log_name', 'ai')
            ->where('event', $event)
            ->where('causer_type', $user->getMorphClass())
            ->where('causer_id', $user->id)
            ->where('created_at', '>=', now()->startOfDay());
    }

    private function count(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
