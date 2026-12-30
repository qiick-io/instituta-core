<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Support\FrontmatterParser;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalRiskEnum;
use App\Enums\ProposalRiskReasonEnum as Reason;
use App\Enums\ReviewBlockEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Proposal;
use App\Models\ProposalCitation;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterQueryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Normalizer;

/**
 * Describes an open proposal from its diff and the stored records (#784). Nothing the proposer
 * wrote is used as the description: proposed text appears only as changed text, and anything the
 * server cannot classify is high risk. Computed on every read, without a model.
 *
 * @phpstan-type DiffLine array{type: 'same'|'added'|'removed', text: string}
 * @phpstan-type Facts array{action: string, item_id: string|null, path: string, section_anchor: string|null, current_title: string|null, lines_added: int, lines_removed: int, headings: list<string>, fields: list<array{field: string, value: string|null}>, first_lines: list<DiffLine>, sources: list<array{item_id: string, source_id: string, title: string, path: string, anchor: string, revision_id: string|null, has_changed: bool}>, before: array{visibility: string, trust: string, governing: bool}|null, after: array{visibility: string, trust: string, governing: bool}|null, links: list<string>, commands: list<string>, reasons: list<Reason>, section_title: string|null, overlapping: list<string>, digest: string, lines: list<DiffLine>, is_comparable: bool}
 * @phpstan-type Summary array{action: string, item_id: string|null, path: string, section_anchor: string|null, current_title: string|null, sentence: string, what_changes: array{lines_added: int, lines_removed: int, headings: list<string>, fields: list<array{field: string, value: string|null}>, first_lines: list<DiffLine>}, from_sources: list<array{item_id: string, source_id: string, title: string, path: string, anchor: string, revision_id: string|null, has_changed: bool}>, effect: string, audience: array{scope_type: string, scope_id: string, is_shared: bool, before: string|null, after: string|null}, authority: array{before: array{trust: string, governing: bool}|null, after: array{trust: string, governing: bool}|null}, added_links: array{total: int, items: list<string>}, added_commands: array{total: int, items: list<string>}, submitted_by: array{person: string|null, key_name: string|null, client: string|null}, submitted_at: string|null, risk: string, risk_reasons: list<string>, digest: string, documents: list<array{proposal_id: string, path: string, fields: list<array{field: string, value: string|null}>, risk: string, risk_reasons: list<string>, lines_added: int}>, overlapping_open_proposals: list<string>}
 */
final readonly class ProposalSummaryService
{
    /** Part of every digest: a decision set never survives a change to what the summary checks. */
    private const int VERSION = 2;

    private const int MAX_TEXT = 160;

    /** A longer metadata value is not shown completely, so its proposal is reviewed on its own page. */
    private const int MAX_FIELD_TEXT = 1000;

    private const int MAX_FIRST_LINES = 3;

    private const int MAX_LISTED = 10;

    /** A longer new note is not low risk. */
    private const int MAX_LOW_RISK_LINES = 40;

    /** Metadata that only labels a document. Any other changed key can alter what the document does. */
    private const array LABEL_KEYS = ['title', 'summary', 'description', 'tags', 'aliases', 'date', 'created', 'updated', 'decision_date', 'review_date'];

    public function __construct(
        private BrainPerimeterQueryService $perimeters,
        private ProposalQueryService $proposals,
        private ProposalDiffService $diffs,
        private ProposalTextScanService $scan,
        private FrontmatterParser $frontmatter,
    ) {}

    /**
     * Summaries by review entry. An entry with a document outside the perimeter is left out.
     *
     * @param  Collection<int, Proposal>  $entries  Open review entries, already checked against the perimeter.
     * @return array<string, Summary>
     */
    public function describe(PerimeterData $perimeter, Collection $entries): array
    {
        return array_map(static fn (array $described): array => $described['summary'], $this->withLines($perimeter, $entries));
    }

    /**
     * @param  Collection<int, Proposal>  $entries
     * @return array<string, array{summary: Summary, files: list<array{path: string, is_comparable: bool, lines: list<DiffLine>}>}>
     */
    public function withLines(PerimeterData $perimeter, Collection $entries): array
    {
        $documents = $entries->mapWithKeys(fn (Proposal $entry): array => [$entry->id => $entry->batch_id === null
            ? new Collection([$entry])
            : $this->proposals->batchDocuments($perimeter, $entry)])->filter();
        /** @var Collection<int, Proposal> $all */
        $all = $documents->flatten(1)->values();
        $sources = Source::query()->useWritePdo()->whereKey($all->pluck('source_id')->filter()->unique()->all())->get()->keyBy('id');
        $items = $this->visibleItems($perimeter, $all);
        $citations = $this->citations($perimeter, $all);
        $overlapping = $this->proposals->overlapping($perimeter, $all);

        $described = [];
        foreach ($entries as $entry) {
            $batch = $documents->get($entry->id);
            if ($batch === null) {
                continue;
            }

            $source = $sources->get($entry->source_id ?? '');
            $facts = array_map(fn (Proposal $document): array => $this->facts(
                $perimeter, $document, $source, $items, $citations[$document->id] ?? [], $overlapping[$document->id] ?? [],
            ), array_values($batch->all()));
            $described[$entry->id] = [
                'summary' => $this->summary($entry, $source, array_values($batch->all()), $facts),
                'files' => array_map(fn (array $fact): array => [
                    'path' => $fact['path'], 'is_comparable' => $fact['is_comparable'], 'lines' => $this->diffs->visibleLines($fact['lines']),
                ], $facts),
            ];
        }

        return $described;
    }

    /**
     * Nobody decides from a list on a change that the list cannot show completely.
     *
     * @param  list<array{path: string, is_comparable: bool, lines: list<DiffLine>}>  $files
     */
    public static function blockIncomplete(?ReviewBlockEnum $block, array $files): ?ReviewBlockEnum
    {
        $isComplete = $files !== [] && array_filter($files, static fn (array $file): bool => ! $file['is_comparable']) === [];

        return $isComplete || $block === ReviewBlockEnum::Permission ? $block : ReviewBlockEnum::ChangeUnavailable;
    }

    /**
     * What explains a proposal to someone who may not review it: no proposed text.
     *
     * @param  Summary  $summary
     * @return Summary
     */
    public static function withoutChangedText(array $summary): array
    {
        $summary['what_changes'] = [...$summary['what_changes'], 'headings' => [], 'fields' => [], 'first_lines' => []];
        $summary['added_links']['items'] = [];
        $summary['added_commands']['items'] = [];
        $summary['documents'] = array_map(static fn (array $document): array => [...$document, 'fields' => []], $summary['documents']);

        return $summary;
    }

    /**
     * The risk of open entries by ID. Lessons are left out: they have their own review.
     *
     * @param  list<string>  $entryIds  Entries the perimeter may read.
     * @return array<string, string>
     */
    public function risks(PerimeterData $perimeter, array $entryIds): array
    {
        $entries = Proposal::query()->useWritePdo()->whereKey($entryIds)->open()->with(['apiKey.creator', 'proposedByPrincipal'])->get()->toBase()
            ->reject(static fn (Proposal $entry): bool => AgentLessonService::isReservedPath($entry->path))->values();

        return array_map(static fn (array $summary): string => $summary['risk'], $this->describe($perimeter, $entries));
    }

    /**
     * Items the proposals change or whose path they would take, by source and stable key and by source and path.
     *
     * @param  Collection<int, Proposal>  $documents
     * @return Collection<string, Item>
     */
    private function visibleItems(PerimeterData $perimeter, Collection $documents): Collection
    {
        if ($documents->isEmpty()) {
            return new Collection;
        }

        // Two indexed reads: an OR over both columns would scan the source.
        $sourceIds = $documents->pluck('source_id')->filter()->unique()->values()->all();
        $named = static fn (string $column): Builder => Item::query()->useWritePdo()->whereIn('source_id', $sourceIds)
            ->whereIn($column, $documents->pluck($column)->unique()->values()->all())->select('id');
        $ids = $named('path')->union($named('stable_key'))->pluck('id')->all();
        $items = $ids === [] ? new Collection : $this->perimeters->restrict(Item::query(), $perimeter, recordIds: array_values($ids))->get()->toBase();

        return $items->flatMap(static fn (Item $item): array => [
            $item->source_id.'|path|'.$item->path => $item,
            $item->source_id.'|key|'.$item->stable_key => $item,
        ]);
    }

    /**
     * The checked quotes of gap drafts and whether each section still has the text it was checked against.
     *
     * @param  Collection<int, Proposal>  $documents
     * @return array<string, list<array{item_id: string, source_id: string, title: string, path: string, anchor: string, revision_id: string|null, has_changed: bool, pin: list<string|null>}>>
     */
    private function citations(PerimeterData $perimeter, Collection $documents): array
    {
        $citations = ProposalCitation::query()->useWritePdo()->whereIn('proposal_id', $documents->pluck('id')->all())->orderBy('id')->get();
        if ($citations->isEmpty()) {
            return [];
        }

        $itemIds = array_values($citations->map(static fn (ProposalCitation $citation): string => $citation->item_id)->unique()->all());
        $items = $this->perimeters->restrict(Item::query(), $perimeter, recordIds: $itemIds)->get()->keyBy('id');
        $sections = ItemSection::query()->useWritePdo()->whereIn('item_id', $itemIds)->whereIn('anchor', $citations->pluck('anchor')->unique()->values()->all())
            ->get(['id', 'item_id', 'anchor', 'markdown'])->keyBy(static fn (ItemSection $section): string => $section->item_id.'#'.$section->anchor);

        $described = [];
        foreach ($citations as $citation) {
            $item = $items->get($citation->item_id);
            $currentHash = $item === null ? null : ItemSection::hashOf($sections->get($citation->item_id.'#'.$citation->anchor)?->markdown);
            $described[$citation->proposal_id][] = [
                'item_id' => $citation->item_id,
                'source_id' => $item->source_id ?? '',
                'title' => $this->scan->visible($item->title ?? '', self::MAX_TEXT),
                'path' => $this->scan->visible($item->path ?? '', self::MAX_TEXT),
                'anchor' => $this->scan->visible($citation->anchor, self::MAX_TEXT),
                'revision_id' => $citation->item_revision_id,
                'has_changed' => $currentHash !== $citation->section_hash,
                'pin' => [$citation->section_hash, $currentHash, $citation->quote],
            ];
        }

        return $described;
    }

    /**
     * @param  Collection<string, Item>  $items
     * @param  list<array{item_id: string, source_id: string, title: string, path: string, anchor: string, revision_id: string|null, has_changed: bool, pin: list<string|null>}>  $citations
     * @param  list<string>  $overlapping
     * @return Facts
     */
    private function facts(PerimeterData $perimeter, Proposal $proposal, ?Source $source, Collection $items, array $citations, array $overlapping): array
    {
        $isCreate = $proposal->action === ProposalActionEnum::Create;
        $occupant = $items->get($proposal->source_id.'|path|'.$proposal->path);
        $item = $isCreate ? null : $items->get($proposal->source_id.'|key|'.$proposal->stable_key);
        $isNative = $source?->provider === SourceProviderEnum::Native;
        $isMissing = ! $isCreate && $item === null && $proposal->action !== ProposalActionEnum::Restore;
        $diff = $isMissing || $source === null ? null : $this->diffs->forProposal($proposal, $perimeter, $item);
        $lines = $diff['lines'] ?? [];
        $restored = $proposal->action === ProposalActionEnum::Restore ? $this->restoredRevision($perimeter, $proposal) : null;
        $isComparable = $diff !== null && ! $diff['is_too_large'] && ($proposal->action !== ProposalActionEnum::Restore || $restored !== null);

        $added = array_values(array_map(static fn (array $line): string => $line['text'], array_filter($lines, static fn (array $line): bool => $line['type'] === 'added')));
        $changed = array_values(array_filter($lines, static fn (array $line): bool => $line['type'] !== 'same'));
        $links = $this->scan->newLinks($diff['current'] ?? '', $diff['proposed'] ?? '');
        $commands = $this->scan->newCommands($lines);
        [$fields, $isMetadataReadable] = $this->changedFields($proposal, $item, $isNative);
        $statementFields = $this->keptStatement($proposal, $item, $restored, $isNative, $fields);
        [$visibleFields, $isMetadataComplete] = $this->visibleFields([...$fields, ...$statementFields]);
        $statement = $fields['summary'] ?? $statementFields['summary_kept'] ?? $statementFields['summary_restored'] ?? null;
        $proposedBody = $this->frontmatter->parse($diff['proposed'] ?? '')['body'];
        if ($proposal->section_anchor !== null && $item !== null && is_string($statement)) {
            $proposedBody .= "\n".$item->sections()->where('anchor', '<>', $proposal->section_anchor)->orderBy('position')->pluck('markdown')->implode("\n");
        }

        $before = $item === null ? null : [
            'visibility' => $item->visibility->value, 'trust' => $item->trust_level->value, 'governing' => $this->governs($item),
        ];
        $after = $proposal->action === ProposalActionEnum::Delete ? null : $this->after($proposal, $source, $item, $restored, $fields, $isNative);
        $keys = array_keys($fields);
        $hasHeading = $proposal->section_anchor !== null && preg_match('/^#{1,6}\s+(.+)$/m', $diff['current'] ?? '', $heading) === 1;

        $reasons = [
            Reason::Governing->value => ($before['governing'] ?? false) || ($after['governing'] ?? false),
            Reason::Authoritative->value => in_array(TrustLevelEnum::Authoritative->value, [$before['trust'] ?? null, $after['trust'] ?? null], true),
            Reason::ClassificationChanged->value => array_diff($keys, [...self::LABEL_KEYS, 'visibility', 'area', ...($isCreate ? ['type', ...($isNative ? ['trust'] : [])] : [])]) !== []
                || ($isCreate && in_array($fields['type'] ?? null, ['rule', 'decision'], true))
                || ($restored !== null && $item !== null && ($restored->getRawOriginal('type') !== $item->type || $restored->getRawOriginal('trust_level') !== $item->trust_level->value)),
            Reason::VisibilityChanged->value => array_key_exists('visibility', $fields) || ($before !== null && $after !== null && $before['visibility'] !== $after['visibility']),
            Reason::AreaChanged->value => array_key_exists('area', $fields),
            Reason::Deletes->value => $proposal->action === ProposalActionEnum::Delete,
            Reason::Restores->value => $proposal->action === ProposalActionEnum::Restore,
            Reason::HiddenCharacters->value => $this->hasHidden([$proposal->title, $proposal->path, $proposal->area, $proposal->section_anchor, $statement, json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '', ...$added]),
            Reason::SummaryNotInBody->value => is_string($statement) && ($after['governing'] ?? false)
                && ! str_contains($this->normaliseStatementText($proposedBody), $this->normaliseStatementText($statement)),
            Reason::Commands->value => $commands !== [],
            Reason::EmbeddedContent->value => $this->scan->hasEmbeddedContent($added),
            Reason::CitationChanged->value => array_filter($citations, static fn (array $citation): bool => $citation['has_changed']) !== [],
            Reason::BaseChanged->value => $isMissing || ($item !== null && $this->hasBaseChanged($proposal, $item, $isNative)),
            Reason::PathTaken->value => $isCreate && $occupant !== null,
            Reason::OverlappingProposal->value => $overlapping !== [],
            Reason::ChangeUnavailable->value => ! $isComparable || $diff['is_large'] || ! $isMetadataReadable || ! $isMetadataComplete,
            Reason::NewLinks->value => $links !== [],
            Reason::UpdatesExisting->value => $proposal->action === ProposalActionEnum::Update,
            Reason::NoVerifiedSource->value => $isCreate && $citations === [],
            Reason::OtherType->value => $isCreate && ! in_array($fields['type'] ?? 'note', ['note', 'rule', 'decision'], true),
            Reason::LongDocument->value => $isCreate && count($added) > self::MAX_LOW_RISK_LINES,
        ];

        return [
            'action' => $proposal->action->value,
            'item_id' => $item?->id,
            'path' => $this->scan->visible($proposal->path),
            'section_anchor' => $proposal->section_anchor === null ? null : $this->scan->visible($proposal->section_anchor),
            'current_title' => $item === null ? null : $this->scan->visible($item->title, self::MAX_TEXT),
            'lines_added' => count($added),
            'lines_removed' => count($changed) - count($added),
            'headings' => $this->headings($lines),
            'fields' => $visibleFields,
            'first_lines' => array_map(fn (array $line): array => ['type' => $line['type'], 'text' => $this->scan->visible($line['text'], self::MAX_TEXT)],
                array_slice(array_values(array_filter($changed, static fn (array $line): bool => trim($line['text']) !== '')), 0, self::MAX_FIRST_LINES)),
            'sources' => array_map(static function (array $citation): array {
                unset($citation['pin']);

                return $citation;
            }, $citations),
            'before' => $before,
            'after' => $after,
            'links' => $links,
            'commands' => $commands,
            'reasons' => array_map(Reason::from(...), array_keys(array_filter($reasons))),
            // The stored heading: the proposed one is only changed text.
            'section_title' => $hasHeading ? $this->scan->visible(trim($heading[1]), self::MAX_TEXT) : null,
            'overlapping' => $overlapping,
            'digest' => $this->digest($proposal, $source, $item, $restored, $citations),
            'lines' => $lines,
            'is_comparable' => $isComparable && $isMetadataComplete,
        ];
    }

    /** Compare visible wording across line wraps, casing and canonically equivalent Unicode. */
    private function normaliseStatementText(string $text): string
    {
        $normalised = Normalizer::normalize(mb_scrub($text, 'UTF-8'));

        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($normalised === false ? $text : $normalised)) ?? '');
    }

    private function restoredRevision(PerimeterData $perimeter, Proposal $proposal): ?ItemRevision
    {
        return $proposal->restore_revision_id === null ? null
            : $this->perimeters->restrict(ItemRevision::query(), $perimeter, recordIds: [$proposal->restore_revision_id])
                ->where('organisation_id', $proposal->organisation_id)->where('source_id', $proposal->source_id)->first();
    }

    /**
     * The typed statement an edit keeps or a restore brings back. Agents receive it instead of the text, so the
     * reviewer sees it although the proposal does not change it. It is shown only, and is not a changed field.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, string>
     */
    private function keptStatement(Proposal $proposal, ?Item $item, ?ItemRevision $restored, bool $isNative, array $fields): array
    {
        if (! $isNative || array_key_exists('summary', $fields)) {
            return [];
        }

        $statement = match ($proposal->action) {
            ProposalActionEnum::Update => $item?->frontmatter['summary'] ?? null,
            ProposalActionEnum::Restore => json_decode((string) ($restored?->metadata['item']['frontmatter'] ?? 'null'), true)['summary'] ?? null,
            default => null,
        };

        return is_string($statement) ? [$proposal->action === ProposalActionEnum::Update ? 'summary_kept' : 'summary_restored' => $statement] : [];
    }

    /**
     * Metadata the proposal sets, with null for a removed key, and whether the server could read all of it.
     *
     * @return array{array<string, mixed>, bool}
     */
    private function changedFields(Proposal $proposal, ?Item $item, bool $isNative): array
    {
        $fields = $proposal->frontmatter_changes ?? [];
        if ($proposal->area !== null && $item !== null && $proposal->area !== $item->area) {
            $fields['area'] = $proposal->area;
        }
        if ($isNative && in_array($proposal->action, [ProposalActionEnum::Create, ProposalActionEnum::Update], true) && $proposal->title !== $item?->title) {
            $fields['title'] = $proposal->title;
        }

        // A repository file carries its own metadata. A section edit cannot reach it.
        if ($isNative || $proposal->section_anchor !== null || ! str_starts_with(ltrim($proposal->body ?? ''), '---')) {
            return [$fields, true];
        }

        $parsed = $this->frontmatter->parse(ltrim((string) $proposal->body));
        $current = array_diff_key($item->frontmatter ?? [], ['observations' => true, Item::TAGS_KEY => true]);
        foreach ([...$parsed['frontmatter'], ...array_fill_keys(array_keys(array_diff_key($current, $parsed['frontmatter'])), null)] as $key => $value) {
            if (json_encode($value) !== json_encode($current[$key] ?? null)) {
                $fields[$key] ??= $value;
            }
        }

        return [$fields, ! $parsed['parse_error'] && $parsed['frontmatter'] !== []];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{visibility: string, trust: string, governing: bool}
     */
    private function after(Proposal $proposal, ?Source $source, ?Item $item, ?ItemRevision $restored, array $fields, bool $isNative): array
    {
        $requestedVisibility = is_string($fields['visibility'] ?? null) ? $fields['visibility'] : null;
        $requestedType = is_string($fields['type'] ?? null) ? strtolower(trim($fields['type'])) : null;
        $trust = match (true) {
            $restored !== null => (string) $restored->getRawOriginal('trust_level'),
            $item !== null => $item->trust_level->value,
            $isNative => is_string($fields['trust'] ?? null) ? $fields['trust'] : TrustLevelEnum::Untrusted->value,
            // A repository document takes the trust of its source.
            default => ($source->trust_level ?? TrustLevelEnum::Untrusted)->value,
        };
        $type = $requestedType ?? ($restored === null ? $item?->type : $restored->getRawOriginal('type'));

        return [
            'visibility' => $requestedVisibility ?? ($item->visibility ?? $source->default_visibility ?? VisibilityEnum::Internal)->value,
            'trust' => $trust,
            'governing' => $trust === TrustLevelEnum::Authoritative->value
                && (in_array($type, ['rule', 'decision'], true) || isset($fields['severity']) || ($item !== null && $this->governs($item))),
        ];
    }

    private function governs(Item $item): bool
    {
        return $item->trust_level === TrustLevelEnum::Authoritative
            && (in_array($item->type, ['rule', 'decision'], true) || SectionRetrievalService::isRule($item));
    }

    private function hasBaseChanged(Proposal $proposal, Item $item, bool $isNative): bool
    {
        if ($proposal->path !== $item->path) {
            return true;
        }

        if ($proposal->section_anchor !== null && ! $isNative) {
            return ItemSection::hashOf($item->sections()->where('anchor', $proposal->section_anchor)->value('markdown')) !== $proposal->base_section_hash;
        }

        return $proposal->action !== ProposalActionEnum::Restore && $proposal->base_content_hash !== $item->content_hash;
    }

    /** @param list<string|null> $texts */
    private function hasHidden(array $texts): bool
    {
        return array_any($texts, fn (?string $text): bool => $text !== null && $this->scan->hasHiddenMarkup($text));
    }

    /**
     * @param  list<DiffLine>  $lines
     * @return list<string>
     */
    private function headings(array $lines): array
    {
        $heading = null;
        $touched = [];
        foreach ($lines as $line) {
            if (preg_match('/\A#{1,6}\s+(.+)\z/', $line['text'], $match) === 1) {
                $heading = $this->scan->visible(trim($match[1]), self::MAX_TEXT);
            }
            if ($line['type'] !== 'same' && $heading !== null && trim($line['text']) !== '') {
                $touched[$heading] = true;
            }
        }

        return array_slice(array_map(strval(...), array_keys($touched)), 0, self::MAX_LISTED);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{list<array{field: string, value: string|null}>, bool} The values, and whether each is complete.
     */
    private function visibleFields(array $fields): array
    {
        $visible = [];
        $isComplete = true;
        foreach ($fields as $field => $value) {
            $text = is_string($value) ? $value : (json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '');
            $shown = $this->scan->visible($text, self::MAX_FIELD_TEXT);
            $isComplete = $isComplete && $shown === $this->scan->visible($text);
            $visible[] = ['field' => $this->scan->visible((string) $field, self::MAX_TEXT), 'value' => $value === null ? null : $shown];
        }

        return [$visible, $isComplete];
    }

    /**
     * Everything the decision depends on that does not depend on the reader: the exact change, its
     * base, the current content and policy, and the evidence.
     *
     * @param  list<array{item_id: string, anchor: string, pin: list<string|null>}>  $citations
     */
    private function digest(Proposal $proposal, ?Source $source, ?Item $item, ?ItemRevision $restored, array $citations): string
    {
        $raw = static fn (Proposal|Source|Item|ItemRevision|null $record, array $columns): ?array => $record === null ? null
            : array_map(static fn (string $column): string => (string) (is_bool($value = $record->getRawOriginal($column)) ? (int) $value : $value), $columns);

        return hash('sha256', serialize([
            self::VERSION,
            $raw($proposal, ['id', 'batch_id', 'source_id', 'scope_type', 'scope_id', 'action', 'stable_key', 'title', 'path', 'area', 'body', 'frontmatter_changes',
                'section_anchor', 'base_content_hash', 'base_section_hash', 'base_revision_id', 'restore_revision_id']),
            $raw($source, ['id', 'provider', 'trust_level', 'default_visibility', 'is_shared', 'company_id', 'product_id']),
            $raw($item, ['id', 'path', 'stable_key', 'content_hash', 'revision_generation', 'title', 'type', 'area', 'trust_level', 'severity', 'visibility', 'status',
                'superseded_by', 'effective_date', 'resolution_key', 'frontmatter']),
            $raw($restored, ['id', 'type', 'area', 'trust_level', 'severity', 'visibility', 'native_markdown']),
            array_map(static fn (array $citation): array => [$citation['item_id'], $citation['anchor'], ...$citation['pin']], $citations),
        ]));
    }

    /**
     * One description of a review entry. A batch adds up its documents and takes their highest risk.
     *
     * @param  list<Proposal>  $documents
     * @param  list<Facts>  $facts
     * @return Summary
     */
    private function summary(Proposal $entry, ?Source $source, array $documents, array $facts): array
    {
        $isBatch = $entry->batch_id !== null;
        $first = $facts[0];
        $reasons = array_values(array_filter(Reason::cases(), static fn (Reason $reason): bool => array_filter($facts, static fn (array $fact): bool => in_array($reason, $fact['reasons'], true)) !== []));
        $risk = self::riskOf($reasons);
        $links = array_values(array_unique(array_merge(...array_column($facts, 'links'))));
        $commands = array_merge(...array_column($facts, 'commands'));
        $sources = array_merge(...array_column($facts, 'sources'));
        $effect = $source?->provider === SourceProviderEnum::Native ? 'publishes_in_instituta' : 'opens_repository_change';
        $entry->loadMissing(['proposedByPrincipal', 'apiKey.creator']);
        $person = $entry->apiKey === null ? $entry->proposedByPrincipal?->name : $entry->apiKey->creator?->name;

        return [
            'action' => $entry->action->value,
            'item_id' => $isBatch ? null : $first['item_id'],
            'path' => $first['path'],
            'section_anchor' => $first['section_anchor'],
            'current_title' => $isBatch ? null : $first['current_title'],
            'sentence' => $this->sentence($entry, $facts, $sources, $risk, $reasons),
            'what_changes' => [
                'lines_added' => array_sum(array_column($facts, 'lines_added')),
                'lines_removed' => array_sum(array_column($facts, 'lines_removed')),
                'headings' => array_slice(array_values(array_unique(array_merge(...array_column($facts, 'headings')))), 0, self::MAX_LISTED),
                'fields' => $isBatch ? [] : $first['fields'],
                'first_lines' => array_slice(array_merge(...array_column($facts, 'first_lines')), 0, self::MAX_FIRST_LINES),
            ],
            'from_sources' => $sources,
            'effect' => $effect,
            'audience' => [
                'scope_type' => ($source->scope_type ?? $entry->scope_type)->value,
                'scope_id' => $source?->scopeId() ?? $entry->scope_id,
                'is_shared' => $source->is_shared ?? false,
                'before' => $first['before']['visibility'] ?? null,
                'after' => $first['after']['visibility'] ?? null,
            ],
            'authority' => [
                'before' => $first['before'] === null ? null : ['trust' => $first['before']['trust'], 'governing' => $first['before']['governing']],
                'after' => $first['after'] === null ? null : [
                    'trust' => in_array(Reason::Authoritative, $reasons, true) && $isBatch ? TrustLevelEnum::Authoritative->value : $first['after']['trust'],
                    'governing' => $isBatch ? in_array(Reason::Governing, $reasons, true) : $first['after']['governing'],
                ],
            ],
            'added_links' => $this->listed($links),
            'added_commands' => $this->listed($commands),
            'submitted_by' => [
                'person' => $person === null ? null : $this->scan->visible($person, self::MAX_TEXT),
                'key_name' => $entry->apiKey === null ? null : $this->scan->visible($entry->apiKey->name, self::MAX_TEXT),
                'client' => $entry->getRawOriginal('client_kind'),
            ],
            'submitted_at' => $entry->created_at?->toIso8601String(),
            'risk' => $risk->value,
            'risk_reasons' => array_column($reasons, 'value'),
            'digest' => $isBatch ? hash('sha256', serialize([self::VERSION, $entry->batch_id, array_column($facts, 'digest')])) : $first['digest'],
            'documents' => $isBatch ? array_map(static fn (Proposal $document, array $fact): array => [
                'proposal_id' => $document->id,
                'path' => $fact['path'],
                'fields' => $fact['fields'],
                'risk' => self::riskOf($fact['reasons'])->value,
                'risk_reasons' => array_column($fact['reasons'], 'value'),
                'lines_added' => $fact['lines_added'],
            ], $documents, $facts) : [],
            'overlapping_open_proposals' => array_values(array_unique(array_merge(...array_column($facts, 'overlapping')))),
        ];
    }

    /** @param list<Reason> $reasons */
    private static function riskOf(array $reasons): ProposalRiskEnum
    {
        $risks = array_map(static fn (Reason $reason): ProposalRiskEnum => $reason->risk(), $reasons);

        return match (true) {
            in_array(ProposalRiskEnum::High, $risks, true) => ProposalRiskEnum::High,
            $risks !== [] => ProposalRiskEnum::Medium,
            default => ProposalRiskEnum::Low,
        };
    }

    /**
     * @param  list<string>  $texts
     * @return array{total: int, items: list<string>}
     */
    private function listed(array $texts): array
    {
        return ['total' => count($texts), 'items' => array_map(fn (string $text): string => $this->scan->visible($text, self::MAX_TEXT), array_slice($texts, 0, self::MAX_LISTED))];
    }

    /**
     * A fixed template around stored values. The proposed title is never part of it.
     *
     * @param  list<Facts>  $facts
     * @param  list<array{title: string}>  $sources
     * @param  list<Reason>  $reasons
     */
    private function sentence(Proposal $entry, array $facts, array $sources, ProposalRiskEnum $risk, array $reasons): string
    {
        $first = $facts[0];
        $path = $this->scan->visible($entry->path, self::MAX_TEXT);
        $subject = [
            'title' => $first['current_title'] ?? $path,
            'section' => $first['section_title'] ?? $first['section_anchor'] ?? '',
            'path' => $path,
            'count' => count($facts),
        ];
        $change = match (true) {
            $entry->batch_id !== null => __('Creates :count documents, starting with “:path”.', $subject),
            $entry->action === ProposalActionEnum::Create => __('Creates “:path”.', $subject),
            $entry->action === ProposalActionEnum::Delete => __('Deletes “:title”.', $subject),
            $entry->action === ProposalActionEnum::Restore => __('Restores an earlier version of “:title”.', $subject),
            $entry->section_anchor !== null => __('Updates “:title”, section “:section”.', $subject),
            default => __('Updates “:title”.', $subject),
        };
        $titles = array_values(array_unique(array_column($sources, 'title')));

        return implode(' ', [
            $change,
            __('Lines added: :added, removed: :removed.', ['added' => array_sum(array_column($facts, 'lines_added')), 'removed' => array_sum(array_column($facts, 'lines_removed'))]),
            $titles === [] ? __('No verified source.') : __('Source: :sources.', ['sources' => implode(', ', array_slice($titles, 0, self::MAX_FIRST_LINES))]),
            match ([$risk, $reasons === []]) {
                [ProposalRiskEnum::High, false] => __('Risk: high, because :reason.', ['reason' => $reasons[0]->explanation()]),
                [ProposalRiskEnum::Medium, false] => __('Risk: medium, because :reason.', ['reason' => $reasons[0]->explanation()]),
                default => __('Risk: low.'),
            },
        ]);
    }
}
