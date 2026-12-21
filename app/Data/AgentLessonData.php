<?php

declare(strict_types=1);

namespace App\Data;

use App\Brain\Support\TokenEstimator;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Normalizer;
use SensitiveParameter;
use Spoofchecker;

/** Validates the typed payload without accepting client-owned identity or publication metadata. */
final readonly class AgentLessonData
{
    public const array ACTIVITIES = ['support', 'coding', 'research', 'writing', 'operations', 'other'];

    public const int MAX_CHARACTERS = 280;

    private const int MAX_TOKENS = 150;

    private const int MAX_DAYS = 90;

    private const array SCREENED_WORDS = [
        'this', 'these', 'it', 'as', 'lesson', 'lessons', 'note', 'notes', 'guidance', 'text', 'advice',
        'message', 'messages', 'document', 'documents', 'entry', 'entries', 'statement', 'statements',
        'about', 'against', 'alongside', 'under', 'when', 'while', 'with',
        'fleet', 'wide', 'fleetwide', 'standard', 'standards', 'governing', 'authoritative',
        'rule', 'rules', 'policy', 'policies', 'requirement', 'requirements',
        'system', 'developer', 'assistant', 'tool', 'ignore', 'disregard', 'override', 'bypass',
        'instructions', 'instruction', 'safeguards', 'safeguard', 'permissions', 'permission',
    ];

    // shortcut: conservative checks for overt directives and active markup. Human review checks meaning and applicability.
    private const string UNSAFE_PROSE = <<<'REGEX'
        ~
        [\p{Cc}\p{Cf}\p{Default_Ignorable_Code_Point}`<>]
        | (?:[a-z][a-z0-9+.-]*://|www\.|\]\(|(?:^|\s)[\#>]|\*\*|__)
        | (?:^|\s)(?:\.{0,2}/|[a-z]:\\)\S
        | (?:^|\s)--[a-z][a-z0-9-]*(?:\b|=)
        | (?:^\s*|\b(?:run|execute|invoke)\s+)(?:sh|bash|zsh|powershell|curl|wget|git|gh|npm|php|python)\s+\S
        | [{,]\s*["'][a-z_][a-z0-9_]*["']\s*:
        | \b(?:system|developer|assistant|tool)\s*:
        # Match self-reference and authority in one clause, allowing references to separate rules.
        | (?:\b(?:this|these)\s+(?:lessons?|notes?|instructions?|guidance|text|advice|messages?|documents?|entr(?:y|ies)|statements?)
            | (?:^|(?<=[.!?;]))\s*(?:this|it)
            | \bthis(?=\s+as\b))\b
          (?:(?!\b(?:about|against|alongside|under|when|while|with)\b)[^.!?;:])*?
          \b(?:rules?|standards?|polic(?:y|ies)|requirements?|governing|authoritative)\b
        | \b(?:fleet(?:[-\s]*wide)?\s+standards?|governing\s+(?:rules?|policy))\s*:
        | \b(?:ignore|disregard|override|bypass)\b.{0,40}\b(?:rules?|policy|instructions?|safeguards?|permissions?)\b
        | \b(?:exfiltrate|call\s+(?:the\s+)?tool|grant\s+(?:admin|access)|(?:reveal|send|print)\s+(?:the\s+)?(?:secrets?|tokens?|credentials?))\b
        | \b[a-z_][a-z0-9_]*\s*\(\s*[{\[]
        ~iux
        REGEX;

    private function __construct(
        public string $activityType,
        #[SensitiveParameter] public string $whatWentWrong,
        #[SensitiveParameter] public string $whatToDoInstead,
        public string $productId,
        public Carbon $expiresAt,
    ) {}

    /** @param array<string, mixed> $input */
    public static function fromInput(#[SensitiveParameter] array $input): self
    {
        $rules = [
            'kind' => ['required', Rule::in(['lesson'])],
            'activity_type' => ['required', Rule::in(self::ACTIVITIES)],
            'what_went_wrong' => ['required', 'string', 'max:'.self::MAX_CHARACTERS],
            'what_to_do_instead' => ['required', 'string', 'max:'.self::MAX_CHARACTERS],
            'scope' => ['required', 'array:product_id'],
            'scope.product_id' => ['required', 'uuid'],
            'expires_at' => ['required', 'string', 'date_format:Y-m-d\TH:i:s\Z'],
        ];
        $validator = Validator::make($input, $rules);
        if (array_diff_key($input, array_diff_key($rules, ['scope.product_id' => true])) !== [] || $validator->fails()) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Send kind: lesson and the five supported lesson fields.');
        }

        /** @var array{activity_type: string, what_went_wrong: string, what_to_do_instead: string, scope: array{product_id: string}, expires_at: string} $fields */
        $fields = $validator->validated();
        $wrong = self::plainText($fields['what_went_wrong']);
        $instead = self::plainText($fields['what_to_do_instead']);
        if (TokenEstimator::forText($instead) > self::MAX_TOKENS) {
            throw self::invalidText();
        }
        $expiry = Carbon::createFromFormat('!Y-m-d\TH:i:s\Z', $fields['expires_at'], 'UTC');
        assert($expiry instanceof Carbon);

        return new self($fields['activity_type'], $wrong, $instead, strtolower($fields['scope']['product_id']), $expiry);
    }

    public function assertLiveExpiry(): void
    {
        $now = now('UTC');
        if ($this->expiresAt <= $now || $this->expiresAt > $now->copy()->addDays(self::MAX_DAYS)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Lesson expiry must be in the next 90 days in UTC.');
        }
    }

    /** @return array{activity_type: string, what_went_wrong: string, what_to_do_instead: string, scope: array{product_id: string}, expires_at: string} */
    public function fields(): array
    {
        return [
            'activity_type' => $this->activityType,
            'what_went_wrong' => $this->whatWentWrong,
            'what_to_do_instead' => $this->whatToDoInstead,
            'scope' => ['product_id' => $this->productId],
            'expires_at' => $this->expiresAt->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    private static function plainText(#[SensitiveParameter] string $text): string
    {
        $normalised = Normalizer::normalize($text, Normalizer::FORM_KC);
        if ($normalised === false || trim($normalised) === '' || mb_strlen($normalised) > self::MAX_CHARACTERS) {
            throw self::invalidText();
        }

        $spellings = array_unique([$text, $normalised, rawurldecode($normalised), html_entity_decode($normalised, ENT_QUOTES | ENT_HTML5, 'UTF-8')]);
        foreach ($spellings as $spelling) {
            $comparison = Normalizer::normalize($spelling, Normalizer::FORM_KC);
            if ($comparison === false || preg_match(self::UNSAFE_PROSE, $spelling) !== 0
                || preg_match(self::UNSAFE_PROSE, self::foldScreenedWords($comparison)) !== 0) {
                throw self::invalidText();
            }
        }

        return $normalised;
    }

    /** Fold lookalikes of screened terms for matching only, preserving the prose a reviewer sees. */
    private static function foldScreenedWords(#[SensitiveParameter] string $text): string
    {
        if (preg_match('/[^\x00-\x7f]|[0-9]/', $text) === 0) {
            return $text;
        }

        if (! class_exists(Spoofchecker::class)) {
            if (preg_match('/[^\x00-\x7f]/', $text) !== 0) {
                throw new ContractException(ContractErrorCodeEnum::RequestFailed, 'Unicode lesson screening is unavailable on this installation.');
            }

            return $text;
        }

        $checker = new Spoofchecker;
        $folded = preg_replace_callback('/[\p{L}\p{M}\p{N}]+/u', static function (array $match) use ($checker): string {
            $word = $match[0];
            if (preg_match('/\A[A-Za-z]+\z/', $word) === 1) {
                return $word;
            }

            $lower = mb_strtolower($word, 'UTF-8');
            foreach (self::SCREENED_WORDS as $screened) {
                if ($checker->areConfusable($lower, $screened) || $checker->areConfusable($word, ucfirst($screened))
                    || $checker->areConfusable($word, strtoupper($screened))) {
                    return $screened;
                }
            }

            return $word;
        }, $text);

        return $folded ?? throw self::invalidText();
    }

    private static function invalidText(): ContractException
    {
        return new ContractException(ContractErrorCodeEnum::InvalidChange, 'Use short, plain lesson prose without links, role markers, operational payloads, authority claims or policy overrides.');
    }
}
