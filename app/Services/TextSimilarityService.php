<?php

declare(strict_types=1);

namespace App\Services;

use Normalizer;

/**
 * Compares short texts without a model, so the same texts always give the same answer. Gap grouping
 * (#753) and the rule import share it: both normalise the same way and use the same word overlap.
 */
final readonly class TextSimilarityService
{
    /** Share of distinct words two texts must have in common to count as similar. */
    public const float MIN_OVERLAP = 0.7;

    // shortcut: only the start of a long text is compared, raise this if long texts stop matching.
    private const int MAX_COMPARED_CHARACTERS = 1000;

    /** Unicode-folded, lowercase text with punctuation and spacing collapsed to single spaces. */
    public function normalise(string $text): string
    {
        $normalised = Normalizer::normalize($text, Normalizer::FORM_KC);
        $folded = mb_strtolower(is_string($normalised) ? $normalised : $text);

        // Text made of punctuation only keeps its own identity.
        return trim((string) preg_replace('/[\p{P}\p{Z}\s]+/u', ' ', $folded)) ?: $folded;
    }

    /** @return array<string, true> The distinct words of the start of the text. */
    public function words(string $text): array
    {
        $text = $this->normalise(mb_substr($text, 0, self::MAX_COMPARED_CHARACTERS));

        // Prefixed so PHP keeps numeric words as string keys.
        return array_fill_keys(array_map(static fn (string $word): string => 'w:'.$word, preg_split('/ /', $text, flags: PREG_SPLIT_NO_EMPTY) ?: []), true);
    }

    /**
     * Shared distinct words divided by all distinct words of both texts.
     *
     * @param  array<string, true>  $left
     * @param  array<string, true>  $right
     */
    public function overlap(array $left, array $right): float
    {
        $distinct = count($left + $right);

        return $distinct === 0 ? 0.0 : count(array_intersect_key($left, $right)) / $distinct;
    }

    /**
     * @param  array<string, true>  $left
     * @param  array<string, true>  $right
     * @return list<string> The words both texts contain, in the order of the left text.
     */
    public function sharedWords(array $left, array $right): array
    {
        return array_map(static fn (string $word): string => substr($word, 2), array_keys(array_intersect_key($left, $right)));
    }
}
