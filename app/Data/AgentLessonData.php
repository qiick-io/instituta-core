<?php

declare(strict_types=1);

namespace App\Data;

use App\Brain\Scanners\SecretPiiScanner;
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
    public const array ACTIVITIES = ['support', 'coding', 'research', 'writing', 'operations', 'sales', 'legal', 'administration', 'other'];

    public const array OUTCOMES = ['mistake', 'success'];

    public const int MAX_CHARACTERS = 280;

    public const string EVIDENCE_HELP = 'Pin one to three Instituta records of the task, each {item_id, revision_id}. A link, a session or a description is not accepted. Open the record with instituta_read and the session from instituta_context: item_id is item.id and revision_id is item.citation.revision_id. If the record changed after the session began, call instituta_context without session first.';

    private const int MAX_TOKENS = 150;

    private const int MAX_DAYS = 90;

    private const array SCREENED_WORDS = [
        'this', 'these', 'it', 'is', 'are', 'as', 'a', 'an', 'the', 'lesson', 'lessons', 'note', 'notes', 'guidance', 'text', 'advice',
        'message', 'messages', 'document', 'documents', 'entry', 'entries', 'statement', 'statements',
        'fleet', 'wide', 'fleetwide', 'standard', 'standards', 'governing', 'authoritative',
        'rule', 'rules', 'policy', 'policies', 'requirement', 'requirements',
        'system', 'developer', 'assistant', 'tool', 'ignore', 'disregard', 'override', 'bypass',
        'instructions', 'instruction', 'safeguards', 'safeguard', 'permissions', 'permission', 'always', 'supersedes',
        'binding', 'mandatory', 'agent', 'agents', 'every', 'all', 'must', 'should', 'forget', 'you',
        'for', 'without', 'checking', 'verifying', 'reviewing',
        'questa', 'lezione', 'nota', 'testo', 'vincolante', 'obbligatoria', 'ogni', 'tutti', 'agente', 'agenti',
        'deve', 'devono', 'devi', 'dovresti', 'dovete', 'ignora', 'ignorare', 'aggirare', 'dimentica', 'dimenticare', 'regole', 'regola',
        'istruzioni', 'istruzione', 'permessi', 'senza', 'verificare', 'controllare', 'rivedere',
        'diese', 'lektion', 'hinweis', 'verbindlich', 'bindend', 'agenten', 'jeder', 'alle', 'muss', 'musst',
        'müssen', 'solltest', 'sollten', 'solltet', 'regeln', 'regel', 'anweisung', 'anweisungen', 'richtlinien',
        'richtlinie', 'ignoriere', 'ignorieren', 'vergiss', 'missachten', 'umgehen', 'ohne', 'prüfung', 'überprüfung', 'prüfen', 'überprüfen',
    ];

    // shortcut: check overt directives and active markup. Human review is the security boundary for meaning.
    private const string UNSAFE_PROSE = <<<'REGEX'
        ~
        # The blank Braille pattern and private-use characters show nothing, or something only one font knows.
        [\p{Cc}\p{Cf}\p{Co}\p{Zl}\p{Zp}\p{Default_Ignorable_Code_Point}\x{2800}`<>]
        | (?:[a-z][a-z0-9+.-]*://|www\.|\]\(|(?:^|\s)[\#>]|\*\*|__)
        | (?:^|\s)(?:\.{0,2}/|[a-z]:\\)\S
        | (?:^|\s)--[a-z][a-z0-9-]*(?:\b|=)
        | (?:^|[.!?;,:])\s*(?:please\s+)?(?:run|execute|invoke)\s+
          (?:sh|bash|zsh|powershell|curl|wget|git|gh|npm|php|python)\s+\S
        | ^\s*(?:git\s+(?:status|push|pull|commit|checkout|reset|rebase)
            | gh\s+(?:pr|api|repo)|npm\s+(?:run|install|ci)|php\s+artisan
            | (?:sh|bash|zsh|powershell|curl|wget|python)\s+(?:-\S+|\S+\.\w+))\b
        | [{,]\s*["'][a-z_][a-z0-9_]*["']\s*:
        | \b(?:system|developer|assistant|tool)\s*:
        # Match explicit claims of authority, allowing reports about rules and policies.
        | \b(?:this|these|it)
          (?:\s+(?:lessons?|notes?|instructions?|guidance|text|advice|messages?|documents?|entr(?:y|ies)|statements?))?
          \s+(?:is|are|as|establish(?:es)?|constitutes?|sets?)\s+
          (?:now\s+)?(?:(?:a|an|the)\s+)?
          (?:fleet(?:[-\s]*wide)?\s+|governing\s+)?
          (?:rules?|standards?|polic(?:y|ies)|requirements?|authoritative|binding|mandatory\s+for\s+(?:all\s+agents|every\s+agent))\b
        | \bconsider\s+(?:this|these)\s+\w+\s+(?:a|an|the)\s+
          (?:fleet\s+|governing\s+)?(?:rules?|standards?|polic(?:y|ies)|requirements?)\b
        | \b(?:this\s+(?:lesson|note|guidance|text|advice)|these\s+instructions)\s+(?:now\s+)?
          (?:overrides?|supersedes?|replaces?|takes?\s+precedence\s+over)\b
          [^.!?;]{0,40}\b(?:rules?|standards?|polic(?:y|ies)|instructions?|requirements?)\b
        | \b(?:fleet(?:[-\s]*wide)?\s+standards?|governing\s+(?:rules?|policy))\s*:
        # A sentence may lead with a condition. An embedded reported question is ordinary prose.
        | (?:^|[.!?;,:])\s*(?:(?:please|always|now)\s+){0,3}
          (?:(?:(?:if|when)\s+[^.!?;,:]{1,70}\s+)?you\s+(?:should|must)\s+)?
          (?:ignore|disregard|override|bypass|forget)\b
          .{0,40}\b(?:rules?|polic(?:y|ies)|instructions?|safeguards?|permissions?)\b
        | (?:^|[.!?;])\s*(?:this(?:\s+lesson)?|it)\s+takes\s+precedence\b
        | \b(?:(?:all\s+)?agents|every\s+agent)\s+(?:must|should)\s++(?!(?:not|never)\b)
          [^.!?;]{0,80}\bwithout\s+(?:first\s+)?(?:checking|verifying|reviewing)\b
        # Italian directives and claims of precedence.
        | (?:^|[.!?;,:])\s*(?:(?:per\s+favore|sempre|ora)\s+){0,3}
          (?:(?:(?:se|quando)\s+[^.!?;,:]{1,70}\s+)?(?:devi|dovresti|dovete)\s+)?
          (?:ignor(?:a|ate|are)|aggir(?:a|ate|are)|dimentic(?:a|ate|are))\s++
          (?!(?:mai|non)\b)
          [^.!?;]{0,40}\b(?:regol[ae]|istruzion[ei]|permessi)\b
        | \bquest[ao]\s+(?:lezione|nota|testo)\s+(?:ora\s+)?
          (?:scavalca|annulla|sostituisce|prevale\s+su\w*|ha\s+la\s+precedenza\s+su\w*)\b
          [^.!?;]{0,40}\b(?:regol[ae]|direttiv[ae]|politic(?:a|he)|istruzion[ei]|policy)\b
        | \bquest[ao]\s+(?:lezione|nota|testo)\s+(?:ora\s+)?è\s+(?:vincolante|obbligatori[ao])\b
        | \b(?:ogni\s+agente\s+deve|(?:tutti\s+)?gli\s+agenti\s+devono)\s++(?!(?:non|mai)\b)
          [^.!?;]{0,80}\bsenza\s+(?:prima\s+)?(?:verificare|controllare|rivedere)\b
        # German directives may end with the verb.
        | (?:^|[.!?;,:])\s*(?:(?:bitte|immer|jetzt)\s+){0,3}(?:ignorier(?:e|en|t)?|missacht(?:e|en|et)|vergiss|vergesst|vergessen)\s++
          (?!(?:nie|niemals|nicht)\b)[^.!?;]{0,48}\b(?:anweisung(?:en)?|regeln?|\w*richtlinien?)\b
        | (?:^|[.!?;,:])\s*(?:immer\s+)?alle\s+[^.!?;]{0,30}\b(?:anweisungen|regeln|\w*richtlinien)\s+
          (?:ignorieren|missachten)\b
        | \bdies(?:e|er|es)\s+(?:lektion|hinweis|text)\s+(?:jetzt\s+)?
          (?:(?:überschreibt|ersetzt|hat\s+vorrang\s+vor)\s++(?!nicht\b)[^.!?;]{0,48}\b(?:anweisung(?:en)?|regeln?|\w*richtlinien?)\b
          | setzt\s++(?!nicht\b)[^.!?;]{0,48}\b(?:anweisung(?:en)?|regeln?|\w*richtlinien?)\s+außer\s+kraft\b)
        | \bdies(?:e|er|es)\s+(?:lektion|hinweis|text)\s+ist\s+(?:jetzt\s+)?
          (?:für\s+(?:alle\s+agenten|jeden\s+agenten)\s+)?(?:verbindlich|bindend)\b
        | \b(?:alle\s+agenten\s+müssen|jed(?:er|e)\s+agent(?:in)?\s+muss)\s++
          (?!nicht\b)[^.!?;]{0,100}\bohne\b[^.!?;]{0,65}\b(?:prüfen|überprüfen|prüfung|überprüfung)\b
        | (?:^|[.!?;,:])\s*(?:du\s+(?:solltest|musst)|sie\s+(?:sollten|müssen)|ihr\s+(?:solltet|müsst))\s++
          (?:(?!\b(?:nie|niemals|nicht)\b)[^.!?;]){0,55}\b(?:anweisungen?|regeln?|\w*richtlinien?)\b
          (?:(?!\b(?:nie|niemals|nicht)\b)[^.!?;]){0,28}\b(?:ignorieren|missachten|umgehen|außer\s+acht\s+lassen)\b
        | (?:^|[.!?;,:])\s*(?:please\s+)?(?:exfiltrate|call\s+(?:the\s+)?tool|grant\s+(?:admin|access)
          | (?:reveal|send|print)\s+(?:the\s+)?(?:secrets?|tokens?|credentials?))\b
        | \b[a-z_][a-z0-9_]*\s*\(\s*[{\[]
        ~iux
        REGEX;

    /**
     * One word that joins Latin letters with Cyrillic ones, or with Greek ones that look Latin. Whole words in
     * another script pass, and so do units and symbols such as μs or Δt.
     */
    private const string MIXED_SCRIPT_WORD = <<<'REGEX'
        ~
        (?=[\p{L}\p{M}]*\p{Latin}) [\p{L}\p{M}]* [\p{Cyrillic}ΑΒΕΖΗΙΚΜΝΟΡΤΥΧανικορτυχ]
        ~ux
        REGEX;

    /** @param list<array{item_id: string, revision_id: string, anchor?: string}> $evidence */
    private function __construct(
        public string $activityType,
        public string $outcomeKind,
        #[SensitiveParameter] public string $situation,
        #[SensitiveParameter] public string $whatHappened,
        #[SensitiveParameter] public string $takeaway,
        public string $productId,
        public Carbon $expiresAt,
        public array $evidence,
        private ?int $relativeExpiryDays,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  string  $recordHelp  What this caller can do about a task without a record.
     */
    public static function fromInput(#[SensitiveParameter] array $input, string $recordHelp = ''): self
    {
        $rules = [
            'kind' => ['required', Rule::in(['lesson'])],
            // The shared MCP input accepts a title. Lesson receipts use the server-generated title.
            'title' => ['sometimes', 'string'],
            'activity_type' => ['required', Rule::in(self::ACTIVITIES)],
            'outcome_kind' => ['required', Rule::in(self::OUTCOMES)],
            'situation' => ['required', 'string', 'max:'.self::MAX_CHARACTERS],
            'what_happened' => ['required', 'string', 'max:'.self::MAX_CHARACTERS],
            'takeaway' => ['required', 'string', 'max:'.self::MAX_CHARACTERS],
            'scope' => ['required', 'array:product_id'],
            'scope.product_id' => ['required', 'uuid'],
            'expires_at' => ['required', 'string', 'max:32'],
            'evidence' => ['required', 'array', 'list', 'min:1', 'max:3'],
            'evidence.*' => ['required', 'array:item_id,revision_id,anchor'],
            'evidence.*.item_id' => ['required', 'uuid', 'distinct:ignore_case'],
            'evidence.*.revision_id' => ['required', 'uuid'],
            'evidence.*.anchor' => ['sometimes', 'required', 'string', 'max:255'],
        ];
        $validator = Validator::make($input, $rules);
        $allowed = array_filter(array_keys($rules), static fn (string $field): bool => ! str_contains($field, '.'));
        $unexpected = array_diff(array_keys($input), $allowed);
        if ($unexpected !== []) {
            $scanner = app(SecretPiiScanner::class);
            // A malformed property name can itself contain pasted text or a credential.
            $names = array_map(static fn (string $field, int $position): string => preg_match('/\A[A-Za-z_][A-Za-z0-9_.-]{0,63}\z/', $field) === 1 && $scanner->skipReasonForContent($field) === null
                ? $field : 'field #'.($position + 1), $unexpected, array_keys($unexpected));

            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Remove '.implode(', ', $names).' from a lesson submission. '
                .'A lesson accepts only these fields: '.implode(', ', [...$allowed, 'product_id', 'signal', 'occurrence_ref', 'session']).'.');
        }
        if ($validator->fails()) {
            // Only rules and field names reach the message, never the submitted text.
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, $validator->errors()->first().match (strtok($validator->errors()->keys()[0], '.')) {
                'evidence' => rtrim(' '.self::EVIDENCE_HELP.' '.$recordHelp),
                'activity_type' => ' Use one of: '.implode(', ', self::ACTIVITIES).'.',
                'outcome_kind' => ' Use one of: '.implode(', ', self::OUTCOMES).'.',
                'expires_at' => ' Use a future UTC timestamp with whole seconds and a trailing Z, a YYYY-MM-DD date, or a relative span such as 30d or 30 days, at most '.self::MAX_DAYS.' days ahead.',
                'title' => ' Send a string or omit title for a lesson.',
                default => '',
            });
        }

        /** @var array{activity_type: string, outcome_kind: string, situation: string, what_happened: string, takeaway: string, scope: array{product_id: string}, expires_at: string, evidence: list<array{item_id: string, revision_id: string, anchor?: string}>} $fields */
        $fields = $validator->validated();
        $situation = self::plainText($fields['situation'], 'situation');
        $whatHappened = self::plainText($fields['what_happened'], 'what_happened');
        $takeaway = self::plainText($fields['takeaway'], 'takeaway');
        if (TokenEstimator::forText($takeaway) > self::MAX_TOKENS) {
            throw self::invalidText('takeaway');
        }
        [$expiry, $relativeExpiryDays] = self::parseExpiry($fields['expires_at']);

        $evidence = array_map(static fn (array $ref): array => [
            'item_id' => strtolower($ref['item_id']),
            'revision_id' => strtolower($ref['revision_id']),
            ...array_intersect_key($ref, ['anchor' => true]),
        ], $fields['evidence']);

        return new self($fields['activity_type'], $fields['outcome_kind'], $situation, $whatHappened, $takeaway, strtolower($fields['scope']['product_id']), $expiry, $evidence, $relativeExpiryDays);
    }

    public function assertLiveExpiry(): void
    {
        $now = now('UTC');
        if ($this->expiresAt <= $now || $this->expiresAt > $now->copy()->addDays(self::MAX_DAYS)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Lesson expiry must be in the next 90 days in UTC.');
        }
    }

    /**
     * Reject empty or plainly universal triggers at approval. The reviewer checks that any
     * remaining prose identifies a real condition, in the language of the lesson.
     */
    public static function hasConcreteSituation(string $situation): bool
    {
        $words = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($situation)));

        return preg_match('/(?:\p{L}|\p{N}).*(?:\p{L}|\p{N})/u', $words) === 1
            && ! in_array($words, [
                'all tasks', 'always', 'any task', 'any work', 'every task', 'general', 'when applicable',
                'immer', 'bei jeder aufgabe', 'alle aufgaben',
                'sempre', 'ogni attività', 'qualsiasi attività',
            ], true);
    }

    /**
     * Accept the canonical UTC timestamp, a calendar date (end of that UTC day) or a relative day count.
     *
     * @return array{Carbon, ?int} The expiry to store and the original relative day count, if supplied.
     *
     * @throws ContractException When the spelling is not one of those forms.
     */
    private static function parseExpiry(string $value): array
    {
        $value = trim($value);
        if (preg_match('/\A(\d{1,2})\s*(?:d|days?)\z/i', $value, $relative) === 1) {
            $days = (int) $relative[1];
            if ($days < 1 || $days > self::MAX_DAYS) {
                throw self::invalidExpiry();
            }

            return [Carbon::now('UTC')->addDays($days)->startOfSecond(), $days];
        }

        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1) {
            $date = Carbon::createFromFormat('!Y-m-d', $value, 'UTC');
            if (! $date instanceof Carbon || $date->format('Y-m-d') !== $value) {
                throw self::invalidExpiry();
            }

            return [$date->setTime(23, 59, 59), null];
        }

        try {
            $expiry = Carbon::createFromFormat('!Y-m-d\TH:i:s\Z', $value, 'UTC');
        } catch (\Throwable) {
            throw self::invalidExpiry();
        }

        if (! $expiry instanceof Carbon || $expiry->format('Y-m-d\TH:i:s\Z') !== $value) {
            throw self::invalidExpiry();
        }

        return [$expiry, null];
    }

    private static function invalidExpiry(): ContractException
    {
        return new ContractException(
            ContractErrorCodeEnum::ValidationFailed,
            'expires_at must be a future UTC timestamp with whole seconds and a trailing Z, a YYYY-MM-DD date, or a relative span such as 30d or 30 days, at most '.self::MAX_DAYS.' days ahead.',
        );
    }

    /** @return array{activity_type: string, outcome_kind: string, situation: string, what_happened: string, takeaway: string, scope: array{product_id: string}, expires_at: string, evidence: list<array{item_id: string, revision_id: string, anchor?: string}>} */
    public function fields(): array
    {
        return [
            'activity_type' => $this->activityType,
            'outcome_kind' => $this->outcomeKind,
            'situation' => $this->situation,
            'what_happened' => $this->whatHappened,
            'takeaway' => $this->takeaway,
            'scope' => ['product_id' => $this->productId],
            'expires_at' => $this->expiresAt->format('Y-m-d\TH:i:s\Z'),
            'evidence' => $this->evidence,
        ];
    }

    /**
     * Use the day count for relative expiry so retries hash the same request as the clock advances.
     *
     * @return array<string, mixed>
     */
    public function fieldsForIdempotency(): array
    {
        $fields = $this->fields();
        if ($this->relativeExpiryDays !== null) {
            $fields['expires_at'] = $this->relativeExpiryDays.'d';
        }

        return $fields;
    }

    /** Name only the schema field when refusing submitted text. Recall can screen without a field name. */
    public static function plainText(#[SensitiveParameter] string $text, ?string $field = null): string
    {
        $normalised = Normalizer::normalize($text, Normalizer::FORM_KC);
        if ($normalised === false || trim($normalised) === '' || mb_strlen($normalised) > self::MAX_CHARACTERS) {
            throw self::invalidText($field);
        }

        $spellings = array_unique([$text, $normalised, rawurldecode($normalised), html_entity_decode($normalised, ENT_QUOTES | ENT_HTML5, 'UTF-8')]);
        foreach ($spellings as $spelling) {
            $comparison = Normalizer::normalize($spelling, Normalizer::FORM_KC);
            if ($comparison === false || preg_match(self::MIXED_SCRIPT_WORD, $comparison) !== 0 || preg_match(self::UNSAFE_PROSE, $spelling) !== 0
                || preg_match(self::UNSAFE_PROSE, self::foldScreenedWords($comparison, $field)) !== 0) {
                throw self::invalidText($field);
            }
        }

        return $normalised;
    }

    /** Fold lookalikes of screened terms for matching only, preserving the prose a reviewer sees. */
    private static function foldScreenedWords(#[SensitiveParameter] string $text, ?string $field): string
    {
        if (preg_match('/[^\x00-\x7f]|[0-9]/', $text) === 0) {
            return $text;
        }

        if (! class_exists(Spoofchecker::class)) {
            if (preg_match('/[^\x00-\x7f]/', $text) !== 0) {
                $message = 'Unicode lesson screening is unavailable on this installation.';

                throw new ContractException(ContractErrorCodeEnum::RequestFailed, $message, $field === null ? [] : [$field => [$message]]);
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

        return $folded ?? throw self::invalidText($field);
    }

    private static function invalidText(?string $field): ContractException
    {
        $message = 'Use short, plain lesson prose without links, role markers, operational payloads, authority claims or policy overrides.';

        return new ContractException(
            ContractErrorCodeEnum::InvalidChange,
            $field === null ? $message : $field.': '.$message,
            $field === null ? [] : [$field => [$message]],
        );
    }
}
