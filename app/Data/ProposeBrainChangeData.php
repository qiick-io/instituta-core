<?php

declare(strict_types=1);

namespace App\Data;

use App\Brain\Data\RejectedOptionData;
use App\Enums\ProposalActionEnum;
use JsonSerializable;

/**
 * Validated payload for opening a brain write proposal.
 *
 * `baseContentHash` / `baseSectionHash` are the versions the author read (from `instituta_get`
 * / `instituta_get_section`); `sectionAnchor` turns an update into a one-section edit whose
 * body is that section's new markdown (#198).
 */
readonly class ProposeBrainChangeData implements JsonSerializable
{
    /** A typed summary is the statement agents receive, so it stays one short paragraph. */
    public const int MAX_SUMMARY_CHARACTERS = 1000;

    /** Fields added after batch retries were first stored. */
    private const array LATER_FIELDS = ['summary', 'rejectedOptions'];

    public function __construct(
        public ProposalActionEnum $action,
        public string $stableKey,
        public string $title,
        public string $path,
        public ?string $area,
        public ?string $body,
        public ?string $sourceId,
        public ?string $baseContentHash = null,
        public ?string $sectionAnchor = null,
        public ?string $baseSectionHash = null,
        /** @var array<string, mixed>|null Frontmatter keys to set (null removes) on update (#219). */
        public ?array $frontmatterChanges = null,
        public ?string $target = null,
        public ?string $baseRevisionId = null,
        public ?string $restoreRevisionId = null,
        public ?string $type = null,
        public ?string $trust = null,
        public ?string $severity = null,
        /** The statement of a new native rule or decision, instead of its first paragraph. */
        public ?string $summary = null,
        /** @var list<mixed>|null Rejected options of a native decision as sent. The action checks them with the format parser. */
        public ?array $rejectedOptions = null,
    ) {}

    /**
     * Batch retries compare a digest of this encoding, so fields added later are left out while they are unset.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return array_filter(get_object_vars($this), static fn (mixed $value, string $field): bool => $value !== null || ! in_array($field, self::LATER_FIELDS, true), ARRAY_FILTER_USE_BOTH);
    }

    /** The same change for the item its source and path resolved to. */
    public function forStableKey(string $stableKey): self
    {
        return new self(...[...get_object_vars($this), 'stableKey' => $stableKey]);
    }

    /**
     * The typed native fields. Rejected options are stored as the parser normalised them, and an empty list clears them.
     *
     * @return array{type?: string, trust?: string, severity?: string, summary?: string, rejected_options?: list<array<string, mixed>>}|null
     */
    public function nativeMetadata(): ?array
    {
        $fields = array_filter(['type' => $this->type, 'trust' => $this->trust, 'severity' => $this->severity, 'summary' => $this->summary], is_string(...));
        if ($this->rejectedOptions !== null) {
            $fields[RejectedOptionData::FIELD] = array_map(static fn (RejectedOptionData $option): array => $option->toArray(), RejectedOptionData::listFrom($this->rejectedOptions));
        }

        return $fields === [] ? null : $fields;
    }

    /** Whether the create-only classification fields are set. Rejected options may also come with an edit. */
    public function hasClassification(): bool
    {
        return array_diff_key($this->nativeMetadata() ?? [], [RejectedOptionData::FIELD => true]) !== [];
    }

    /** Canonicalize before checking grants, path collisions and erasure suppressions. */
    public function pathFor(bool $isNative): string
    {
        return $isNative && $this->action === ProposalActionEnum::Create ? strtolower($this->path) : $this->path;
    }

    /** Native creates without an explicit area use the scope's reserved Inbox. */
    public function areaFor(bool $isNative): ?string
    {
        return $this->area ?? ($isNative && $this->action === ProposalActionEnum::Create ? 'inbox' : null);
    }

    /** Identifies a native create's content without repeating it. Keyed, so the hash cannot confirm a guess of the text. */
    public function replayHash(): string
    {
        $metadata = $this->nativeMetadata();
        if ($metadata !== null) {
            ksort($metadata);
        }

        return hash_hmac('sha256', json_encode([$this->title, $this->pathFor(true), $this->areaFor(true), $metadata, $this->body], JSON_THROW_ON_ERROR), config()->string('app.key'));
    }

    /**
     * Builds the payload from validated REST input or MCP tool arguments (same keys).
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromInput(array $input): self
    {
        $optionalString = static fn (string $key): ?string => isset($input[$key]) && is_string($input[$key]) && $input[$key] !== ''
            ? $input[$key]
            : null;

        return new self(
            action: ProposalActionEnum::from((string) $input['action']),
            stableKey: $optionalString('stable_key') ?? '',
            title: (string) $input['title'],
            path: (string) $input['path'],
            area: $optionalString('area'),
            body: isset($input['body']) && is_string($input['body']) ? $input['body'] : null,
            sourceId: $optionalString('source_id'),
            baseContentHash: $optionalString('base_content_hash'),
            sectionAnchor: $optionalString('section_anchor'),
            baseSectionHash: $optionalString('base_section_hash'),
            frontmatterChanges: isset($input['frontmatter']) && is_array($input['frontmatter']) ? $input['frontmatter'] : null,
            target: $optionalString('target'),
            baseRevisionId: $optionalString('base_revision_id'),
            restoreRevisionId: $optionalString('restore_revision_id'),
            type: $optionalString('type'),
            trust: $optionalString('trust'),
            severity: $optionalString('severity'),
            // An explicit blank summary reaches the action, which refuses it instead of falling back to the first paragraph.
            summary: isset($input['summary']) && is_string($input['summary']) ? $input['summary'] : null,
            rejectedOptions: isset($input['rejected_options']) && is_array($input['rejected_options']) ? array_values($input['rejected_options']) : null,
        );
    }
}
