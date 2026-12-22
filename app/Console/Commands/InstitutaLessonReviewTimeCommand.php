<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Reports reviewer minutes per approved lesson for a product. It has no breakdown by person. */
final class InstitutaLessonReviewTimeCommand extends Command
{
    private const int SECONDS_PER_MINUTE = 60;

    protected $signature = 'instituta:lesson-review-time {product : Product UUID}';

    protected $description = 'Compare reviewer minutes per approved lesson with the manual baseline of one product';

    public function handle(): int
    {
        $productId = $this->argument('product');
        if (! Str::isUuid($productId) || ! Product::query()->whereKey($productId)->exists()) {
            $this->error('Product not found.');

            return self::FAILURE;
        }

        $reviews = DB::table('agent_lesson_review_times')->where('product_id', $productId)->get();
        $isManual = static fn (\stdClass $review): bool => $review->draft_signal === null && ! $review->is_grouped;
        $manual = $reviews->filter($isManual);
        $assisted = $reviews->reject($isManual);
        $baseline = $this->medianMinutes($manual);
        $median = $this->medianMinutes($assisted);
        $this->table(['Drafts', 'Approved', 'Not timed', 'Median minutes per approved lesson', 'All review minutes per approved lesson'], [
            $this->summary('By hand, reviewed alone (baseline)', $manual, $baseline),
            $this->summary('From a signal or reviewed in a group', $assisted, $median),
        ]);
        $this->line($baseline === null || $median === null || $baseline <= 0.0
            ? 'No comparison yet: both rows need timed approvals.'
            : sprintf('Change against the baseline: %+.0f%%. The target is -30%% or lower. Check the sample sizes first.', ($median / $baseline - 1) * 100));

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, \stdClass>  $reviews
     * @return list<string|int>
     */
    private function summary(string $label, Collection $reviews, ?float $median): array
    {
        $approved = $reviews->where('is_approved', true);
        // Time spent rejecting drafts is part of the cost of the approved ones.
        $total = $approved->isEmpty() ? null : $reviews->sum('seconds') / self::SECONDS_PER_MINUTE / $approved->count();

        return [$label, $approved->count(), $reviews->whereNull('seconds')->count(), $this->format($median), $this->format($total)];
    }

    /** @param Collection<int, \stdClass> $reviews */
    private function medianMinutes(Collection $reviews): ?float
    {
        $median = $reviews->where('is_approved', true)->whereNotNull('seconds')->median('seconds');

        return $median === null ? null : $median / self::SECONDS_PER_MINUTE;
    }

    private function format(?float $minutes): string
    {
        return $minutes === null ? '-' : number_format($minutes, 1);
    }
}
