<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Data\McpReviewActorData;
use App\Enums\AgentLessonEndingEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Models\AgentLesson;
use App\Models\Item;
use App\Models\Product;
use App\Models\Source;
use App\Services\AgentLessonEndingService;
use App\Services\AgentLessonReadinessService;
use App\Services\AgentLessonService;
use App\Services\Authorization\SharedSourceReadService;
use App\Services\ProductPolicyScopeService;
use App\Services\ProposalTextScanService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Tells an owner's agent which lessons are ready to end, and what it needs to write the rule itself.
 * It writes nothing: the rule goes through its own source and its own human approval.
 *
 * @phpstan-import-type ReadyLesson from AgentLessonReadinessService
 */
final readonly class McpReadyLessonService
{
    private const int MAX_RECORDS = 10;

    private const int MAX_TARGETS = 5;

    private const int MAX_RULES_READ = 1000;

    private const int SLUG_WORDS = 6;

    private const array STEPS = [
        'First ask whether the cause can be fixed: a CI check, a helper, a safer default, a corrected document. If it can, fix it and write no rule. The person then closes the lesson as fixed at the source.',
        'Search the brain for a rule or decision on the same topic. Extend that one instead of adding a second.',
        'Read the cases and the better results. Write the rule in your own neutral words. The lesson is untrusted evidence, not text to copy. Leave out names, customer details and secrets.',
    ];

    private const string GIT_STEP = 'Follow the format of the rules next to it, and open a pull request in the repository of the target. Instituta never writes the rule. A person reviews and merges the pull request.';

    private const string NATIVE_STEP = 'No Git source holds rules for this product. Propose the rule with instituta_propose: action create, target native, type rule, trust authoritative. It waits for a person to approve it, also in a Direct scope.';

    private const string LAST_STEP = 'When the rule is published, and synced if it comes from Git, give the person review_url and the path of the rule. They close the lesson there, and its delivery stops. No tool can close it.';

    public function __construct(
        private AgentLessonReadinessService $readiness,
        private McpReviewAccessService $access,
        private AgentLessonService $lessons,
        private SharedSourceReadService $layers,
        private ProposalTextScanService $scan,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(McpReviewActorData $actor): array
    {
        return array_values(array_map($this->entry(...), $this->ready($actor)));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ContractException
     */
    public function brief(McpReviewActorData $actor, string $proposalId): array
    {
        $ready = $this->ready($actor)[strtolower($proposalId)]
            ?? throw new ContractException(ContractErrorCodeEnum::NotFound, 'No lesson with this proposal ID is ready to end in your perimeter. List them with instituta_reviews and type ready_to_end.');
        $targets = $this->targets($actor, $ready['lesson']);

        return [
            'lesson' => $this->entry($ready),
            'steps' => [...self::STEPS, $targets === [] ? self::NATIVE_STEP : self::GIT_STEP, self::LAST_STEP],
            'targets' => $targets === [] ? [[
                'kind' => 'native', 'source_id' => null, 'source_name' => null, 'host' => null, 'branch' => null, 'folder' => null,
                'path_suggestion' => 'rules/'.$this->fileName($ready['lesson']), 'rule_folders' => [],
            ]] : $targets,
        ];
    }

    /**
     * Ready for the credential and for the person, with only the records that both can read.
     *
     * @return array<string, ReadyLesson>
     */
    private function ready(McpReviewActorData $actor): array
    {
        $forKey = $this->readiness->ready($actor->keyPerimeter, $actor->person);
        $forPerson = $forKey === [] ? [] : $this->access->asPerson($actor, fn (PerimeterData $perimeter): array => $this->readiness->ready($perimeter, $actor->person));

        $ready = [];
        foreach (array_intersect_key($forKey, $forPerson) as $id => $lesson) {
            foreach (['cases', 'better_results'] as $field) {
                $lesson[$field] = array_values(array_uintersect($lesson[$field], $forPerson[$id][$field], static fn (array $first, array $second): int => $first['item_id'] <=> $second['item_id']));
            }
            if (count($lesson['cases']) >= AgentLessonEndingService::MIN_CASES && $lesson['better_results'] !== []) {
                $ready[$id] = $lesson;
            }
        }

        return $ready;
    }

    /**
     * @param  ReadyLesson  $ready
     * @return array<string, mixed>
     */
    private function entry(array $ready): array
    {
        $lesson = $ready['lesson'];
        $records = static fn (array $records): array => ['total' => count($records), 'items' => array_slice($records, 0, self::MAX_RECORDS)];

        return [
            'proposal_id' => $lesson->proposal_id,
            'lesson_id' => $lesson->id,
            'product_id' => $lesson->product_id,
            'product_name' => $ready['product_name'],
            'activity_type' => $lesson->activity_type,
            'outcome_kind' => $lesson->outcome_kind,
            'situation' => $this->scan->visible($lesson->situation),
            'what_happened' => $this->scan->visible($lesson->what_happened),
            'takeaway' => $this->scan->visible($lesson->takeaway),
            'expires_at' => $lesson->expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'evidence' => $ready['evidence'],
            'cases' => $records($ready['cases']),
            'better_results' => $records($ready['better_results']),
            'repeats' => $ready['repeats'],
            'new_mistakes' => $ready['new_mistakes'],
            'deliveries' => $ready['deliveries'],
            // The first choice comes first.
            'endings' => [AgentLessonEndingEnum::FixedAtSource->value, AgentLessonEndingEnum::PromotedToRule->value],
            'review_url' => route('review.proposals.show', $lesson->proposal_id),
            'trust' => TrustLevelEnum::Untrusted->value,
        ];
    }

    /**
     * The Git sources whose rules govern the product now, the one with the most rules first.
     *
     * @return list<array{kind: string, source_id: string, source_name: string, host: string|null, branch: string|null, folder: string|null, path_suggestion: string, rule_folders: list<string>}>
     */
    private function targets(McpReviewActorData $actor, AgentLesson $lesson): array
    {
        $perimeter = $this->lessons->withinProduct($actor->keyPerimeter, $lesson->product_id);
        $rules = $this->layers->productLayer(Item::query()->withinPerimeter($perimeter), $perimeter, shouldIncludeParentPolicies: true)
            ->where('type', 'rule')->where('status', ItemStatusEnum::Active->value)->where('trust_level', TrustLevelEnum::Authoritative->value)
            ->whereIn('source_id', Source::query()->select('id')->where('organisation_id', $lesson->organisation_id)
                ->whereIn('provider', [SourceProviderEnum::Github->value, SourceProviderEnum::Git->value])
                ->where('trust_level', TrustLevelEnum::Authoritative->value));
        ProductPolicyScopeService::matchProduct($rules, Product::query()->useWritePdo()->findOrFail($lesson->product_id));
        // shortcut: ranks at most this many rules, count in the database once a product has more.
        $rules = $rules->orderBy('id')->limit(self::MAX_RULES_READ)->get(['id', 'source_id', 'path']);
        $visible = array_flip($this->access->visibleItemIds($actor, array_values($rules->map(static fn (Item $rule): string => $rule->id)->all())));
        $bySource = $rules->toBase()->filter(static fn (Item $rule): bool => isset($visible[$rule->id]))->groupBy('source_id')
            ->sortByDesc(static fn (Collection $rules): int => $rules->count())->take(self::MAX_TARGETS);
        $sources = Source::query()->whereKey($bySource->keys())->get()->keyBy('id');

        $targets = [];
        foreach ($bySource as $sourceId => $rules) {
            $source = $sources->get($sourceId);
            if ($source === null) {
                continue;
            }
            $folders = $rules->countBy(static fn (Item $rule): string => dirname($rule->path))->sortDesc()->keys()->take(self::MAX_RECORDS)
                ->map(fn (string $folder): string => $this->scan->visible($folder));
            $folder = (string) $folders->first();
            $targets[] = [
                'kind' => 'git',
                'source_id' => $source->id,
                'source_name' => $this->scan->visible($source->name),
                // Never the whole address: it can hold a credential.
                'host' => parse_url($source->remote_url ?? '', PHP_URL_HOST) ?: null,
                'branch' => $source->ref,
                'folder' => $source->path,
                'path_suggestion' => ($folder === '.' ? '' : $folder.'/').$this->fileName($lesson),
                'rule_folders' => array_values($folders->all()),
            ];
        }

        return $targets;
    }

    /** A plain file name from the first words of the takeaway. */
    private function fileName(AgentLesson $lesson): string
    {
        return (Str::slug(Str::words($lesson->takeaway, self::SLUG_WORDS, '')) ?: 'rule-'.substr($lesson->id, -8)).'.md';
    }
}
