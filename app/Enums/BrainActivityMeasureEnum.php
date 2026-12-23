<?php

declare(strict_types=1);

namespace App\Enums;

/** One way to count the use of a section. Measures are never added into a score. */
enum BrainActivityMeasureEnum: string
{
    /** Returned with its text by a context or read call. */
    case Served = 'served';
    case Context = 'context';
    case Search = 'search';
    case Read = 'read';
    case Lessons = 'lessons';

    /** @return literal-string The hits of one `brain_item_days` row. */
    public function column(): string
    {
        return match ($this) {
            self::Served => 'context_hits + read_hits',
            self::Context => 'context_hits',
            self::Search => 'search_hits',
            self::Read => 'read_hits',
            self::Lessons => 'lesson_deliveries',
        };
    }

    /** @return literal-string Hits recorded since the same day as this measure. */
    public function recordedWith(): string
    {
        return $this === self::Lessons ? 'lesson_deliveries' : 'context_hits + search_hits + read_hits';
    }
}
