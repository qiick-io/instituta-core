<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Support\FrontmatterParser;
use App\Brain\Support\ManagedRuleBlocksService;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\VaultVersion;
use Illuminate\Support\Facades\DB;

/**
 * Closes the write loop (#199): after a sync, a materialised proposal whose change is now in
 * the source (its PR or branch was merged, or a person applied the local review) is marked
 * `merged`.
 *
 * The check compares content, not commits: a squash merge has a new commit, and a reviewer
 * may merge the change as proposed. If the reviewer edited it before merging, the proposal
 * stays `materialised` — it is not what was proposed any more.
 */
final class MergedProposalDetectorService
{
    public function __construct(
        private readonly FrontmatterParser $frontmatter = new FrontmatterParser,
    ) {}

    /**
     * @return int How many proposals were marked merged.
     */
    public function markMergedIn(Source $source, VaultVersion $vault): int
    {
        $waitingProposals = Proposal::query()
            ->where('source_id', $source->id)
            ->whereIn('materialisation_status', [
                ProposalMaterialisationStatusEnum::Materialised,
                ProposalMaterialisationStatusEnum::LocalReview,
            ])
            ->get();

        $mergedCount = 0;

        foreach ($waitingProposals as $proposal) {
            $item = Item::query()->where('source_id', $source->id)->where('path', $proposal->path)->first();

            if (! $this->isInSource($item, $proposal)) {
                continue;
            }

            $proposal->forceFill([
                'item_revision_id' => $item === null ? null : DB::table('vault_version_items')
                    ->where('vault_version_id', $vault->id)->where('item_id', $item->id)->value('item_revision_id'),
                'materialisation_status' => ProposalMaterialisationStatusEnum::Merged,
                'merged_at' => now(),
            ])->save();
            $mergedCount++;
        }

        return $mergedCount;
    }

    private function isInSource(?Item $item, Proposal $proposal): bool
    {
        if ($proposal->action === ProposalActionEnum::Delete) {
            return $item === null;
        }

        if ($item === null) {
            return false;
        }

        if (! $this->hasFrontmatterChanges($item, $proposal)) {
            return false;
        }

        // A frontmatter-only proposal changes no body (#219).
        if ($proposal->body === null || $proposal->body === '') {
            return true;
        }

        if ($proposal->section_anchor !== null) {
            /** @var ItemSection|null $section */
            $section = $item->sections()->where('anchor', $proposal->section_anchor)->first();

            return $section !== null && $section->markdown === rtrim($proposal->body ?? '');
        }

        if ($proposal->materialised_content_hash !== null) {
            return hash_equals($item->content_hash, $proposal->materialised_content_hash);
        }

        // Without a saved result, a managed proposal can match if it already contains the full file.
        $contents = $proposal->body;
        $wholeFileHash = ManagedRuleBlocksService::wholeFileHash($proposal->path, $contents);
        if ($wholeFileHash !== null) {
            return hash_equals($item->content_hash, $wholeFileHash);
        }

        // Ordinary documents use the body hash regardless of their frontmatter.
        $proposedBody = $this->frontmatter->parse(rtrim($contents, "\r\n")."\n")['body'];

        return hash_equals($item->content_hash, hash('sha256', $proposal->path."\n".$proposedBody));
    }

    /**
     * The item's indexed frontmatter carries every change of the proposal (#219): set keys equal,
     * removed keys absent.
     */
    private function hasFrontmatterChanges(Item $item, Proposal $proposal): bool
    {
        $frontmatter = $item->frontmatter ?? [];

        foreach ($proposal->frontmatter_changes ?? [] as $key => $value) {
            if ($value === null ? array_key_exists($key, $frontmatter) : ($frontmatter[$key] ?? null) != $value) {
                return false;
            }
        }

        return true;
    }
}
