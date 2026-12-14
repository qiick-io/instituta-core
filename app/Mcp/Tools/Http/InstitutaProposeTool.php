<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Actions\ProposeBrainChangeAction;
use App\Data\ProposeBrainChangeData;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Http\Requests\Api\ProposeBrainChangeRequest;
use App\Mcp\Support\HttpBrainContext;
use App\Services\BrainWriteGateService;
use App\Services\ProposalQueryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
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

/**
 * Submits a brain change for direct native publication or signed-in review.
 */
#[Name('instituta_propose')]
#[Description('Submit a brain change. Eligible native proposals publish immediately in Direct mode or with delegated publish access in Direct for publishers mode. Other proposals wait for a signed-in reviewer. Requires brain:write and an owner or member role. Updates and deletes send the version you read (base_content_hash, or section_anchor + base_section_hash for a one-section edit). Native updates and deletes also require base_revision_id. A stale base is refused.')]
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
        return [
            'action' => $schema->string()->description('create|update|delete|restore')->required(),
            'stable_key' => $schema->string()->description('Stable item key. Native creates generate a key.'),
            'title' => $schema->string()->description('Proposal title')->required(),
            'path' => $schema->string()->description('Repository-relative path')->required(),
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
            'status' => $schema->string()->enum(['open', 'applied'])->required(),
            'action' => $schema->string()->enum(['create', 'update', 'delete', 'restore'])->required(),
            'stable_key' => $schema->string()->required(),
            'title' => $schema->string()->required(),
            'path' => $schema->string()->required(),
            'trust' => $schema->string()->enum(['untrusted'])->required(),
            'source_id' => $schema->string()->nullable()->required(),
            'base_content_hash' => $schema->string()->nullable()->required(),
            'section_anchor' => $schema->string()->nullable()->required(),
            'overlapping_open_proposals' => $schema->array()->items($schema->string())->required(),
            'review_url' => $schema->string()->description('Web review link for a native draft.'),
            'revision_id' => $schema->string()->description('Published native revision.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $refusal = $this->writeGate->refusal($this->brain->apiKey(), $this->brain->perimeter(), 'mcp');
        if ($refusal !== null) {
            return Response::error($refusal->errorCode->mcpText($refusal->getMessage()));
        }

        $validator = Validator::make($request->all(), (new ProposeBrainChangeRequest)->rules());

        if ($validator->fails()) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText($validator->errors()->first()));
        }

        try {
            $proposal = $this->propose->execute(
                $this->brain->perimeter(),
                $this->brain->apiKey(),
                ProposeBrainChangeData::fromInput($validator->validated()),
                'mcp',
            );
        } catch (InvalidArgumentException $exception) {
            return Response::error(ContractException::codeOf($exception)->mcpText($exception->getMessage()));
        }

        return Response::structured($this->queries->toProposedSummary($this->brain->perimeter(), $proposal));
    }
}
