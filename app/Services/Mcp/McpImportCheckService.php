<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\ImportCandidateData;
use App\Data\McpReviewActorData;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\Item;
use App\Models\Product;
use App\Services\Authorization\SharedSourceReadService;
use App\Services\BrainResolvedService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\ProductPolicyScopeService;
use App\Services\ProposalContentScreeningService;
use App\Services\ProposalTextScanService;
use App\Services\TextSimilarityService;
use Illuminate\Support\Collection;

/**
 * Compares the rules and decisions an agent read from a person's files with the brain and with each other,
 * and says where they could go (first-day import, check). It stores nothing and never says that two rules
 * contradict each other: it finds equal and similar text, and the agent and the person judge the rest.
 */
final readonly class McpImportCheckService
{
    public const int MAX_MATCHES = 5;

    // shortcut: compares at most this many readable rules and decisions, add a word index once a scope has more.
    public const int MAX_ITEMS_COMPARED = 2000;

    private const int CHUNK = 500;

    private const string MANAGED_BLOCK = '/instituta-rules:(?:begin|end)\b/i';

    // Relative POSIX path without a parent step, a home or drive prefix, an address, backslashes or control characters.
    private const string SAFE_PATH = '#\A(?![/~])(?![A-Za-z]:)(?!.*://)(?!(?:.*/)?\.\.(?:/|\z))[^\p{C}\\\\]+\z#u';

    private const string STEPS = 'Show the person what is new (add), what exists already (skip) and what looks similar (compare), with the origin of each entry. Read each similar pair yourself and tell the person which ones you think contradict each other: Instituta only finds similar text. Entries marked fix need a change or must be left out. The person chooses. To change an existing rule, propose that change on its own: an import only adds.';

    private const string GIT_STEP = 'Write the chosen entries as files in one of git_sources, next to the rules in rule_folders and in their format, and open a pull request there. A person reviews and merges it. Store nothing in Instituta.';

    // The same words whether a repository is hidden from this key or absent, so the answer reveals neither.
    private const string NATIVE_STEP = 'This key and the person see no authoritative Git source here. Ask the person whether their rules are kept in a repository. If they are, open a pull request there. If not, propose the chosen entries with instituta_propose documents. Each waits for a person to approve it.';

    private const string LAST_STEP = 'Afterwards, offer instituta_export so that the approved block replaces the old text in AGENTS.md instead of keeping a second copy.';

    public function __construct(
        private McpReviewAccessService $access,
        private VisibleGitSourceService $gitSources,
        private SharedSourceReadService $layers,
        private PerimeterScopeColumnsService $scopeColumns,
        private ProposalContentScreeningService $screening,
        private ProposalTextScanService $scan,
        private TextSimilarityService $text,
        private BrainResolvedService $products,
    ) {}

    /**
     * @param  non-empty-list<ImportCandidateData>  $candidates
     * @return array{product_id: string|null, candidates: list<array<string, mixed>>, git_sources: list<array<string, mixed>>, is_partial: bool, instructions: string, item_ids: list<string>}
     *
     * @throws ContractException When the product is not covered or a named item cannot be read.
     */
    public function check(McpReviewActorData $actor, ?string $productId, array $candidates): array
    {
        [$product, $perimeter, $readers] = $this->scope($actor, $productId);

        $named = array_values(array_unique(array_merge(...array_map(static fn (ImportCandidateData $candidate): array => array_column($candidate->conflictsWith, 'item_id'), $candidates))));
        if ($named !== [] && array_diff($named, $this->access->visibleItemIds($readers, $named)) !== []) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'An item in conflicts_with was not found.');
        }

        [$items, $isPartial] = $this->comparableItems($readers, $product, $perimeter);
        $items = array_values($items->all());
        $existing = array_map(fn (Item $item): array => $this->fingerprint($item->title, $item->summary ?? $item->title), $items);
        $proposed = array_map(fn (ImportCandidateData $candidate): array => $this->fingerprint($candidate->title, $candidate->statement), $candidates);
        $citations = [];
        $cite = function (Item $item) use (&$citations): array {
            return $citations[$item->id] ??= $item->citation();
        };

        $results = [];
        foreach ($candidates as $index => $candidate) {
            $own = $proposed[$index];
            $matches = ['duplicates' => [], 'similar' => [], 'same_topic' => []];

            foreach ($existing as $position => $other) {
                $kind = $this->kind($own, $other);
                if ($kind !== null) {
                    $matches[$kind][] = [$this->text->overlap($own['words'], $other['words']), $position, null];
                }
            }

            foreach ($proposed as $otherIndex => $other) {
                // Only an earlier equal entry makes this one a duplicate. The earlier one stays as it is.
                $kind = $otherIndex === $index ? null : $this->kind($own, $other);
                if ($kind !== null && ($kind !== 'duplicates' || $otherIndex < $index)) {
                    $matches[$kind][] = [$this->text->overlap($own['words'], $other['words']), null, $otherIndex];
                }
            }

            // Only the closest matches are cited, so only they are read and recorded.
            $matches = array_map(function (array $found) use ($items, $existing, $own, $cite): array {
                usort($found, static fn (array $left, array $right): int => $right[0] <=> $left[0]);

                return array_map(fn (array $match): array => $match[1] === null
                    ? $this->candidateMatch($match[2])
                    : $this->itemMatch($items[$match[1]], $own, $existing[$match[1]], $cite), array_slice($found, 0, self::MAX_MATCHES));
            }, $matches);
            $problems = $this->problems($candidate);

            $results[] = [
                'index' => $index,
                'suggestion' => match (true) {
                    $problems !== [] => 'fix',
                    $matches['duplicates'] !== [] => 'skip',
                    $matches['similar'] !== [] || $matches['same_topic'] !== [] || $candidate->conflictsWith !== [] => 'compare',
                    default => 'add',
                },
                'problems' => $problems,
                ...$matches,
            ];
        }

        $gitSources = $this->gitSources->targets($actor, $product, static fn (): PerimeterData => $perimeter);

        return [
            'product_id' => $product?->id,
            'candidates' => $results,
            'git_sources' => $gitSources,
            'is_partial' => $isPartial,
            'instructions' => implode(' ', [self::STEPS, $gitSources === [] ? self::NATIVE_STEP : self::GIT_STEP, self::LAST_STEP]),
            'item_ids' => array_keys($citations),
        ];
    }

    /**
     * The product the entries belong to, and the credential's perimeter for it. Without a product they
     * belong to the whole scope of the key. The product must be visible to the key and to the person: an
     * unknown product, one outside the scope and one hidden by a limit all get the same answer.
     *
     * The third value reads as the key and the person within that product, so content another client
     * shares with an inheriting product counts as it does for every other read there.
     *
     * @return array{0: Product|null, 1: PerimeterData, 2: McpReviewActorData}
     */
    private function scope(McpReviewActorData $actor, ?string $productId): array
    {
        $perimeter = $actor->keyPerimeter;
        $productId = $productId === null ? null : strtolower($productId);
        if ($perimeter->scopeType === ScopeTypeEnum::Product) {
            if ($productId !== null && $productId !== $perimeter->scopeId) {
                throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'This connection covers only its own product. Send product_id '.$perimeter->scopeId.' or leave it out.');
            }

            return [Product::query()->useWritePdo()->findOrFail($perimeter->scopeId), $perimeter, $actor];
        }

        if ($productId === null) {
            return [null, $perimeter, $actor];
        }

        $hidden = new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'This connection does not cover that product_id.');
        $narrowed = $this->scopeColumns->withinProduct($perimeter, $productId) ?? throw $hidden;
        $product = $this->products->visibleProducts($perimeter)->find($productId) ?? throw $hidden;
        $person = $this->scopeColumns->withinProduct($actor->personPerimeter, $productId) ?? throw $hidden;
        // find(), not exists(): with shared sources the query is already as deep as SQLite parses.
        if (! $this->access->asPerson($actor, fn (PerimeterData $person): bool => $this->products->visibleProducts($person)->find($productId) !== null)) {
            throw $hidden;
        }

        return [$product, $narrowed, new McpReviewActorData($actor->key, $narrowed, $actor->person, $person)];
    }

    /**
     * Current and draft rules and decisions that apply to the product or scope and that the credential and
     * the person may both read.
     *
     * @return array{0: Collection<int, Item>, 1: bool} The items, and whether the limit cut the list.
     */
    private function comparableItems(McpReviewActorData $actor, ?Product $product, PerimeterData $perimeter): array
    {
        $query = $this->layers->productLayer(Item::query()->withinPerimeter($perimeter), $perimeter, shouldIncludeParentPolicies: true)
            ->whereIn('type', ImportCandidateData::TYPES)
            ->whereIn('status', [ItemStatusEnum::Active->value, ItemStatusEnum::Draft->value]);
        if ($product !== null) {
            ProductPolicyScopeService::matchProduct($query, $product);
        }

        // Visibility to the key and the person is checked before the limit, so hidden rows neither take the
        // place of readable ones nor mark the answer as partial.
        $items = new Collection;
        $after = null;
        do {
            $chunk = (clone $query)->when($after !== null, static fn ($page) => $page->where('id', '>', $after))
                ->orderBy('id')->limit(self::CHUNK)->get();
            $after = $chunk->last()?->id;
            $visible = array_flip($this->access->visibleItemIds($actor, array_values($chunk->map(static fn (Item $item): string => $item->id)->all())));
            $items = $items->concat($chunk->filter(static fn (Item $item): bool => isset($visible[$item->id])));
        } while ($chunk->count() === self::CHUNK && $items->count() <= self::MAX_ITEMS_COMPARED);

        return [$items->take(self::MAX_ITEMS_COMPARED)->values(), $items->count() > self::MAX_ITEMS_COMPARED];
    }

    /** @return array{statement: string, title: string, words: array<string, true>} */
    private function fingerprint(string $title, string $statement): array
    {
        return [
            'statement' => $this->text->normalise($statement),
            'title' => $this->text->normalise($title),
            'words' => $this->text->words($title.' '.$statement),
        ];
    }

    /**
     * @param  array{statement: string, title: string, words: array<string, true>}  $own
     * @param  array{statement: string, title: string, words: array<string, true>}  $other
     */
    private function kind(array $own, array $other): ?string
    {
        return match (true) {
            $own['statement'] === $other['statement'] => 'duplicates',
            $this->text->overlap($own['words'], $other['words']) >= TextSimilarityService::MIN_OVERLAP => 'similar',
            $own['title'] === $other['title'] => 'same_topic',
            default => null,
        };
    }

    /**
     * Brain text is quoted data: hidden characters are written out, and its trust says how far it holds.
     *
     * @param  array{statement: string, title: string, words: array<string, true>}  $own
     * @param  array{statement: string, title: string, words: array<string, true>}  $other
     * @param  callable(Item): array<string, mixed>  $cite
     * @return array<string, mixed>
     */
    private function itemMatch(Item $item, array $own, array $other, callable $cite): array
    {
        return [
            'item_id' => $item->id,
            'candidate_index' => null,
            'type' => $item->type,
            'title' => $this->scan->visible($item->title),
            'statement' => $this->scan->visible($item->summary ?? $item->title),
            'trust' => $item->trust_level->value,
            'citation' => $cite($item),
            'shared_words' => array_map(fn (string $word): string => $this->scan->visible($word), $this->text->sharedWords($other['words'], $own['words'])),
        ];
    }

    /**
     * Another entry of the same list is named by position only, so no submitted text is repeated.
     *
     * @return array<string, mixed>
     */
    private function candidateMatch(int $index): array
    {
        return ['item_id' => null, 'candidate_index' => $index, 'type' => null, 'title' => null, 'statement' => null, 'trust' => null, 'citation' => null, 'shared_words' => []];
    }

    /** @return list<string> What the agent must fix before the entry can be proposed. */
    private function problems(ImportCandidateData $candidate): array
    {
        $problems = [];
        try {
            $this->screening->assertSafe($candidate->texts());
            // Short fields also refuse a credential quoted inside prose. A whole body keeps the line rules.
            $this->screening->assertNoInlineCredentials(array_values(array_filter(
                [$candidate->title, $candidate->statement, $candidate->origin['heading'] ?? null, $candidate->origin['quote'] ?? null, ...array_column($candidate->conflictsWith, 'note')],
                static fn (?string $text): bool => $text !== null,
            )));
        } catch (ContractException) {
            $problems[] = 'sensitive_content';
        }

        if (array_filter($candidate->texts(), static fn (string $text): bool => preg_match(self::MANAGED_BLOCK, $text) === 1) !== []) {
            $problems[] = 'managed_block';
        }

        $file = $candidate->origin['file'] ?? null;
        if ($file === null) {
            $problems[] = 'missing_origin';
        } elseif (preg_match(self::SAFE_PATH, $file) !== 1) {
            $problems[] = 'unsafe_path';
        }

        return $problems;
    }
}
