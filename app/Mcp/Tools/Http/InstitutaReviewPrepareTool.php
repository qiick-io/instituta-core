<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Actions\PrepareReviewDecisionsAction;
use App\Data\IdempotencyKeyData;
use App\Data\McpReviewActorData;
use App\Data\ReviewDecisionData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\DecisionNotificationEnum;
use App\Enums\ProposalRiskEnum;
use App\Enums\ReviewDecisionEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Exceptions\ContractException;
use App\Mcp\Concerns\RunsReviewToolTrait;
use App\Mcp\Servers\HttpBrainServer;
use App\Mcp\Support\GapReviewArgumentsService;
use App\Mcp\Support\HttpBrainContext;
use App\Services\GapReviewDecisionService;
use App\Services\IdempotencyKeyService;
use App\Services\Mcp\McpActingCredentialService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use JsonException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** Collects a person's choices into one set they confirm in Instituta with their second factor (#784). */
#[Name('instituta_review_prepare')]
#[Description('Turn the choices a person just made into one decision set. Call it only after the person told you what to approve, reject or dismiss. It decides nothing. Send confirm_url to the person right away, as a link they can open, also when their client already offered to open it: there they check the same list and confirm it once with a passkey, or their password and an authenticator code, within 30 minutes. If notification is queued, their registered phone also gets a notification: tell them to check it and name the reference, and still give the link. Never call the tool again to resend it. Then read the results with instituta_reviews and decision_set_id. A large gap set can return preparing. Give the owner review_url, where they can cancel the set. Poll instituta_reviews with decision_set_id until it returns waiting and gives the confirmation link. Tell the person which gap IDs were refused and why. Refused gaps are left out, and a refused proposal prevents the set from being created. A high-risk proposal needs a set of its own. Lesson drafts of different products can be in one set: each one is quoted there with its full text and your note. Every entry starts selected, and the person can untick any of them. They answer once for all lessons whether these remove a check or step, and you cannot send that answer. Send removes_check: true for each lesson that does or may remove one, and tell the person: they then answer for that lesson on its own. A set cannot be edited, and a new choice creates a new set. Needs brain-review:write, and the person who created the key must own the scope. An optional HTTP Idempotency-Key UUID makes a call retryable.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class InstitutaReviewPrepareTool extends Tool
{
    use RunsReviewToolTrait;

    private const int CALLS_PER_MINUTE = 10;

    private const int MAX_NOTE_CHARACTERS = 500;

    /** The client capability to show the person a link from the server and open it when they agree. */
    private const string OPENS_LINKS = 'elicitation.url';

    /** Visible text with ordinary line breaks: no control or direction-changing characters. */
    private const string VISIBLE_TEXT = 'regex:/\A(?:[^\p{C}\p{Zl}\p{Zp}]|[\n\t])+\z/u';

    public function __construct(
        private readonly PrepareReviewDecisionsAction $prepare,
        private readonly McpActingCredentialService $credentials,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'decisions' => $schema->array()->items($schema->object([
                'proposal_id' => $schema->string()->format('uuid')->description('An open proposal or lesson draft from instituta_reviews. Send this or gap_id.'),
                'review_version' => $schema->string()->description('The opaque version returned by instituta_reviews for this lesson.'),
                'gap_id' => $schema->string()->format('uuid')->description('An open gap from instituta_gaps.'),
                'decision' => $schema->string()->enum(ReviewDecisionEnum::class)->description('Approve or reject a proposal, or archive, answer_only, linked_pr or dismiss a gap.')->required(),
                'gap_details' => GapReviewArgumentsService::schema($schema)->description('Required for archive, answer_only and linked_pr.'),
                'note' => $schema->string()->max(self::MAX_NOTE_CHARACTERS)->description('Optional reason. The person sees it as prepared by the agent, and it is stored with the decision. For an approved lesson it is not stored as the reason of the approval.'),
                'removes_check' => $schema->boolean()->enum([true])->description('Only for a lesson to approve: true when it removes a check or step, or may do so. Omit it otherwise. The person must then answer for this lesson on its own.'),
            ])->withoutAdditionalProperties())->min(1)->max(PrepareReviewDecisionsAction::MAX_GAP_ENTRIES)
                ->description('What the person chose, in the order to apply it. One confirmation can cover all gap decisions in the set. Proposal and lesson limits still apply.')->required(),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        $identifiers = [
            'proposal_id' => $schema->string()->nullable()->required(),
            'gap_id' => $schema->string()->nullable()->required(),
        ];

        return [
            'decision_set_id' => $schema->string()->nullable()->description('Null when no decision set was created.')->required(),
            'state' => $schema->string()->enum([...array_column(ReviewDecisionSetStateEnum::cases(), 'value'), null])->nullable()->description('preparing while the worker checks gaps, waiting when the set can be confirmed. A retry returns the current state.')->required(),
            'review_url' => $schema->string()->description('While preparing, the owner can open this link to see progress and cancel.'),
            'confirm_url' => $schema->string()->nullable()->description('Send this link to the person right away. Only they can open it, and only they can confirm.')->required(),
            'expires_at' => $schema->string()->nullable()->required(),
            'reference' => $schema->string()->nullable()->description('Four characters the person also sees in the notification and on the page. Null when no set was created.')->required(),
            'notification' => $schema->string()->enum([...array_column(DecisionNotificationEnum::cases(), 'value'), null])->nullable()->description('queued: on its way to the phones of the person, which does not prove that it arrived. no_device, limited or off: only the link. Null on a retry and when no set was created.')->required(),
            'entries' => $schema->array()->items($schema->object([
                ...$identifiers,
                'decision' => $schema->string()->enum(ReviewDecisionEnum::class)->required(),
                'summary' => $schema->string()->nullable()->description('Written by the server. Null on a retry.')->required(),
                'risk' => $schema->string()->enum([...array_column(ProposalRiskEnum::cases(), 'value'), null])->nullable()->required(),
                'risk_reasons' => $schema->array()->items($schema->string())->required(),
                'trust' => $schema->string()->enum(['untrusted'])->required(),
            ]))->required(),
            'refused' => GapReviewArgumentsService::refusalsSchema($schema)->required(),
        ];
    }

    public function handle(Request $request, HttpBrainContext $brain): Response|ResponseFactory
    {
        return $this->runReviewTool($request, function (McpReviewActorData $actor, array $arguments) use ($brain, $request): array {
            // Both limits, so neither another person's key nor a rotated one raises them.
            foreach (['key:'.$actor->key->id, 'creator:'.$actor->person->id] as $subject) {
                $this->credentials->hitLimit('mcp-review-prepare:'.$subject, self::CALLS_PER_MINUTE, 'Too many decision sets.');
            }

            /** @var non-empty-list<mixed> $input */
            $input = $arguments['decisions'];
            [$decisions, $refused] = $this->choices($input);

            $offered = $this->offered($actor);
            $resumed = $offered['idempotency_key'] ?? null;
            $opensLinks = $request->clientSupports(self::OPENS_LINKS);
            $idempotency = $this->idempotency($arguments, $resumed ?? ($opensLinks && blank(request()->header(IdempotencyKeyService::HEADER)) ? (string) Str::uuid7() : null));

            $prepared = $this->prepare->execute($actor, $decisions, $idempotency, fn (array $result) => $this->auditCall(
                $brain, $result['decision_set_id'] === null ? 'refused' : 'ok',
                array_values(array_unique([...array_filter(array_column($decisions, 'gapId')), ...array_column($refused, 'gap_id')])),
                reviewed: ['proposal_ids' => array_values(array_filter(array_column($decisions, 'proposalId'))), 'decision_set_id' => $result['decision_set_id']],
            ), $refused);
            if ($opensLinks && $resumed === null && $idempotency !== null && $prepared['state'] === ReviewDecisionSetStateEnum::Waiting->value) {
                $this->offerLink($actor, $idempotency, $prepared);
            }

            // The first answer only offered the link, so this one says what became of the notification.
            return $offered === null ? $prepared : [...$prepared, 'notification' => $offered['notification']];
        });
    }

    /**
     * Asks the client to show the person a button for the link (MCP 2026-07-28, URL mode elicitation).
     * The client then repeats the call with the state and gets the set. Its answer is never read:
     * opening a page decides nothing.
     *
     * @param  array{confirm_url: string|null, notification: string|null, ...}  $prepared
     */
    private function offerLink(McpReviewActorData $actor, IdempotencyKeyData $idempotency, array $prepared): void
    {
        request()->attributes->set(HttpBrainServer::INPUT_REQUIRED, [
            'resultType' => 'input_required',
            'inputRequests' => ['confirm_decisions' => ['method' => 'elicitation/create', 'params' => [
                'mode' => 'url',
                'url' => (string) $prepared['confirm_url'],
                'message' => (string) __('Open Instituta to check the prepared decisions. Nothing is applied until you confirm there.'),
            ]]],
            'requestState' => Crypt::encryptString(json_encode(['api_key_id' => $actor->key->id, 'idempotency_key' => $idempotency->key, 'notification' => $prepared['notification']], JSON_THROW_ON_ERROR)),
        ]);
    }

    /**
     * The retry key of the set that an earlier answer offered. The same arguments are checked with it.
     *
     * @return array{idempotency_key: string, notification: string|null}|null
     */
    private function offered(McpReviewActorData $actor): ?array
    {
        $state = request()->input('params.requestState');
        if ($state === null) {
            return null;
        }

        try {
            $offered = is_string($state) ? json_decode(Crypt::decryptString($state), true, flags: JSON_THROW_ON_ERROR) : [];
        } catch (DecryptException|JsonException) {
            $offered = [];
        }

        return is_array($offered) && ($offered['api_key_id'] ?? null) === $actor->key->id && is_string($offered['idempotency_key'] ?? null)
            ? ['idempotency_key' => $offered['idempotency_key'], 'notification' => $offered['notification'] ?? null]
            : throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'The requestState does not belong to this call. Call the tool again without it.');
    }

    /**
     * Validate one row at a time so wildcard rules do not expand against the whole batch.
     *
     * @param  non-empty-list<mixed>  $input
     * @return array{list<ReviewDecisionData>, list<array{proposal_id: null, gap_id: string, reason: string, message: string}>}
     */
    private function choices(#[\SensitiveParameter] array $input): array
    {
        $decisions = $refused = $seen = [];
        $rules = $this->choiceRules();
        foreach ($input as $choice) {
            $validator = Validator::make(['choice' => $choice], $rules);
            $gapId = is_array($choice) && is_string($choice['gap_id'] ?? null) && Str::isUuid($choice['gap_id']) ? strtolower($choice['gap_id']) : null;

            if ($gapId !== null && ($choice['proposal_id'] ?? null) !== null) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Send exactly one proposal or gap ID per decision.');
            }

            $decision = $validator->fails() ? null : ReviewDecisionData::fromInput($validator->validated()['choice']);
            $id = $gapId ?? $decision?->proposalId;
            if ($id !== null && isset($seen[$id])) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Send each proposal or gap once.');
            }
            if ($id !== null) {
                $seen[$id] = true;
            }

            if ($decision !== null && ($decision->gapId !== null) === $decision->decision->isForGap()
                && ($decision->gapId === null ? $decision->gapDetails === null
                    : $decision->proposalId === null && $decision->reviewVersion === null)) {
                $decisions[] = $decision;

                continue;
            }

            $exception = new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Supply a valid decision and the fields for this gap or proposal.');
            if ($gapId === null) {
                throw $exception;
            }

            $refused[] = GapReviewDecisionService::refusal($gapId, $exception);
        }

        return [$decisions, $refused];
    }

    protected function requiredScope(): ApiKeyScopeEnum
    {
        return ApiKeyScopeEnum::BrainReviewWrite;
    }

    protected function auditEvent(): string
    {
        return 'review.mcp_call';
    }

    protected function argumentRules(): array
    {
        return [
            'decisions' => ['required', 'array', 'list', 'min:1', 'max:'.PrepareReviewDecisionsAction::MAX_GAP_ENTRIES],
        ];
    }

    /** @return array<string, list<mixed>> */
    private function choiceRules(): array
    {
        return [
            'choice' => ['required', 'array:proposal_id,gap_id,decision,note,removes_check,review_version,gap_details'],
            ...GapReviewArgumentsService::rules('choice.'),
            'choice.proposal_id' => ['required_without:choice.gap_id', 'prohibits:choice.gap_id', 'nullable', 'string', 'uuid'],
            'choice.gap_id' => ['required_without:choice.proposal_id', 'nullable', 'string', 'uuid'],
            'choice.decision' => ['required', 'string', Rule::enum(ReviewDecisionEnum::class)],
            'choice.note' => ['nullable', 'string', 'max:'.self::MAX_NOTE_CHARACTERS, self::VISIBLE_TEXT],
            // Only a warning can be sent. Whether a lesson keeps every check is for the person to say.
            'choice.review_version' => ['nullable', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'choice.removes_check' => ['nullable', 'boolean:strict', Rule::in([true])],
        ];
    }
}
