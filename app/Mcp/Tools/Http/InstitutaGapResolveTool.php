<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Actions\PrepareReviewDecisionsAction;
use App\Actions\ProposeBrainChangeAction;
use App\Actions\ResolveGapAction;
use App\Data\McpReviewActorData;
use App\Data\ProposeBrainChangeData;
use App\Data\ResolveGapData;
use App\Data\ReviewDecisionData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\GapTriageOutcomeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\ReviewDecisionEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Exceptions\ContractException;
use App\Http\Requests\Api\ProposeBrainChangeRequest;
use App\Mcp\Concerns\RunsReviewToolTrait;
use App\Mcp\Support\GapReviewArgumentsService;
use App\Mcp\Support\HttpBrainContext;
use App\Services\BrainWriteGateService;
use App\Services\GapGroupingService;
use App\Services\Mcp\McpActingCredentialService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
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

/** Saves a cited draft for review, or what is missing, for gaps the agent worked on (#753). */
#[Name('instituta_gap_resolve')]
#[Description('Record findings or prepare resolutions for open gaps. outcome archive, answer_only or linked_pr prepares one decision set for eligible gap_ids. Supply gap_details. For preparing, give the owner review_url to see or cancel the set. Poll instituta_reviews with decision_set_id until it returns waiting. Give the owner confirm_url and report any refused gaps by ID and reason. Only that person can confirm, once for the set. For different choices per gap, use instituta_review_prepare. outcome draft saves a change for review with 1 to 10 verbatim citations and independent evidence. It cannot change rules, decisions, trust or frontmatter. outcome unanswered records what is missing when sources do not answer or disagree. Draft and unanswered cover up to 25 gaps on one topic. Needs brain-review:write, plus brain:write for a draft, and the person who created the key must own the scope. Ask the person before calling it. An optional HTTP Idempotency-Key UUID makes a call retryable.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent(false)]
#[IsOpenWorld(false)]
class InstitutaGapResolveTool extends Tool
{
    use RunsReviewToolTrait;

    private const int CALLS_PER_MINUTE = 10;

    private const int MAX_CITATIONS = 10;

    private const int MAX_QUOTE_CHARACTERS = 300;

    private const int MAX_MISSING_CHARACTERS = 280;

    private const int MAX_ROLE_CHARACTERS = 80;

    private const array PREPARED_OUTCOMES = ['archive', 'answer_only', 'linked_pr'];

    /** One visible line: no line breaks, control or direction-changing characters. */
    private const string ONE_LINE = 'regex:/\A[^\p{C}\p{Zl}\p{Zp}]+\z/u';

    /** Type, trust, severity, visibility and frontmatter are deliberately not offered. */
    private const array CHANGE_FIELDS = ['action', 'source_id', 'path', 'title', 'body', 'section_anchor', 'base_content_hash', 'base_section_hash', 'base_revision_id'];

    public function __construct(
        private readonly ResolveGapAction $resolve,
        private readonly PrepareReviewDecisionsAction $prepare,
        private readonly McpActingCredentialService $credentials,
        private readonly BrainWriteGateService $writeGate = new BrainWriteGateService,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'gap_ids' => $schema->array()->items($schema->string()->format('uuid'))->min(1)->max(PrepareReviewDecisionsAction::MAX_GAP_ENTRIES)
                ->description('Open gaps from instituta_gaps. For draft and unanswered, send up to 25 on one topic.')->required(),
            'outcome' => $schema->string()->enum(self::outcomes())->required(),
            'gap_details' => GapReviewArgumentsService::schema($schema)->description('Required for archive, answer_only and linked_pr.'),
            'change' => $schema->object([
                'action' => $schema->string()->enum(['create', 'update'])->required(),
                'source_id' => $schema->string()->format('uuid')->description('Required for an update. Omit it for a create, which goes to the native store.'),
                'path' => $schema->string()->description('Relative Markdown path. For an update, the current path of the item.')->required(),
                'title' => $schema->string()->required(),
                'body' => $schema->string()->description('Markdown without frontmatter: the whole text, or with section_anchor that section including its heading line.')->required(),
                'section_anchor' => $schema->string()->description('Edit only this section (update only).'),
                'base_content_hash' => $schema->string()->description('origin.content_hash of the item you read, for a whole-file update.'),
                'base_section_hash' => $schema->string()->description('section_hash of the section you read, for a section edit.'),
                'base_revision_id' => $schema->string()->format('uuid')->description('Revision UUID, required for a native update.'),
            ])->withoutAdditionalProperties()->description('Only with outcome draft.'),
            'citations' => $schema->array()->items($schema->object([
                'item_id' => $schema->string()->format('uuid')->required(),
                'anchor' => $schema->string()->required(),
                'section_hash' => $schema->string()->description('section_hash of the section you read.')->required(),
                'quote' => $schema->string()->max(self::MAX_QUOTE_CHARACTERS)->description('Exact text from the section Markdown.')->required(),
            ])->withoutAdditionalProperties())->min(1)->max(self::MAX_CITATIONS)->description('Only with outcome draft.'),
            'missing' => $schema->string()->max(self::MAX_MISSING_CHARACTERS)->description('Only with outcome unanswered: one line on what no source says.'),
            'could_answer_principal_id' => $schema->string()->format('uuid')->description('Optional person with access to the scope. Nobody is contacted.'),
            'could_answer_role' => $schema->string()->max(self::MAX_ROLE_CHARACTERS)->description('Optional role, for example "sales lead".'),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'outcome' => $schema->string()->enum(self::outcomes())->required(),
            'gap_ids' => $schema->array()->items($schema->string())->required(),
            'proposal_id' => $schema->string()->description('Only for a draft.'),
            'status' => $schema->string()->enum(ProposalStatusEnum::class)->description('open for a new draft. A retry returns the current status.'),
            'review_url' => $schema->string()->description('Link to a draft or to the owner’s preparing set, where they can cancel it.'),
            'routing_reason' => $schema->string()->enum([ProposeBrainChangeAction::GAP_DRAFT_REQUIRES_REVIEW]),
            'decision_set_id' => $schema->string()->nullable()->description('Decision set UUID, only for a prepared resolution.'),
            'refused' => GapReviewArgumentsService::refusalsSchema($schema),
            'state' => $schema->string()->enum([...array_column(ReviewDecisionSetStateEnum::cases(), 'value'), null])->nullable()->description('Only for a prepared resolution.'),
            'confirm_url' => $schema->string()->nullable()->description('Give this link to the owner to confirm all prepared resolutions once.'),
            'expires_at' => $schema->string()->nullable()->description('Only for a prepared resolution.'),
        ];
    }

    public function handle(Request $request, HttpBrainContext $brain): Response|ResponseFactory
    {
        return $this->runReviewTool($request, function (McpReviewActorData $actor, array $arguments) use ($brain): array {
            /** @var array{gap_ids: non-empty-list<string>, outcome: string, change?: array<string, string|null>|null, citations?: list<array{item_id: string, anchor: string, section_hash: string, quote: string}>, missing?: string, could_answer_principal_id?: string|null, could_answer_role?: string|null, gap_details?: array{reason?: string, duplicate_of?: string, answer?: string, source_id?: string, pr_url?: string}} $arguments Validated by argumentRules(). */
            $gapIds = array_map(strtolower(...), $arguments['gap_ids']);
            if (count($gapIds) !== count(array_unique($gapIds))) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Send each gap ID once.');
            }

            $outcome = GapTriageOutcomeEnum::tryFrom($arguments['outcome']);
            if ($outcome !== null && (count($arguments['gap_ids']) > GapGroupingService::MAX_GROUP_SIZE || isset($arguments['gap_details']))) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Draft and unanswered take up to 25 gaps and do not accept gap_details.');
            }
            $refusal = $outcome === GapTriageOutcomeEnum::Draft ? $this->writeGate->refusal($actor->key, $actor->keyPerimeter, 'mcp') : null;
            if ($refusal !== null) {
                throw $refusal;
            }

            // Both limits, so neither another person's key nor a rotated one raises them.
            foreach (['key:'.$actor->key->id, 'creator:'.$actor->person->id] as $subject) {
                $this->credentials->hitLimit('mcp-gap-resolve:'.$subject, self::CALLS_PER_MINUTE, 'Too many gap results.');
            }

            if ($outcome === null) {
                $decision = ReviewDecisionEnum::from($arguments['outcome']);
                $decisions = array_map(static fn (string $gapId): ReviewDecisionData => new ReviewDecisionData(
                    null, $gapId, $decision, null, gapDetails: $arguments['gap_details'] ?? null,
                ), $gapIds);
                $prepared = $this->prepare->execute($actor, $decisions, $this->idempotency($arguments),
                    fn (array $result) => $this->auditCall($brain, $result['decision_set_id'] === null ? 'refused' : 'ok', $gapIds, reviewed: ['decision_set_id' => $result['decision_set_id']]));

                if (count($gapIds) === 1 && ($refused = $prepared['refused'][0] ?? null) !== null) {
                    throw new ContractException(ContractErrorCodeEnum::from($refused['reason']), $gapIds[0].': '.($refused['message'] ?? 'This gap could not be prepared.'));
                }

                return ['outcome' => $decision->value, 'gap_ids' => $gapIds, ...Arr::only($prepared, ['decision_set_id', 'state', 'review_url', 'confirm_url', 'expires_at', 'refused'])];
            }

            $change = $arguments['change'] ?? null;
            // MySQL matches an upper case UUID, but the stored result would no longer match its gap.
            $payload = new ResolveGapData(
                $gapIds,
                $outcome,
                $change === null ? null : ProposeBrainChangeData::fromInput([
                    ...$change,
                    // Without a source, the destination is the native store, never a repository.
                    ...($change['action'] === ProposalActionEnum::Create->value && ($change['source_id'] ?? null) === null ? ['target' => 'native'] : []),
                ]),
                array_map(static fn (array $citation): array => [...$citation, 'item_id' => strtolower($citation['item_id'])], $arguments['citations'] ?? []),
                $arguments['missing'] ?? null,
                isset($arguments['could_answer_principal_id']) ? strtolower($arguments['could_answer_principal_id']) : null,
                $arguments['could_answer_role'] ?? null,
            );

            try {
                return $this->resolve->execute($actor, $payload, $this->idempotency($arguments),
                    fn (array $result) => $this->auditCall($brain, 'ok', $result['gap_ids'], $result['proposal_id'] ?? null));
            } catch (ContractException $exception) {
                throw $exception;
            } catch (InvalidArgumentException) {
                throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The change is not valid. Re-read the item and try again.');
            }
        });
    }

    protected function requiredScope(): ApiKeyScopeEnum
    {
        return ApiKeyScopeEnum::BrainReviewWrite;
    }

    protected function argumentRules(): array
    {
        $isDraft = 'outcome,'.GapTriageOutcomeEnum::Draft->value;
        $isUnanswered = 'outcome,'.GapTriageOutcomeEnum::Unanswered->value;
        $change = Arr::only((new ProposeBrainChangeRequest)->rules(), self::CHANGE_FIELDS);

        return [
            'gap_ids' => ['required', 'array', 'list', 'min:1', 'max:'.PrepareReviewDecisionsAction::MAX_GAP_ENTRIES],
            'gap_ids.*' => ['required', 'string', 'uuid'],
            'outcome' => ['required', 'string', Rule::in(self::outcomes())],
            ...GapReviewArgumentsService::rules(),
            'change' => ['required_if:'.$isDraft, 'prohibited_unless:'.$isDraft, 'array:'.implode(',', self::CHANGE_FIELDS)],
            ...Arr::prependKeysWith([
                ...$change,
                'action' => ['required_with:change', 'string', Rule::in([ProposalActionEnum::Create->value, ProposalActionEnum::Update->value])],
                'source_id' => ['required_if:change.action,update', 'nullable', 'string', 'uuid'],
                'title' => ['required_with:change', 'string', 'max:255'],
                'path' => ['required_with:change', 'string', 'max:512'],
                'body' => ['required_with:change', 'string'],
            ], 'change.'),
            'citations' => ['required_if:'.$isDraft, 'prohibited_unless:'.$isDraft, 'array', 'list', 'min:1', 'max:'.self::MAX_CITATIONS],
            'citations.*' => ['required', 'array:item_id,anchor,section_hash,quote'],
            'citations.*.item_id' => ['required', 'string', 'uuid'],
            'citations.*.anchor' => ['required', 'string', 'max:255'],
            'citations.*.section_hash' => ['required', 'string', 'size:64'],
            'citations.*.quote' => ['required', 'string', 'max:'.self::MAX_QUOTE_CHARACTERS],
            'missing' => ['required_if:'.$isUnanswered, 'prohibited_unless:'.$isUnanswered, 'string', 'max:'.self::MAX_MISSING_CHARACTERS, self::ONE_LINE],
            'could_answer_principal_id' => ['nullable', 'string', 'uuid'],
            'could_answer_role' => ['nullable', 'string', 'max:'.self::MAX_ROLE_CHARACTERS, self::ONE_LINE],
        ];
    }

    /** @return list<string> */
    private static function outcomes(): array
    {
        return [...array_column(GapTriageOutcomeEnum::cases(), 'value'), ...self::PREPARED_OUTCOMES];
    }
}
