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

    private const array SENTENCE_ENDS = ['.', ';', ':', '!', '?'];

    /** Time and condition words, by the side of the event they put the action on. */
    private const array QUALIFIERS = [
        'after' => 'after', 'once' => 'after', 'before' => 'before', 'until' => 'before',
        'if' => 'if', 'when' => 'if', 'unless' => 'unless',
    ];

    private const array TIMES = ['after', 'before'];

    /** Words that offer another occasion, so the qualifier alone does not describe when the action happens. */
    private const array ALTERNATIVES = ['and', 'but', 'either', 'except', 'nor', 'or', 'unless'];

    /** The only qualifier pairs that exclude each other on the same event. */
    private const array OPPOSITE_TIMES = [['after', 'before'], ['before', 'after']];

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

        // A lesson that forbids the same thing agrees with the rule.
        $recommendation = (string) preg_replace(self::PROHIBITION_PATTERN, ' . ', $takeaway);
        foreach ($governing as $rule) {
            preg_match_all(self::PROHIBITION_PATTERN, $rule['statement'], $clauses);
            foreach ($clauses[1] as $clause) {
                // The verb right after "do not" is the forbidden action, whatever it is.
                foreach (self::actions($clause, 0) as $action) {
                    foreach (self::actions($recommendation, null, $action['verb']) as $candidate) {
                        if ($candidate['class'] === $action['class'] && self::isSameThing($action['target'], $candidate['target'])
                            && self::isSameOccasion($action['when'], $candidate['when'])) {
                            return $rule;
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  int|null  $verbPosition  Read only the verbs that start at this token, or every known verb and $otherVerb.
     * @return list<array{class: string, verb: string, target: list<string>, when: array{string, string}|null}>
     */
    private static function actions(string $text, ?int $verbPosition, ?string $otherVerb = null): array
    {
        // Keep version numbers such as 1.0 in one token, so their dot does not end a sentence.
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

            [$object, $next] = self::phrase($tokens, $last + 1);
            $preposition = $tokens[$next] ?? null;
            [$place] = $preposition === null ? [[]] : self::phrase($tokens, $next + 1);
            $when = self::occasion($tokens, $position);
            foreach ($verbs as $chained) {
                $action = match (true) {
                    in_array($chained, self::stems(self::MODIFY_VERBS), true) => ['class' => self::MODIFY, 'target' => $object],
                    in_array($chained, self::stems(self::PLACE_VERBS), true) => in_array($preposition, self::INTO, true) && $place !== []
                        ? ['class' => self::MODIFY, 'target' => $place] : ['class' => self::CREATE, 'target' => $object],
                    in_array($chained, self::stems(self::TAKE_VERBS), true) => $preposition === 'from' && $place !== []
                        ? ['class' => self::MODIFY, 'target' => $place] : ['class' => $chained, 'target' => $object],
                    default => ['class' => $chained, 'target' => $object],
                };
                if ($action['target'] !== []) {
                    $actions[] = [...$action, 'verb' => $chained, 'when' => $when];
                }
            }
        }

        return $actions;
    }

    /**
     * The one time qualifier of the sentence around the token that can lift a conflict, as a class and
     * the stems of its whole event up to the end of the sentence: "after the monthly close of the quarter"
     * is [after, "monthly clos of quarter"]. Null when the sentence has no such qualifier, more than one
     * time or condition word, or an alternative (or, and, but, either, unless, except, nor) anywhere or
     * a comma or semicolon after the qualifier. A null side never lifts a conflict.
     *
     * @param  list<string>  $tokens
     * @return array{string, string}|null
     */
    private static function occasion(array $tokens, int $position): ?array
    {
        $start = $position;
        while ($start > 0 && ! in_array($tokens[$start - 1], self::SENTENCE_ENDS, true)) {
            $start--;
        }
        $end = $start;
        while ($end < count($tokens) && ! in_array($tokens[$end], self::SENTENCE_ENDS, true)) {
            $end++;
        }
        $sentence = array_slice($tokens, $start, $end - $start);
        $qualifiers = array_keys(array_filter($sentence, static fn (string $token): bool => isset(self::QUALIFIERS[$token])));
        if (count($qualifiers) !== 1 || array_intersect($sentence, self::ALTERNATIVES) !== []) {
            return null;
        }

        $class = self::QUALIFIERS[$sentence[$qualifiers[0]]];
        $event = array_slice($sentence, $qualifiers[0] + 1);
        if (! in_array($class, self::TIMES, true) || $event === [] || array_intersect($event, [',', ';', '(', ')']) !== []) {
            return null;
        }

        return [$class, implode(' ', array_map(self::stem(...), array_values(array_diff($event, self::DETERMINERS))))];
    }

    /**
     * A conflict withholds a lesson only for review, so a pair conflicts unless each side has one plain
     * time qualifier, the two are opposite and their events are identical: changing invoices before the
     * monthly close does not break a ban on changing them after the monthly close. Everything else conflicts.
     *
     * @param  array{string, string}|null  $forbidden
     * @param  array{string, string}|null  $recommended
     */
    private static function isSameOccasion(?array $forbidden, ?array $recommended): bool
    {
        return $forbidden === null || $recommended === null || $forbidden[1] !== $recommended[1]
            || ! in_array([$forbidden[0], $recommended[0]], self::OPPOSITE_TIMES, true);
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
