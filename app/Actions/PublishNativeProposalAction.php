<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\RuleSeverityEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Support\MarkdownStructureParser;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ItemChangeKindEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Exceptions\ContractException;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\ItemChange;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\AgentLessonService;
use App\Services\AgentLessonTaskRecordService;
use App\Services\NativeProposalIntakeService;
use App\Services\NativePublishingPolicyService;
use App\Services\ProposalContentScreeningService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Normalizer;

/** Publishes a single checked native proposal inside the caller's organisation transaction. */
final readonly class PublishNativeProposalAction
{
    /** Native documents refuse general frontmatter. Only these fields are typed, checked and kept. */
    private const array TYPED_FIELDS = ['summary'];

    public function __construct(
        private MarkdownStructureParser $markdown,
        private ProposalContentScreeningService $screening,
        private PublishVaultSnapshotAction $snapshots,
        private IndexNativeItemSectionsAction $index,
        private ActivityEventLoggerService $activity,
    ) {}

    public function execute(Proposal $proposal, Source $source, ?Item $current, ?string $reviewerId = null, ?string $note = null, ApiKey|User|null $directActor = null, ?string $lessonReviewHash = null, ?PerimeterData $reviewerPerimeter = null, ?bool $isLessonRemovingCheck = null, bool $isConfirmedReview = false): Proposal
    {
        // Callers hold the organisation and source locks shared with move acceptance and cutover.
        if ($source->scope_rewrite_id !== null) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The source is being moved. Re-read its scope and retry after the move finishes.');
        }

        $this->screening->assertNoInlineCredentials([(string) $note]);
        $lessons = app(AgentLessonService::class);
        $lesson = $lessons->forPublication($proposal, $source, $directActor === null ? $reviewerId : null, $lessonReviewHash, $reviewerPerimeter, $isConfirmedReview);
        $isCreate = $proposal->action === ProposalActionEnum::Create;
        $isDelete = $proposal->action === ProposalActionEnum::Delete;
        // Checked again here because a person may raise the document's trust while the upload waits for review.
        if ($proposal->ingest_metadata !== null && $current !== null && $current->trust_level !== TrustLevelEnum::Untrusted) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'An uploaded file can only replace an Evidence only document.');
        }
        $reviewedPolicy = $lesson !== null && $isCreate && $reviewerPerimeter !== null
            ? $lessons->assertReviewedContent($lesson, $lessonReviewHash, $reviewerPerimeter, $isLessonRemovingCheck, $note)
            : null;
        $restore = $proposal->action === ProposalActionEnum::Restore
            ? app(NativePublishingPolicyService::class)->restoreTarget($proposal, $source, $current)
            : null;
        $base = $restore['base'] ?? ($isCreate ? null : $this->base($proposal, $current));
        $target = $restore['target'] ?? null;
        $classification = $isCreate ? $proposal->frontmatter_changes : null;
        $type = $target?->getRawOriginal('type') ?? $classification['type'] ?? $current->type ?? 'note';
        $trust = $target?->getRawOriginal('trust_level') ?? $classification['trust'] ?? $current?->trust_level->value ?? TrustLevelEnum::Untrusted->value;
        $severity = $type === 'rule'
            ? ($target?->getRawOriginal('severity') ?? $classification['severity'] ?? $current->severity->value ?? RuleSeverityEnum::Must->value)
            : null;
        $area = $proposal->area ?? $current->area ?? 'inbox';
        $generation = $base === null ? 1 : (int) $base->getRawOriginal('revision_generation') + 1;
        $body = $isDelete ? null : $this->body($proposal, $base, $target);
        $structure = $body === null || $lesson !== null ? [] : $this->markdown->parse($body, $proposal->path)['sections'];
        $typedFields = $this->typedFields($classification, $current, $target);
        $item = $current ?? new Item;

        if ($current === null) {
            $item->forceFill([
                'id' => $base->item_id ?? Str::uuid7()->toString(),
                'organisation_id' => $source->organisation_id,
                'source_id' => $source->id,
                'company_id' => $source->company_id,
                'product_id' => $source->product_id,
                'stable_key' => $proposal->stable_key,
                'path' => $proposal->path,
                'visibility' => $source->default_visibility,
                'status' => ItemStatusEnum::Active,
            ]);
        }

        if ($body !== null) {
            $title = $target->metadata['item']['title'] ?? $proposal->title;
            $canonicalText = Normalizer::normalize(trim($body), Normalizer::FORM_C);
            if ($canonicalText === false) {
                throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Submit valid UTF-8 Markdown.');
            }

            $item->forceFill([
                'type' => $type,
                'trust_level' => $trust,
                'severity' => $severity,
                'title' => $title,
                'area' => $area,
                'summary' => $typedFields['summary'] ?? $this->markdown->firstParagraphSummary($body, fallback: $title),
                'frontmatter' => $typedFields === [] ? null : $typedFields,
                'content_hash' => hash('sha256', $proposal->path."\n".$body),
                'native_text_hash' => hash('sha256', $canonicalText),
                'token_estimate' => array_sum(array_map(static fn ($section): int => $section->tokenEstimate(), $structure)),
                'revision_generation' => $generation,
            ])->save();
        }

        // A newly published lesson is a citation shell, with no existing sections to remove.
        if ($lesson === null || ! $isCreate) {
            $this->index->execute($item, $structure);
        }

        $revision = $this->recordRevision($proposal, $item, $body, $generation, $target);
        if ($isDelete) {
            $lesson?->delete();
            $item->delete();
            WithdrawUnsupportedGapDraftsAction::afterRemoval();
        } elseif ($lesson !== null && $reviewerId !== null && $reviewedPolicy !== null) {
            $lesson->forceFill(['item_id' => $item->id, 'native_revision_id' => $revision->id]);
            $lessons->recordApproval($lesson, $reviewerId, $reviewedPolicy, $note, $reviewerPerimeter);
        }

        $vault = $this->snapshots->publishNativeRevision($source, $revision, $isDelete);
        ItemChange::query()->create([
            ...Arr::only($item->getAttributes(), ['organisation_id', 'source_id', 'company_id', 'product_id', 'stable_key', 'path', 'title', 'type', 'area', 'visibility', 'trust_level', 'status']),
            'item_id' => $item->id,
            'vault_version_id' => $vault->id,
            'from_revision_id' => $base?->id,
            'to_revision_id' => $revision->id,
            'kind' => match ($proposal->action) {
                ProposalActionEnum::Create => ItemChangeKindEnum::Created,
                ProposalActionEnum::Update => ItemChangeKindEnum::Updated,
                ProposalActionEnum::Delete => ItemChangeKindEnum::Removed,
                ProposalActionEnum::Restore => $current === null ? ItemChangeKindEnum::Created : ItemChangeKindEnum::Updated,
            },
            'changed_at' => now(),
        ]);

        $proposal->forceFill([
            'status' => ProposalStatusEnum::Accepted,
            'materialisation_status' => ProposalMaterialisationStatusEnum::Applied,
            'publication_method' => $reviewerId === null ? 'direct' : 'reviewed',
            'decided_by_principal_id' => $reviewerId,
            'decision_note' => $note,
            'decided_at' => now(),
            'materialised_at' => now(),
            'item_revision_id' => $revision->id,
            'body' => null,
            'replay_hash' => null,
        ])->save();

        if ($directActor !== null) {
            $this->activity->proposalPublishedDirectly($proposal, $revision, $directActor);
        }

        return $proposal;
    }

    /**
     * The typed fields a native document keeps as its frontmatter. A create takes them from the validated
     * proposal, an edit keeps the current ones and a restore copies those of the revision it restores.
     *
     * @param  array<string, mixed>|null  $classification
     * @return array<string, mixed>
     */
    private function typedFields(?array $classification, ?Item $current, ?ItemRevision $target): array
    {
        $fields = match (true) {
            $target !== null => json_decode((string) ($target->metadata['item']['frontmatter'] ?? 'null'), true, flags: JSON_THROW_ON_ERROR),
            $classification !== null => $classification,
            default => $current?->frontmatter,
        };

        return Arr::only(is_array($fields) ? $fields : [], self::TYPED_FIELDS);
    }

    private function base(Proposal $proposal, ?Item $item): ItemRevision
    {
        $base = $item === null || $proposal->base_revision_id === null ? null : ItemRevision::query()->useWritePdo()
            ->where('organisation_id', $item->organisation_id)->where('source_id', $item->source_id)
            ->where('item_id', $item->id)->where('binding_generation', 0)
            ->where('revision_generation', $item->getRawOriginal('revision_generation'))
            ->whereNull('withdrawn_at')->find($proposal->base_revision_id);

        if ($item === null || $item->path !== $proposal->path || $base === null || $item->content_hash !== $proposal->base_content_hash) {
            throw new ContractException(ContractErrorCodeEnum::StaleBase, 'The native item revision changed. Re-read the item before proposing.');
        }

        return $base;
    }

    private function body(Proposal $proposal, ?ItemRevision $base, ?ItemRevision $target): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", (string) ($target?->getRawOriginal('native_markdown') ?? $proposal->body ?? ''));
        if ($proposal->section_anchor !== null) {
            $body = $this->replaceSection($proposal, (string) $base?->getRawOriginal('native_markdown'), $body);
        }

        app(NativeProposalIntakeService::class)->assertBodySize($body);
        $title = $target->metadata['item']['title'] ?? $proposal->title;
        if (! is_string($title)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The native revision is no longer available for restore.');
        }
        $this->screening->assertSafe([$body, $title, $proposal->path, $proposal->area, $proposal->stable_key]);
        if (AgentLessonTaskRecordService::isTaskRecordPath($proposal->path)) {
            // The whole text, so a section edit, a restore or a draft from an earlier version cannot carry one in.
            $this->screening->assertTaskRecord([$body, $title, (string) $proposal->area], ! in_array($proposal->getRawOriginal('client_kind'), [null, 'web'], true));
        }

        return $body;
    }

    private function replaceSection(Proposal $proposal, string $previous, string $body): string
    {
        $lines = explode("\n", $previous);
        foreach ($this->markdown->parse($previous, $proposal->path)['sections'] as $section) {
            if ($section->anchor === $proposal->section_anchor && $section->startLine > 0
                && ItemSection::hashOf($section->markdown) === $proposal->base_section_hash) {
                array_splice($lines, $section->startLine - 1, $section->endLine - $section->startLine + 1, [rtrim($body), '']);

                return implode("\n", $lines);
            }
        }

        throw new ContractException(ContractErrorCodeEnum::StaleBase, 'The native item revision changed. Re-read the item before proposing.');
    }

    private function recordRevision(Proposal $proposal, Item $item, ?string $body, int $generation, ?ItemRevision $restoredFrom): ItemRevision
    {
        $identity = Arr::only($item->getAttributes(), ['organisation_id', 'source_id', 'company_id', 'product_id', 'stable_key', 'path', 'type', 'area', 'visibility', 'trust_level', 'status', 'severity']);
        $revision = (new ItemRevision)->forceFill([
            ...$identity,
            'item_id' => $item->id,
            'revision_generation' => $generation,
            'revision_hash' => hash('sha256', $proposal->id),
            'native_markdown' => $body,
            'native_action' => $proposal->action->value,
            'proposal_id' => $proposal->id,
            'restored_from_revision_id' => $restoredFrom?->id,
            'metadata' => [
                'item' => [...$identity, 'id' => $item->id, 'title' => $item->title, 'summary' => $item->summary, 'content_hash' => $item->content_hash, 'token_estimate' => $item->token_estimate,
                    'frontmatter' => $item->getAttributes()['frontmatter'] ?? null],
                'sections' => [],
                'tables' => [],
                'links' => [],
                ...($proposal->ingest_metadata === null ? [] : ['ingest' => $proposal->ingest_metadata]),
            ],
            'created_at' => now(),
        ]);
        $revision->save();

        $now = now();
        $record = ['organisation_id' => $item->organisation_id, 'source_id' => $item->source_id];
        DB::table('source_external_records')->upsert([[
            ...$record,
            'id' => Str::uuid7()->toString(),
            'record_kind' => 'item',
            'external_key' => hash('sha256', $item->id),
            'location_key' => hash('sha256', $item->path),
            'item_id' => $item->id,
            'state' => $body === null ? 'deleted' : 'active',
            'deleted_at' => $body === null ? $now : null,
            'metadata' => '{}',
            'acl_source' => 'local',
            'acl_state' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['source_id', 'record_kind', 'external_key'], ['state', 'deleted_at', 'updated_at']);
        $recordId = DB::table('source_external_records')->where($record)->where('record_kind', 'item')->where('external_key', hash('sha256', $item->id))->value('id');
        DB::table('source_revision_records')->insert([
            ...$record, 'record_id' => $recordId, 'revision_id' => $revision->id,
            'id' => Str::uuid7()->toString(), 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $revision;
    }
}
