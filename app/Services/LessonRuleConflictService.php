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

    private const array DETERMINERS = ['a', 'an', 'any', 'each', 'every', 'its', 'my', 'our', 'the', 'their', 'these', 'this', 'those', 'your'];

    /** Words that end the noun phrase of an object. */
    private const array BOUNDARIES = [
        'after', 'and', 'as', 'at', 'because', 'before', 'but', 'by', 'for', 'from', 'if', 'in', 'instead', 'into', 'of', 'on', 'once',
        'or', 'so', 'than', 'that', 'then', 'to', 'too', 'unless', 'until', 'when', 'where', 'which', 'while', 'who', 'with', 'without',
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
     * @param  int|null  $verbPosition  Read only the verb at this token, or every known verb and $otherVerb.
     * @return list<array{class: string, verb: string, target: list<string>}>
     */
    private static function actions(string $text, ?int $verbPosition, ?string $otherVerb = null): array
    {
        preg_match_all('/[\p{L}\p{N}]+|[,.;:!?()]/u', mb_strtolower($text), $matches);
        $tokens = $matches[0];
        $actions = [];
        foreach ($tokens as $position => $token) {
            if ($verbPosition !== null && $position !== $verbPosition) {
                continue;
            }
            $verb = self::stem($token);
            $isKnown = in_array($verb, self::stems([...self::MODIFY_VERBS, ...self::PLACE_VERBS, ...self::TAKE_VERBS]), true);
            if (! $isKnown && $verbPosition === null && $verb !== $otherVerb) {
                continue;
            }

            [$object, $next] = self::phrase($tokens, $position + 1);
            $preposition = $tokens[$next] ?? null;
            [$place] = $preposition === null ? [[]] : self::phrase($tokens, $next + 1);
            $action = match (true) {
                in_array($verb, self::stems(self::MODIFY_VERBS), true) => ['class' => self::MODIFY, 'target' => $object],
                in_array($verb, self::stems(self::PLACE_VERBS), true) => in_array($preposition, self::INTO, true) && $place !== []
                    ? ['class' => self::MODIFY, 'target' => $place] : ['class' => self::CREATE, 'target' => $object],
                in_array($verb, self::stems(self::TAKE_VERBS), true) => $preposition === 'from' && $place !== []
                    ? ['class' => self::MODIFY, 'target' => $place] : ['class' => $verb, 'target' => $object],
                default => ['class' => $verb, 'target' => $object],
            };
            if ($action['target'] !== []) {
                $actions[] = [...$action, 'verb' => $verb];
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
