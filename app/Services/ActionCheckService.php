<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Data\SearchQueryData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\AgentLessonRecallData;
use App\Models\ApiKey;
use App\Models\VaultVersion;

/**
 * "Check before acting": the guidance that governs a described action, found with the retrieval of
 * instituta_context in keyword mode and without Italian and German function words. It is advice. The
 * server matches words and never says that an action is allowed, so it has no such value. A weak match counts as none, and a
 * hidden document gives the same answer as a missing one.
 */
final readonly class ActionCheckService
{
    public const int MAX_DESCRIPTION_LENGTH = 1000;

    public const string OUTCOME_GUIDANCE_FOUND = 'guidance_found';

    public const string OUTCOME_NEEDS_PERSON = 'needs_person';

    public const string OUTCOME_NO_GUIDANCE = 'no_guidance';

    public const array OUTCOMES = [self::OUTCOME_GUIDANCE_FOUND, self::OUTCOME_NEEDS_PERSON, self::OUTCOME_NO_GUIDANCE];

    public const string NEXT_STEP_GUIDANCE_FOUND = 'Read these rules and decisions before you act. If none covers an action that requires a check, ask a person and report it with instituta_feedback.';

    public const string NEXT_STEP_NEEDS_PERSON = 'No readable rule or decision covers this action, so ask a person before you act and report it with instituta_feedback.';

    public const string NEXT_STEP_NO_GUIDANCE = 'No readable rule or decision matched this local scratch-file archive. Use the existing workspace instructions.';

    private const int DECISION_LIMIT = 3;

    /**
     * Italian and German function words. Shared search keeps them, so its results do not change. Here they
     * must not count as one of the two words a rule needs to match (ADR 0028). A word in capitals, such as
     * the acronyms AI, CI or MIT, stays.
     */
    private const array FUNCTION_WORDS = [
        'agli', 'ai', 'al', 'alla', 'alle', 'che', 'ci', 'con', 'da', 'dal', 'dalla', 'dei', 'del', 'della', 'delle', 'di',
        'gli', 'il', 'la', 'le', 'lo', 'ma', 'nei', 'nel', 'nella', 'per', 'si', 'su', 'sul', 'sulla', 'un', 'una', 'uno',
        'am', 'auf', 'aus', 'bei', 'das', 'dass', 'dem', 'den', 'der', 'des', 'die', 'ein', 'eine', 'einem', 'einen', 'einer',
        'eines', 'es', 'für', 'im', 'ist', 'mit', 'nach', 'oder', 'sich', 'sie', 'über', 'und', 'vom', 'von', 'wir', 'zu', 'zum', 'zur',
    ];

    /**
     * Words that appear in many git and review actions. Overlap on these words alone requires
     * a phrase match.
     *
     * @var list<string>
     */
    private const array GENERIC_ACTION_WORDS = [
        'archive', 'branch', 'change', 'code', 'commit', 'current', 'describe', 'develop', 'feature', 'file', 'github',
        'into', 'merge', 'open', 'pr', 'pull', 'push', 'repository', 'request', 'review', 'scratch', 'team', 'tool', 'update',
    ];

    public const array REPOSITORY_AREAS = ['git', 'repository-governance'];

    public function __construct(private IndexedContractService $contract, private BrainResolvedService $resolved) {}

    /**
     * @param  string|null  $productId  A product the caller can see, already checked.
     * @return array<string, mixed>
     */
    public function check(
        PerimeterData $perimeter,
        ?ApiKey $apiKey,
        string $actionDescription,
        ?string $productId = null,
        ?VaultVersion $snapshot = null,
        ?string $activity = null,
        ?int $embeddingTimeoutSeconds = null,
    ): array {
        // Lessons need a credential to record their delivery. The web page checks without them.
        $lessonRecall = $apiKey === null ? null
            : new AgentLessonRecallData($activity, $actionDescription, $productId ?? $this->namedProductId($perimeter, $actionDescription));

        $actionText = self::matchText($actionDescription);
        $pack = $this->contract->context(
            $perimeter,
            $apiKey,
            $actionText,
            $productId,
            budget: IndexedContractService::CONTEXT_DEFAULT_BUDGET,
            snapshot: $snapshot,
            embeddingTimeoutSeconds: $embeddingTimeoutSeconds,
            lessonRecall: $lessonRecall,
            isActionCheck: true,
            productInferenceText: $actionDescription,
        );

        $strictMatches = array_fill_keys($pack[IndexedContractService::ACTION_CHECK_MATCHES] ?? [], true);
        $rules = $pack['rules'];
        $decisions = [];
        foreach ($pack['sections'] as $section) {
            if ($section['authority'] === 'governing' && $section['type'] === 'decision' && isset($strictMatches[$section['item']])
                && self::coversAction($actionText, $section['title'].' '.$section['heading'], $section['title'], $section['area'])
                && count($decisions) < self::DECISION_LIMIT) {
                $decisions[] = [
                    'item' => $section['item'],
                    'title' => $section['title'],
                    'heading' => $section['heading'],
                    'citation' => $section['citation'],
                ];
            }
        }

        $outcome = match (true) {
            $rules !== [] || $decisions !== [] => self::OUTCOME_GUIDANCE_FOUND,
            preg_match('/\Aarchive (?:local )?(?:scratch|temporary) files(?: (?:in|into|to) (?:local )?(?:archive|folder|directory))?\z/u', self::normalisePhrase($actionText)) === 1 => self::OUTCOME_NO_GUIDANCE,
            default => self::OUTCOME_NEEDS_PERSON,
        };

        return [
            'outcome' => $outcome,
            'rules' => $rules,
            'decisions' => $decisions,
            ...($lessonRecall === null ? [] : ['lessons' => $pack['lessons'] ?? []]),
            ...(isset($pack['lessons_reason']) ? ['lessons_reason' => $pack['lessons_reason']] : []),
            'next_step' => match ($outcome) {
                self::OUTCOME_GUIDANCE_FOUND => self::NEXT_STEP_GUIDANCE_FOUND,
                self::OUTCOME_NO_GUIDANCE => self::NEXT_STEP_NO_GUIDANCE,
                default => self::NEXT_STEP_NEEDS_PERSON,
            },
            'omitted_count' => $pack['omitted_count'],
            ...(isset($pack['product_id']) ? ['product_id' => $pack['product_id']] : []),
            ...(isset($pack['snapshot']) ? ['snapshot' => $pack['snapshot']] : []),
            ...(isset($pack['session']) ? ['session' => $pack['session']] : []),
        ];
    }

    /**
     * Recognize routine operations by their verb and object. A bare mention of a branch,
     * a request or an archive in a policy on another subject is insufficient.
     */
    public static function repositoryAction(string $description): ?string
    {
        $phrase = self::normalisePhrase($description);

        return match (true) {
            preg_match('/\barchiv(?:e|ing)\b(?: [\w-]+){0,5} \b(?:scratch|temporary)\b/u', $phrase) === 1 => 'archive',
            preg_match('/\b(?:create|cut|start|push|archive|rename|delete)\b(?: [\w-]+){0,6} \bbranch(?:es)?\b/u', $phrase) === 1,
            preg_match('/\b(?:open|create|file|submit|merge|close|update)\b(?: [\w-]+){0,5} \b(?:pr|pull request)\b/u', $phrase) === 1 => 'git',
            default => null,
        };
    }

    /**
     * Match common Git operations against their own policies. Retain a title match for
     * another subject in a compound action, such as an MCP change followed by a PR.
     */
    public static function coversAction(string $action, string $text, string $title, string $area): bool
    {
        $actionPhrase = self::normalisePhrase($action);
        $titlePhrase = self::normalisePhrase($title);
        $textPhrase = self::normalisePhrase($text);
        $repositoryAction = self::repositoryAction($action);
        $distinctiveTerms = SearchQueryData::terms($action, additionalStopWords: self::GENERIC_ACTION_WORDS);
        if ($repositoryAction !== null && in_array($area, self::REPOSITORY_AREAS, true)) {
            $policy = $titlePhrase.' '.$textPhrase;
            $coversRepositoryAction = match ($repositoryAction) {
                'archive' => preg_match('/\b(?:scratch|temporary)\b/u', $policy) === 1 && preg_match('/\barchiv(?:e|ing)\b/u', $policy) === 1,
                default => preg_match('/\b(?:pull request|pr)\b/u', $actionPhrase) === 1
                    && preg_match('/\b(?:pull request|pr)\b/u', $policy) === 1
                    || preg_match('/\bbranch(?:es)?\b/u', $actionPhrase) === 1
                    && preg_match('/\b(?:branch protections?|(?:create|push|archive|rename|delete) (?:\w+ ){0,3}branch(?:es)?)\b/u', $policy) === 1
                    && (! str_contains($titlePhrase, 'destructive') || preg_match('/\b(?:force push|delete|rewrite)\b/u', $actionPhrase) === 1),
            };
            if ($coversRepositoryAction) {
                return true;
            }
        }

        return SearchQueryData::matches($distinctiveTerms, $repositoryAction === null ? $text : $title, '', '') !== []
            || ($actionPhrase !== '' && str_contains(' '.$textPhrase.' ', ' '.$actionPhrase.' '))
            || (str_contains($titlePhrase, ' ') && str_contains(' '.$actionPhrase.' ', ' '.$titlePhrase.' '));
    }

    /** Compare whole phrases across punctuation, case and optional English articles. */
    private static function normalisePhrase(string $text): string
    {
        $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_diff($words, ['a', 'an', 'the']));
    }

    /** The description without Italian and German function words, or unchanged when nothing else is left. */
    public static function matchText(string $actionDescription): string
    {
        $text = (string) preg_replace_callback('/[\p{L}\p{N}]+/u', static fn (array $word): string => preg_match('/\A\p{Lu}{2,}\z/u', $word[0]) !== 1
            && in_array(mb_strtolower($word[0]), self::FUNCTION_WORDS, true) ? '' : $word[0], $actionDescription);

        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $text === '' ? $actionDescription : $text;
    }

    /** The product a broader credential means when the description names exactly one, as in context. */
    private function namedProductId(PerimeterData $perimeter, string $actionDescription): ?string
    {
        $named = $perimeter->scopeType === ScopeTypeEnum::Product ? null : $this->resolved->namedProducts($perimeter, $actionDescription);

        return $named?->count() === 1 ? $named->sole()->id : null;
    }
}
