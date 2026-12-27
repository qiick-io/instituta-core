<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Actions\ProposeBrainChangeAction;
use App\Actions\ProposeNativeBatchAction;
use App\Brain\Data\RejectedOptionData;
use App\Data\AgentLessonData;
use App\Data\AgentLessonSignalData;
use App\Data\IdempotencyKeyData;
use App\Data\ProposeBrainChangeData;
use App\Enums\AgentLessonSignalEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalActionEnum;
use App\Exceptions\ContractException;
use App\Exceptions\LessonDraftRateLimitedException;
use App\Http\Requests\Api\ProposeBrainChangeRequest;
use App\Mcp\Support\HttpBrainContext;
use App\Models\Proposal;
use App\Services\AgentLessonService;
use App\Services\AgentLessonTaskRecordService;
use App\Services\BrainWriteGateService;
use App\Services\IdempotencyKeyService;
use App\Services\ProposalContentScreeningService;
use App\Services\ProposalQueryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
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

/**
 * Submits a brain change for direct native publication or signed-in review.
 */
#[Name('instituta_propose')]
#[Description('Submit a brain change, a batch of native creates, or a typed lesson in this scope. Use it when the person asks for a change or agrees to one you suggest, and, when agent_duties from instituta_context lists the signal, once after a user correction, a reopened task or a failed check with kind lesson. Send product_id with a lesson and its task record when this connection covers more than one product. A lesson also requires expires_at. If that task has no record to cite, agent_duties says whether to save a short neutral one first. Lessons, changes to governing native content and increases in document trust always wait for a signed-in reviewer. Eligible ordinary native proposals publish immediately in Direct mode or with delegated publish access in Direct for publishers mode. Requires brain:write and an owner or member role. Updates and deletes send the version you read (base_content_hash, or section_anchor + base_section_hash for a one-section edit). Native updates and deletes also require base_revision_id. A stale base is refused.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent(false)]
#[IsOpenWorld(false)]
class InstitutaProposeTool extends Tool
{
    public function __construct(
        private readonly HttpBrainContext $brain,
        private readonly BrainWriteGateService $writeGate = new BrainWriteGateService,
        private readonly ProposeBrainChangeAction $propose = new ProposeBrainChangeAction,
        private readonly ProposalQueryService $queries = new ProposalQueryService,
    ) {}

    /** Hide this operation from discovery while preserving contract errors for direct calls. */
    public function shouldRegister(): bool
    {
        return ! in_array(request()->input('method'), ['tools/list', 'server/discover'], true)
            || $this->writeGate->refusal($this->brain->apiKey(), $this->brain->perimeter(), 'mcp') === null;
    }

    public function schema(JsonSchema $schema): array
    {
        $document = [
            'title' => $schema->string()->description('Document title')->required(),
            'path' => $schema->string()->description('Relative path. Native creates normalize it to lowercase.')->required(),
            'body' => $schema->string()->description('Document Markdown')->required(),
            'area' => $schema->string()->description('Optional area')->nullable(),
            'type' => $schema->string()->enum(['rule', 'decision', 'reference'])->description('Native create only. Requires owner or delegated publish access.'),
            'trust' => $schema->string()->enum(['untrusted', 'reference', 'authoritative'])->description('Native create only. Defaults to untrusted and cannot exceed the store trust ceiling.'),
            'severity' => $schema->string()->enum(['must', 'should', 'may'])->description('Native rules only. Defaults to must.'),
            'summary' => $schema->string()->description('Native rule or decision create only. The statement agents receive, at most '.ProposeBrainChangeData::MAX_SUMMARY_CHARACTERS.' characters. Defaults to the first paragraph.'),
            'rejected_options' => $schema->array()->max(RejectedOptionData::MAX_OPTIONS)->items($schema->object([
                'key' => $schema->string()->description('Unique lowercase slug, such as agent-approves-alone.')->required(),
                'option' => $schema->string()->description('The rejected option, at most 200 characters.')->required(),
                'reason' => $schema->string()->description('Why it was rejected, at most 400 characters.')->required(),
                'reconsider_when' => $schema->string()->description('Optional. What would reopen it, at most 200 characters.'),
                'aliases' => $schema->array()->max(RejectedOptionData::MAX_ALIASES)->items($schema->string())->description('Optional. Other words for the option, also in other languages.'),
                'reopened_by' => $schema->string()->description('Optional. The later decision that chose the option after all. Its warning stops.'),
            ]))->description('Native decision only, on create or on an update with its body. Options the decision rejected. The whole list replaces the stored one, and an empty list clears it.'),
        ];

        return [
            'kind' => $schema->string()->enum(['lesson'])->description('lesson submits a lesson. Send it with the fields marked Lesson only and product_id, and leave out every other field: a lesson with action, title, path or body is refused. Omit kind for ordinary proposals.'),
            'activity_type' => $schema->string()->enum(AgentLessonData::ACTIVITIES)->description('Lesson only. The activity in which the outcome occurred.'),
            'outcome_kind' => $schema->string()->enum(AgentLessonData::OUTCOMES)->description('Lesson only. Whether the submission records a mistake or a success.'),
            'situation' => $schema->string()->description('Lesson only. Task and relevant conditions in up to 280 plain-text characters. Describe the process and omit names.'),
            'what_happened' => $schema->string()->description('Lesson only. Observable result in up to 280 plain-text characters. Describe the process and omit names.'),
            'takeaway' => $schema->string()->description('Lesson only. What worked or what to try next time, with conditions, in up to 280 plain-text characters and 150 estimated tokens.'),
            'product_id' => $schema->string()->format('uuid')->description('Lesson, or the native task record of a lesson. The product it is about, as a UUID from instituta://me. Required when this connection covers the organisation or a client. A connection for one product can leave it out. The product must have lesson proposals on.'),
            'scope' => $schema->object(['product_id' => $schema->string()->format('uuid')->required()])->description('Lesson only. Older form of product_id. Send product_id instead.'),
            'expires_at' => $schema->string()->format('date-time')->description('Required when kind is lesson. Future UTC expiry with whole seconds and a trailing Z, at most 90 days from submission.'),
            'evidence' => $schema->array()->min(1)->max(3)->items($schema->object([
                'item_id' => $schema->string()->format('uuid')->required(),
                'revision_id' => $schema->string()->format('uuid')->required(),
                'anchor' => $schema->string()->description('Optional section in the pinned revision.'),
            ]))->description('Lesson only. '.AgentLessonData::EVIDENCE_HELP),
            'signal' => $schema->string()->enum(AgentLessonSignalEnum::class)->description('Lesson only. Send it with occurrence_ref when the draft comes from one of these events. The product must have that source enabled.')->nullable(),
            'occurrence_ref' => $schema->string()->description('Lesson only, required with signal. Item ID, URI, stable key or path of the Instituta record of the parent task, ticket, test run or review. You must be able to read it. Reports about one record count once.')->nullable(),
            'session' => $schema->string()->description('Lesson only, optional with signal. The instituta_context session of the task. It lets a reviewer see whether a published lesson had reached that task.')->nullable(),
            'documents' => $schema->array()->min(1)->max(ProposeNativeBatchAction::MAX_DOCUMENTS)
                ->items($schema->object($document))->description('Batch of native creates. Omit other arguments. An optional HTTP Idempotency-Key UUID makes the batch retryable.'),
            'action' => $schema->string()->description('create|update|delete|restore. Required for a single proposal. Not for a lesson.'),
            'stable_key' => $schema->string()->description('Stable item key. Native creates generate a key.'),
            'title' => $schema->string()->description('Title. Required for a single proposal. Not for a lesson.'),
            'path' => $schema->string()->description('Relative path. Required for a single proposal. Not for a lesson. Native creates normalize it to lowercase.'),
            ...Arr::only($document, ['type', 'trust', 'severity', 'summary', 'rejected_options']),
            'area' => $schema->string()->description('Optional area')->nullable(),
            'body' => $schema->string()->description('Proposed markdown: the whole file, or with section_anchor the new markdown of that section, heading line included (not audited)')->nullable(),
            'source_id' => $schema->string()->description('Source UUID. Required for native updates and deletes.')->nullable(),
            'target' => $schema->string()->enum(['native'])->description('Choose the native store for a create. Omit source_id when using this.')->nullable(),
            'base_revision_id' => $schema->string()->description('Revision UUID required for native updates and deletes.')->nullable(),
            'restore_revision_id' => $schema->string()->description('For a native restore, the earlier revision to restore.')->nullable(),
            'base_content_hash' => $schema->string()->description('origin.content_hash of the item you read; required for a whole-file update or delete')->nullable(),
            'section_anchor' => $schema->string()->description('Edit only this section (update only); body is its new markdown')->nullable(),
            'frontmatter' => $schema->object()->description('Update only: frontmatter keys to set, null removes one (status, superseded_by, review_date, title, visibility, tags, …). Alone or with a body / section edit.')->nullable(),
            'base_section_hash' => $schema->string()->description('section_hash of the section you read; required with section_anchor unless base_content_hash is sent')->nullable(),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required(),
            'status' => $schema->string()->enum(['open', 'applied', 'rejected'])->required(),
            'case_result' => $schema->string()->enum(['added', 'already_recorded', 'at_capacity', 'unattributed'])->description('Lesson only. The result of the original submission on the canonical proposal.'),
            'action' => $schema->string()->enum(['create', 'update', 'delete', 'restore'])->required(),
            'stable_key' => $schema->string()->required(),
            'title' => $schema->string()->required(),
            'path' => $schema->string()->required(),
            'trust' => $schema->string()->enum(['untrusted', 'reference', 'authoritative'])->required(),
            'source_id' => $schema->string()->nullable()->required(),
            'base_content_hash' => $schema->string()->nullable()->required(),
            'section_anchor' => $schema->string()->nullable()->required(),
            'overlapping_open_proposals' => $schema->array()->items($schema->string())->required(),
            'review_url' => $schema->string()->description('Web review link for a native draft.'),
            'outcome' => $schema->string()->enum(['queued_for_review', 'applied_directly', 'applied_after_review', 'rejected_after_review'])->required(),
            'routing_reason' => $schema->string()->description('The store mode or reason the change went to review, including governing_requires_review and trust_increase_requires_review.')->required(),
            'keyword_indexing' => $schema->string()->enum(['ready']),
            'semantic_indexing' => $schema->string()->enum(['pending', 'disabled']),
            'revision_id' => $schema->string()->description('Published native revision.'),
            'documents' => $schema->array()->items($schema->object([
                'id' => $schema->string()->required(),
                'stable_key' => $schema->string()->required(),
                'path' => $schema->string()->required(),
                'status' => $schema->string()->enum(['open', 'applied', 'rejected'])->required(),
                'trust' => $schema->string()->enum(['untrusted', 'reference', 'authoritative'])->required(),
                'revision_id' => $schema->string(),
            ]))->description('Per-document results in submission order for a native batch.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $refusal = $this->writeGate->refusal($this->brain->apiKey(), $this->brain->perimeter(), 'mcp');
        if ($refusal !== null) {
            return Response::error($refusal->errorCode->mcpText($refusal->getMessage()));
        }

        if (array_key_exists('kind', $request->all())) {
            return $this->lesson($request);
        }

        if (array_key_exists('documents', $request->all())) {
            return $this->batch($request);
        }

        $validator = Validator::make($request->all(), (new ProposeBrainChangeRequest)->rules());

        if ($validator->fails()) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText($validator->errors()->first()));
        }

        try {
            $payload = ProposeBrainChangeData::fromInput($validator->validated());
            $perimeter = $this->brain->perimeter();
            if ($request->get('product_id') !== null) {
                $perimeter = app(AgentLessonTaskRecordService::class)->withinProduct($perimeter, $payload, $request->get('product_id'));
            }

            return $this->propose->execute(
                $perimeter,
                $this->brain->apiKey(),
                $payload,
                'mcp',
                prepareResult: fn (Proposal $proposal): ResponseFactory => Response::structured($this->queries->toProposedSummary($perimeter, $proposal)),
            );
        } catch (ContractException $exception) {
            return Response::error($exception->errorCode->mcpText($exception->getMessage()));
        }
    }

    private function lesson(Request $request): Response|ResponseFactory
    {
        try {
            $input = $request->all();
            // scope.product_id is the older spelling of product_id.
            $scopedId = is_array($input['scope'] ?? null) ? ($input['scope']['product_id'] ?? null) : null;
            $productId = $input['product_id'] ?? $scopedId;
            if ($scopedId !== null && $scopedId !== $productId) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'product_id and scope.product_id name different products. Send only product_id.');
            }
            $perimeter = app(AgentLessonService::class)->withinProduct($this->brain->perimeter(), $productId);
            app(AgentLessonService::class)->assertLessonFolder($perimeter);
            $lesson = AgentLessonData::fromInput(
                ['scope' => ['product_id' => $perimeter->scopeId], ...Arr::except($input, ['product_id', 'signal', 'occurrence_ref', 'session'])],
                app(AgentLessonTaskRecordService::class)->help($perimeter),
            );
            $signal = isset($input['signal']) || isset($input['occurrence_ref']) || isset($input['session'])
                ? AgentLessonSignalData::fromInput($input['signal'] ?? null, $input['occurrence_ref'] ?? null, $input['session'] ?? null)
                : null;
            $rawText = [$input['situation'], $input['what_happened'], $input['takeaway']];
            assert(is_string($rawText[0]) && is_string($rawText[1]) && is_string($rawText[2]));
            app(ProposalContentScreeningService::class)->assertSafe($rawText);
            app(ProposalContentScreeningService::class)->assertNoInlineCredentials($rawText);

            $header = trim((string) request()->header(IdempotencyKeyService::HEADER));
            $key = $header === '' ? null : app(IdempotencyKeyService::class)->canonicalKey($header);
            if ($header !== '' && $key === null) {
                throw new ContractException(ContractErrorCodeEnum::IdempotencyKeyInvalid, 'The Idempotency-Key must be a UUID.');
            }
            $idempotency = $key === null ? null : new IdempotencyKeyData($key, hash_hmac(
                'sha256', json_encode([
                    'lesson', $lesson->fields(), $rawText, ...($signal === null ? [] : [$signal->signal->value, $signal->taskReference, ...($signal->session === null ? [] : [$signal->session])]),
                ], JSON_THROW_ON_ERROR), (string) config('app.key'),
            ));

            $id = Str::uuid7()->toString();

            return $this->propose->execute(
                $perimeter,
                $this->brain->apiKey(),
                new ProposeBrainChangeData(
                    action: ProposalActionEnum::Create,
                    stableKey: $id,
                    title: AgentLessonService::TITLE,
                    path: AgentLessonService::path($id),
                    area: null,
                    body: AgentLessonService::SHELL,
                    sourceId: null,
                    target: 'native',
                ),
                'mcp',
                idempotency: $idempotency,
                prepareResult: fn (Proposal $proposal): ResponseFactory => Response::structured([
                    ...$this->queries->toProposedSummary($perimeter, $proposal),
                    ...($proposal->lesson_case_result === null ? [] : ['case_result' => $proposal->lesson_case_result]),
                ]),
                lesson: $lesson,
                signal: $signal,
            );
        } catch (LessonDraftRateLimitedException $exception) {
            request()->attributes->set(LessonDraftRateLimitedException::REQUEST_ATTRIBUTE, $exception->retryAfter);

            return Response::error($exception->errorCode->mcpText($exception->getMessage()));
        } catch (ContractException $exception) {
            return Response::error($exception->errorCode->mcpText($exception->getMessage()));
        }
    }

    private function batch(Request $request): Response|ResponseFactory
    {
        $arguments = $request->all();
        $validator = Validator::make($arguments, [
            'documents' => ['required', 'array', 'list', 'min:1', 'max:'.ProposeNativeBatchAction::MAX_DOCUMENTS],
        ]);
        if (count($arguments) !== 1 || $validator->fails()) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('Send only documents, a list of 1 to '.ProposeNativeBatchAction::MAX_DOCUMENTS.' native creates.'));
        }

        $documents = [];
        $rules = Arr::only((new ProposeBrainChangeRequest)->rules(), ['title', 'path', 'area', 'type', 'trust', 'severity', 'summary', 'rejected_options']);
        $rules['body'] = ['required', 'string'];
        foreach ($arguments['documents'] as $index => $input) {
            if (! is_array($input) || array_diff_key($input, $rules) !== []) {
                return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('documents.'.$index.' must be a document object with supported fields.'));
            }

            $document = Validator::make([...$input, 'action' => 'create'], $rules);
            if ($document->fails()) {
                return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('documents.'.$index.': '.$document->errors()->first()));
            }
            $documents[] = ProposeBrainChangeData::fromInput([...$document->validated(), 'action' => 'create', 'target' => 'native']);
        }
        assert($documents !== []);

        $header = trim((string) request()->header(IdempotencyKeyService::HEADER));
        $requestId = $header === '' ? null : app(IdempotencyKeyService::class)->canonicalKey($header);
        if ($header !== '' && $requestId === null) {
            return Response::error(ContractErrorCodeEnum::IdempotencyKeyInvalid->mcpText('The Idempotency-Key must be a UUID.'));
        }

        $perimeter = $this->brain->perimeter();

        try {
            return app(ProposeNativeBatchAction::class)->execute(
                $perimeter,
                $this->brain->apiKey(),
                $documents,
                $requestId,
                prepareResult: fn (array $proposals): ResponseFactory => Response::structured($this->queries->toBatchSummary($perimeter, $proposals)),
            );
        } catch (ContractException $exception) {
            return Response::error($exception->errorCode->mcpText($exception->getMessage()));
        }
    }
}
