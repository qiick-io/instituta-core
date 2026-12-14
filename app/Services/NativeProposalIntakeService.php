<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\ProposeBrainChangeData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalActionEnum;
use App\Exceptions\ContractException;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\Source;

/** Checks native proposal fields before they can become a stored draft. */
final class NativeProposalIntakeService
{
    private const int MAX_BODY_BYTES = 64 * 1024;

    private const int MAX_PATH_BYTES = 255;

    public function validate(#[\SensitiveParameter] ProposeBrainChangeData $payload, Source $source, ?Item $item): void
    {
        if ($source->getRawOriginal('ingest_state') !== 'active' || $source->getRawOriginal('content_state') !== 'visible') {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'No writable source is available for this destination.');
        }

        if ($payload->frontmatterChanges !== null) {
            throw new ContractException(ContractErrorCodeEnum::InvalidFrontmatter, 'Native proposals cannot change frontmatter.');
        }

        $this->assertBodySize($payload->body ?? '');

        if ($payload->action === ProposalActionEnum::Create) {
            $this->assertCreate($payload, $source);

            return;
        }

        if ($payload->sourceId === null) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Pass source_id for a native item.');
        }

        if ($payload->baseRevisionId === null) {
            throw new ContractException(ContractErrorCodeEnum::BaseRequired, 'Pass base_revision_id for a native item.');
        }

        if ($item === null || ! ItemRevision::query()->useWritePdo()->whereKey($payload->baseRevisionId)
            ->where('organisation_id', $item->organisation_id)->where('source_id', $source->id)
            ->where('item_id', $item->id)->where('binding_generation', 0)
            ->where('revision_generation', $item->getRawOriginal('revision_generation'))->whereNull('withdrawn_at')->exists()) {
            throw new ContractException(ContractErrorCodeEnum::StaleBase, 'The native item revision changed. Re-read the item before proposing.');
        }
    }

    public function assertBodySize(string $body): void
    {
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Native proposal Markdown must be at most 64 KiB.');
        }
    }

    private function assertCreate(ProposeBrainChangeData $payload, Source $source): void
    {
        if (strlen($payload->path) > self::MAX_PATH_BYTES
            || preg_match('~\A(?:[a-z0-9_-]+(?:\.[a-z0-9_-]+)*/)*[a-z0-9_-]+(?:\.[a-z0-9_-]+)*\.md\z~', $payload->path) !== 1
            || preg_match('~(?:\A|/)(?:con|prn|aux|nul|com[0-9]|lpt[0-9])(?:[./]|\z)~', $payload->path) === 1) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Native paths must be portable lowercase relative Markdown paths of at most 255 bytes.');
        }

        if (trim($payload->body ?? '') === '') {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A native create needs Markdown content.');
        }

        if (Item::query()->useWritePdo()->where('source_id', $source->id)->where('path', $payload->path)->exists()) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The proposal conflicts with the current destination.');
        }
    }
}
