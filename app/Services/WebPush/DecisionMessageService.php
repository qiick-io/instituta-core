<?php

declare(strict_types=1);

namespace App\Services\WebPush;

use App\Enums\ReviewDecisionEnum;
use App\Models\ReviewDecisionSet;

/** Writes what a locked phone may show about a decision set: numbers and the reference, never a title, name or note. */
final class DecisionMessageService
{
    /** @return array{title: string, body: string, id: string} */
    public function for(ReviewDecisionSet $set, string $locale): array
    {
        $counts = $set->entries()->reorder()->toBase()->selectRaw('decision, count(*) as total')->groupBy('decision')->pluck('total', 'decision');
        $parts = [];
        foreach (ReviewDecisionEnum::cases() as $decision) {
            $count = (int) $counts->get($decision->value);
            if ($count > 0) {
                $parts[] = match ($decision) {
                    ReviewDecisionEnum::Approve => __('approve :count', ['count' => $count], $locale),
                    ReviewDecisionEnum::Reject => __('reject :count', ['count' => $count], $locale),
                    ReviewDecisionEnum::Dismiss => __('dismiss :count', ['count' => $count], $locale),
                    ReviewDecisionEnum::Archive => __('archive :count', ['count' => $count], $locale),
                    ReviewDecisionEnum::AnswerOnly => __('reply to :count', ['count' => $count], $locale),
                    ReviewDecisionEnum::LinkedPr => __('link pull requests for :count', ['count' => $count], $locale),
                };
            }
        }

        return [
            'title' => trans_choice(':count decision waits for you|:count decisions wait for you', $set->entries_count, ['count' => $set->entries_count], $locale),
            'body' => ucfirst(implode(', ', $parts)).'. '.__('Reference :reference.', ['reference' => $set->reference()], $locale),
            'id' => $set->id,
        ];
    }
}
