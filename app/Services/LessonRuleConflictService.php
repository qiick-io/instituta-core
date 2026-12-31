<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\SearchQueryData;

/**
 * Finds the governing prohibition that a lesson recommends breaking. Both texts are reduced to
 * actions: a verb class and the thing it acts on. "Edit the create migration" and "declare a type in
 * the create migration" both change the create migration; "add a test for a create migration" creates
 * a test and changes nothing. A lesson contradicts a rule when it recommends the action the rule
 * forbids on the same thing.
 *
 * shortcut: English verbs and noun phrases only, upgrade to a reviewed lesson-to-rule link when lessons cite rules.
 */
final class LessonRuleConflictService
{
    /** The clause after a prohibition, up to the end of its sentence. */
    private const string NEGATION_PATTERN = '/\b(?:do not|don[\'’]t|never|must not|may not|should not|cannot)\b/iu';

    public const string PROHIBITION_PATTERN = '/\b(?:do not|don[\'’]t|never|must not|may not|should not|cannot)\s+([^.;:!?]+)/iu';

    private const string MODIFY = 'modify';

    private const string CREATE = 'create';

    /** Verbs that change the thing they take as an object. */
    private const array MODIFY_VERBS = ['alter', 'amend', 'change', 'edit', 'modify', 'rewrite', 'update'];

    /** Verbs that change the place they write into ("in", "into", "to") and otherwise create something. */
    private const array PLACE_VERBS = ['add', 'declare', 'define', 'fold', 'insert', 'merge', 'put', 'squash', 'write'];

    /** Verbs that change the place they take from, and otherwise delete their object. */
    private const array TAKE_VERBS = ['delete', 'drop', 'remove'];

    private const array INTO = ['in', 'into', 'to'];

    private const array COORDINATORS = [',', 'and', 'or'];

    private const array DETERMINERS = ['a', 'an', 'any', 'each', 'every', 'its', 'my', 'our', 'the', 'their', 'these', 'this', 'those', 'your'];

    /** Words that end the noun phrase of an object. */
    private const array BOUNDARIES = [
        'after', 'and', 'are', 'as', 'at', 'because', 'before', 'but', 'by', 'for', 'from', 'had', 'has', 'have', 'if', 'in', 'instead', 'into',
        'is', 'of', 'on', 'once', 'or', 'so', 'than', 'that', 'then', 'to', 'too', 'unless', 'until', 'was', 'were', 'when', 'where', 'which',
        'while', 'who', 'with', 'without',
    ];

    public static function hasProhibition(string $statement): bool
    {
        return preg_match(self::PROHIBITION_PATTERN, $statement) === 1;
    }

    /**
     * @param  list<array{item: string, statement: string, citation: array<string, mixed>}>  $governing
     * @return array{item: string, statement: string, citation: array<string, mixed>}|null
     */
    public static function contradictedRule(string $takeaway, array $governing): ?array
    {
        if ($governing === []) {
            return null;
        }

        $recommendation = self::recommendation($takeaway);
        foreach ($governing as $rule) {
            preg_match_all(self::PROHIBITION_PATTERN, $rule['statement'], $clauses);
            foreach ($clauses[1] as $clause) {
                // The verb right after "do not" is the forbidden action, whatever it is.
                foreach (self::actions($clause, 0) as $action) {
                    foreach (self::actions($recommendation, null, $action['verb']) as $candidate) {
                        // Time and condition qualifiers never lift a conflict: a person decides at review.
                        if ($candidate['class'] === $action['class'] && self::isSameThing($action['target'], $candidate['target'])) {
                            return $rule;
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * The positive clauses of a lesson, one sentence each. The lesson is split at but, and, or, commas,
     * semicolons and sentence ends. A clause with a negation forbids, so it agrees with a rule, and so
     * does a coordinated verb that waits for its object ("do not edit, or delete invoices"). A clause
     * without a leading verb continues the one before it ("delete invoices or receipts").
     */
    private static function recommendation(string $takeaway): string
    {
        $known = self::stems([...self::MODIFY_VERBS, ...self::PLACE_VERBS, ...self::TAKE_VERBS]);
        $positives = [];
        $isNegative = false;
        $isWaitingForObject = false;
        foreach (preg_split('/\s*(?:\bbut\b|\band\b|\bor\b|[,;.:!?])\s*/iu', $takeaway) ?: [] as $clause) {
            preg_match_all('/[\p{L}\p{N}’\']+/u', mb_strtolower($clause), $matches);
            $words = $matches[0];
            if ($words === []) {
                continue;
            }
            $startsWithVerb = in_array(self::stem($words[0]), $known, true);
            if (preg_match(self::NEGATION_PATTERN, $clause) === 1) {
                $isNegative = true;
                $isWaitingForObject = in_array(self::stem((string) end($words)), $known, true);
            } elseif ($isNegative && ($isWaitingForObject || ! $startsWithVerb)) {
                $isWaitingForObject = $startsWithVerb && count($words) === 1;
            } elseif (! $startsWithVerb && $positives !== [] && ! $isNegative) {
                $positives[array_key_last($positives)] .= ' or '.$clause;
            } else {
                $isNegative = false;
                $positives[] = $clause;
            }
        }

        return implode('. ', $positives);
    }

    /**
     * @param  int|null  $verbPosition  Read only the verbs that start at this token, or every known verb and $otherVerb.
     * @return list<array{class: string, verb: string, target: list<string>}>
     */
    private static function actions(string $text, ?int $verbPosition, ?string $otherVerb = null): array
    {
        // Keep version numbers such as 1.0 in one token.
        preg_match_all('/\d+(?:\.\d+)+|[\p{L}\p{N}]+|[,.;:!?()]/u', mb_strtolower($text), $matches);
        $tokens = $matches[0];
        $known = self::stems([...self::MODIFY_VERBS, ...self::PLACE_VERBS, ...self::TAKE_VERBS]);
        $actions = [];
        foreach ($tokens as $position => $token) {
            if ($verbPosition !== null && $position !== $verbPosition) {
                continue;
            }
            $verb = self::stem($token);
            if (! in_array($verb, $known, true) && $verbPosition === null && $verb !== $otherVerb) {
                continue;
            }

            // "Edit or delete invoices": each coordinated verb acts on the object after the last one.
            $verbs = [$verb];
            $last = $position;
            while (in_array($tokens[$last + 1] ?? null, self::COORDINATORS, true)
                && in_array(self::stem($tokens[$last + 2] ?? ''), [...$known, $otherVerb], true)) {
                $last += 2;
                $verbs[] = self::stem($tokens[$last]);
            }

            // "Delete invoices or receipts": the verb acts on every coordinated object.
            [$object, $next] = self::phrase($tokens, $last + 1);
            $objects = [$object];
            while (in_array($tokens[$next] ?? null, self::COORDINATORS, true) && ! in_array(self::stem($tokens[$next + 1] ?? ''), $known, true)) {
                [$another, $after] = self::phrase($tokens, $next + 1);
                if ($another === []) {
                    break;
                }
                $objects[] = $another;
                $next = $after;
            }
            $preposition = $tokens[$next] ?? null;
            [$place] = $preposition === null ? [[]] : self::phrase($tokens, $next + 1);
            foreach ($verbs as $chained) {
                foreach ($objects as $object) {
                    $action = match (true) {
                        in_array($chained, self::stems(self::MODIFY_VERBS), true) => ['class' => self::MODIFY, 'target' => $object],
                        in_array($chained, self::stems(self::PLACE_VERBS), true) => in_array($preposition, self::INTO, true) && $place !== []
                            ? ['class' => self::MODIFY, 'target' => $place] : ['class' => self::CREATE, 'target' => $object],
                        in_array($chained, self::stems(self::TAKE_VERBS), true) => $preposition === 'from' && $place !== []
                            ? ['class' => self::MODIFY, 'target' => $place] : ['class' => $chained, 'target' => $object],
                        default => ['class' => $chained, 'target' => $object],
                    };
                    if ($action['target'] !== []) {
                        $actions[] = [...$action, 'verb' => $chained];
                    }
                }
            }
        }

        return $actions;
    }

    /**
     * The stems of the noun phrase that starts at the token, without determiners, and the token after it.
     *
     * @param  list<string>  $tokens
     * @return array{list<string>, int}
     */
    private static function phrase(array $tokens, int $start): array
    {
        $words = [];
        $position = $start;
        for (; $position < count($tokens); $position++) {
            $token = $tokens[$position];
            if (preg_match('/\A[\p{L}\p{N}]+\z/u', $token) !== 1 || in_array($token, self::BOUNDARIES, true)) {
                break;
            }
            if (! in_array($token, self::DETERMINERS, true)) {
                $words[] = self::stem($token);
            }
        }

        return [$words, $position];
    }

    /**
     * The same head noun, and every word that qualifies the forbidden thing also qualifies the recommended one.
     *
     * @param  list<string>  $forbidden
     * @param  list<string>  $recommended
     */
    private static function isSameThing(array $forbidden, array $recommended): bool
    {
        return end($forbidden) === end($recommended) && array_diff($forbidden, $recommended) === [];
    }

    /**
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function stems(array $words): array
    {
        return array_map(self::stem(...), $words);
    }

    private static function stem(string $word): string
    {
        $stem = SearchQueryData::wordPrefix($word);
        if (preg_match('/\A[a-z]{3,}ing\z/', $stem) === 1) {
            $stem = substr($stem, 0, -3);
        }

        return preg_match('/\A[a-z]{3,}e\z/', $stem) === 1 ? substr($stem, 0, -1) : $stem;
    }
}
