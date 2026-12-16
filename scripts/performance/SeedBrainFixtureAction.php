<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Actions\PublishVaultSnapshotAction;
use App\Actions\WriteBrainGrantAction;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\RuleSeverityEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Support\TokenEstimator;
use App\Data\BrainGrantData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\CompanyKindEnum;
use App\Enums\SourceAdapterEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Source;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\Authorization\BrainGrantGovernanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Mcp\Enums\ProtocolVersion;
use Qiick\Access\Enums\GrantSubjectEnum;

/** Seeds the live MySQL index and a published snapshot using only invented operational documents. */
final class SeedBrainFixtureAction
{
    public const int ORGANISATIONS = 4;

    public const int SOURCES_PER_ORGANISATION = 22;

    public const int SECTIONS_PER_ITEM = 4;

    private const int WRITE_BATCH_SIZE = 50;

    private const array TOPICS = [
        'Harbor release preparation' => 'The harbor release checklist requires a verified rollback and a clean staging deployment.',
        'Relay incident escalation' => 'Escalate delayed relay deliveries to the response team after checking the queue and replay ledger.',
        'Quartz credential rotation' => 'Rotate the Quartz signing credential during the deployment window and verify both accepted generations.',
        'Beacon accessibility review' => 'Check the Beacon keyboard flow with the navigation drawer open and record the accessibility review.',
        'Saffron retention policy' => 'Remove expired Saffron records after the export window and record the retention decision in the audit trail.',
        'Atlas contract compatibility' => 'Preserve the Atlas wire contract while adding a versioned field and exercising the existing SDKs.',
        'Marigold database restore' => 'Run the Marigold database restore drill on staging and compare the inventory against the snapshot.',
        'Spindle cache operations' => 'Verify Spindle cache invalidation during a canary rollout and capture the change in response times.',
    ];

    private const array HEADINGS = ['Operating policy', 'Implementation', 'Verification', 'Handoff'];

    /** @return array<string, mixed> */
    public function execute(int $sectionCount, int $principalCount): array
    {
        $agents = [];
        $itemCount = intdiv($sectionCount, self::SECTIONS_PER_ITEM);

        for ($position = 0; $position < self::ORGANISATIONS; $position++) {
            $items = intdiv($itemCount, self::ORGANISATIONS) + (int) ($position < $itemCount % self::ORGANISATIONS);
            $agents += DB::transaction(fn (): array => $this->seedOrganisation($position, $items, $principalCount));
        }

        ksort($agents);

        return [
            'database' => DB::connection()->getDatabaseName(),
            'sections' => $sectionCount,
            'protocolVersion' => ProtocolVersion::LATEST->value,
            'agents' => array_values($agents),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function seedOrganisation(int $position, int $itemCount, int $principalCount): array
    {
        $organisation = Organisation::query()->create(['slug' => "perf-harbor-$position", 'name' => "Harbor Guild $position"]);
        $organisation->forceFill(['native_publish_mode' => 'always_review'])->save();
        $vault = VaultVersion::query()->create([
            'organisation_id' => $organisation->id, 'label' => 'instituta@v1', 'sequence' => 1, 'source_commits' => [],
        ]);
        $native = app(ProvisionNativeSourceAction::class);
        $native->execute($organisation);
        $scopes = array_fill(0, 6, [$organisation, null, null]);
        $products = [];

        foreach (['glassworks', 'signalworks'] as $companyName) {
            $company = Company::query()->create([
                'organisation_id' => $organisation->id, 'slug' => $companyName, 'name' => ucfirst($companyName), 'kind' => CompanyKindEnum::Own,
            ]);
            $native->execute($company);
            array_push($scopes, ...array_fill(0, 2, [$organisation, $company, null]));

            foreach (['relay', 'quartz', 'beacon'] as $productName) {
                $product = Product::query()->create([
                    'company_id' => $company->id, 'slug' => $productName, 'name' => ucfirst($productName),
                    'inherits_from_parent' => $productName !== 'beacon',
                ]);
                $product->setRelation('company', $company);
                $native->execute($product);
                $products[] = $product;
                array_push($scopes, ...array_fill(0, 2, [$organisation, $company, $product]));
            }
        }

        $sourceCommits = [];
        $probes = [];

        foreach ($scopes as $sourcePosition => [$organisation, $company, $product]) {
            $visibility = match ($sourcePosition % 6) {
                1, 4 => VisibilityEnum::Internal,
                5 => VisibilityEnum::Restricted,
                default => VisibilityEnum::Public,
            };
            // Each scope has at least one source a public credential can read.
            if ($sourcePosition >= 6 && $sourcePosition % 2 === 0) {
                $visibility = VisibilityEnum::Public;
            }

            $trust = $sourcePosition % 2 === 0 ? TrustLevelEnum::Authoritative : TrustLevelEnum::Reference;
            $scopeType = $product !== null ? ScopeTypeEnum::Product : ($company !== null ? ScopeTypeEnum::Company : ScopeTypeEnum::Organisation);
            $commit = sha1("harbor-$position-$sourcePosition");
            $source = Source::query()->create([
                'organisation_id' => $organisation->id, 'company_id' => $company?->id, 'product_id' => $product?->id,
                'scope_type' => $scopeType, 'name' => "Harbor library $sourcePosition", 'provider' => SourceProviderEnum::Local,
                'adapter' => SourceAdapterEnum::Instituta, 'local_path' => "/invented/harbor-$position/library-$sourcePosition",
                'default_visibility' => $visibility, 'trust_level' => $trust, 'maximum_trust_level' => $trust,
                'is_shared' => $company === null, 'content_state' => 'visible', 'last_synced_commit' => $commit,
            ]);
            $sourceCommits[$source->id] = $commit;
            $sourceItems = intdiv($itemCount, count($scopes)) + (int) ($sourcePosition < $itemCount % count($scopes));
            $probe = $this->indexSource($source, $vault, $sourcePosition, $sourceItems, $commit);

            if ($visibility === VisibilityEnum::Public) {
                $probes[$product?->id ?? $company?->id ?? $organisation->id] ??= $probe;
            }
        }

        $vault->update(['source_commits' => $sourceCommits]);
        $agents = [];

        for ($agent = $position; $agent < $principalCount; $agent += self::ORGANISATIONS) {
            $product = $products[intdiv($agent, self::ORGANISATIONS) % count($products)];
            $scopeType = [ScopeTypeEnum::Organisation, ScopeTypeEnum::Product, ScopeTypeEnum::Company][$agent % 3];
            $scopeId = match ($scopeType) {
                ScopeTypeEnum::Product => $product->id,
                ScopeTypeEnum::Company => $product->company_id,
                default => $organisation->id,
            };
            $role = [RoleEnum::Owner, RoleEnum::Member, RoleEnum::Guest][$agent % 3];
            $visibility = GrantOrganisationAccessAction::defaultVisibilityFor($role);
            $user = User::query()->create(['first_name' => "Fixture agent $agent", 'email' => "agent-$agent@harbor.invalid"]);
            $principal = app(GrantOrganisationAccessAction::class)->execute($user, $organisation, $role);

            if ($scopeType !== ScopeTypeEnum::Organisation) {
                app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteBrainGrantAction::class)->execute(
                    GrantSubjectEnum::Principal, $principal->id, $organisation->id,
                    new BrainGrantData($scopeId, $scopeType, $role, $visibility), isProvisioning: true,
                ));
            }

            $scopesForKey = [ApiKeyScopeEnum::BrainRead->value];

            if ($role !== RoleEnum::Guest) {
                $scopesForKey[] = ApiKeyScopeEnum::BrainWrite->value;
            }

            $key = app(CreateApiKeyAction::class)->execute(
                $principal, "Harbor agent $agent", $scopeType, $scopeId, $role, $visibility, $scopesForKey,
                rateLimitPerMinute: 10_000, expiresAt: now()->addDay(),
            );
            $agents[$agent] = [
                'key' => $key['plain'], 'scope' => $scopeId, 'scopeType' => $scopeType->value,
                'product' => $product->id, 'canPropose' => $role !== RoleEnum::Guest, 'probe' => $probes[$scopeId],
            ];
        }

        return $agents;
    }

    /** @return array{item: string, anchor: string} Public active section in this source. */
    private function indexSource(Source $source, VaultVersion $vault, int $sourcePosition, int $itemCount, string $commit): array
    {
        $scope = ['organisation_id' => $source->organisation_id, 'company_id' => $source->company_id, 'product_id' => $source->product_id];
        $now = now();
        $titles = array_keys(self::TOPICS);
        $items = [];
        $sections = [];
        $probe = null;

        for ($position = 0; $position < $itemCount; $position++) {
            $topic = $titles[$position % count($titles)];
            $summary = self::TOPICS[$topic];
            $title = $position % 10 === 9 ? "$topic – procedure $position" : "$topic - procedure $position";
            $type = ['rule', 'decision', 'reference', 'note', 'archive'][$position % 5];
            $area = ['rule' => 'rules', 'decision' => 'decisions', 'reference' => 'references', 'note' => 'notes', 'archive' => 'archive'][$type];
            $isPolicy = in_array($type, ['rule', 'decision'], true);
            $status = $type === 'archive' ? ItemStatusEnum::Superseded : ItemStatusEnum::Active;
            $itemId = Str::uuid7()->toString();
            $stableKey = "$area/library-$sourcePosition/procedure-$position";
            $resolutionKey = $isPolicy && $sourcePosition % 2 === 0 ? "harbor.policy.$position" : null;
            $sectionTokens = 0;

            foreach (self::HEADINGS as $sectionPosition => $heading) {
                $anchor = Str::slug($heading);
                $body = $this->sectionBody($summary, $sectionPosition, $position);
                $markdown = "## $heading\n\n$body";
                $tokens = TokenEstimator::forText($markdown);
                $sectionTokens += $tokens;
                $sections[] = [
                    ...$scope, 'id' => Str::uuid7()->toString(), 'item_id' => $itemId, 'anchor' => $anchor, 'heading' => $heading,
                    'level' => 2, 'position' => $sectionPosition, 'body' => $body, 'markdown' => $markdown,
                    'token_estimate' => $tokens, 'embedding_input_hash' => hash('sha256', "$title\n$heading\n$body"),
                    'created_at' => $now, 'updated_at' => $now,
                ];
                $probe ??= ['item' => $itemId, 'anchor' => $anchor];
            }

            $items[] = [
                ...$scope, 'id' => $itemId, 'source_id' => $source->id, 'stable_key' => $stableKey, 'path' => "$stableKey.md",
                'type' => $type, 'area' => $area, 'title' => $title, 'summary' => $summary, 'visibility' => $source->default_visibility->value,
                'trust_level' => $source->trust_level->value, 'severity' => $type === 'rule' ? RuleSeverityEnum::Must->value : null,
                'status' => $status->value, 'commit' => $commit, 'content_hash' => hash('sha256', "$stableKey\n$summary"),
                'token_estimate' => $sectionTokens, 'resolution_key' => $resolutionKey, 'decision_date' => $type === 'decision' ? '2025-01-15' : null,
                'frontmatter' => json_encode(['title' => $title, 'status' => $status->value], JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ];

            if (count($items) === self::WRITE_BATCH_SIZE || $position === $itemCount - 1) {
                // MySQL searches the indexed live relations directly. Reuse the production snapshot writer for pinned reads.
                Item::query()->insert($items);
                ItemSection::query()->insert($sections);
                app(PublishVaultSnapshotAction::class)->writeRevisions($vault, array_column($items, 'id'));
                $items = $sections = [];
            }
        }

        return $probe ?? throw new LogicException('Each fixture source needs at least one item.');
    }

    private function sectionBody(string $summary, int $section, int $position): string
    {
        $detail = match ($section) {
            0 => 'The harbor operations team owns this procedure for coding agents and reviewers.',
            1 => 'Run the checks on staging before collecting deployment evidence for the reviewer.',
            2 => 'Verify the recorded outcome against the release checklist and retry with a rollback plan if needed.',
            default => 'Record the decision and hand off the remaining work with links to the deployment evidence.',
        };
        $body = "$summary $detail";

        if ($section === 1 && $position % 5 === 0) {
            $body .= str_repeat("\n\n$detail Compare the integration results, note compatibility gaps, and verify that the next shift can reproduce the diagnosis.", 12);
        }

        return $body;
    }
}
