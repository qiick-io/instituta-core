<?php

declare(strict_types=1);

namespace App\Data;

use Carbon\CarbonImmutable;

/** The last whole UTC days up to today, and the same number of days before them. */
final readonly class StatsPeriodData
{
    public const int DEFAULT_LENGTH = 14;

    public const array LENGTHS = [7, 14, 30, 90];

    public string $from;

    public string $to;

    public string $previousFrom;

    public string $previousTo;

    public function __construct(public int $length = self::DEFAULT_LENGTH)
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $this->to = $today->toDateString();
        $this->from = $today->subDays($length - 1)->toDateString();
        $this->previousTo = $today->subDays($length)->toDateString();
        $this->previousFrom = $today->subDays(2 * $length - 1)->toDateString();
    }

    /** Whether measuring had started when the previous period began, so the two can be compared. */
    public function isComparable(?string $measuredSince): bool
    {
        return $measuredSince !== null && $measuredSince <= $this->previousFrom;
    }

    /** @return list<string> Oldest first. */
    public function days(): array
    {
        $start = CarbonImmutable::parse($this->from, 'UTC');

        return array_map(static fn (int $offset): string => $start->addDays($offset)->toDateString(), range(0, $this->length - 1));
    }
}
