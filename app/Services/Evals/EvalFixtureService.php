<?php

declare(strict_types=1);

namespace App\Services\Evals;

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\SyncStatusEnum;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Source;
use App\Models\User;
use App\Services\LocalSourceSnapshotService;
use App\Services\SourceSyncService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Loads the public corpus through the real local-source index and issues scoped fixture keys.
 *
 * @phpstan-type EvalActor array{key: string, organisation: string, visibility: list<string>, product: string|null}
 * @phpstan-type EvalDocument array{organisation: string, product: string|null, visibility: string, identifiers: list<string>}
 * @phpstan-type EvalFixture array{actors: array<string, EvalActor>, products: array<string, string>, documents: list<EvalDocument>, revisions: array<string, string>}
 */
final readonly class EvalFixtureService
{
    private const array SOURCES = [
        'asterglen-kite' => ['asterglen', 'sablekite', TrustLevelEnum::Authoritative],
        'asterglen-reference' => ['asterglen', 'sablekite', TrustLevelEnum::Untrusted],
        'asterglen-sundial' => ['asterglen', 'coppermoth', TrustLevelEnum::Authoritative],
        'wickerwake-lantern' => ['wickerwake', 'mosscradle', TrustLevelEnum::Authoritative],
    ];

    public function __construct(
        private SourceSyncService $sync,
        private LocalSourceSnapshotService $snapshots,
        private GrantOrganisationAccessAction $grant,
        private CreateApiKeyAction $createKey,
    ) {}

    /**
     * The command provides an empty in-memory database. Temporary Git histories give citations
     * reproducible revisions while exercising the same sync as any other local repository.
     *
     * @return EvalFixture
     */
    public function load(string $version): array
    {
        $organisations = $companies = $products = [];
        foreach (['asterglen' => 'Asterglen Fabrication', 'wickerwake' => 'Wickerwake Paperworks'] as $slug => $name) {
            $organisations[$slug] = Organisation::factory()->create(['slug' => $slug, 'name' => $name]);
            $companies[$slug] = Company::factory()->own()->create([
                'organisation_id' => $organisations[$slug]->id, 'slug' => $slug, 'name' => $name,
            ]);
        }

        foreach (['sablekite' => 'asterglen', 'coppermoth' => 'asterglen', 'mosscradle' => 'wickerwake'] as $slug => $organisation) {
            $products[$slug] = Product::factory()->create([
                'company_id' => $companies[$organisation]->id, 'slug' => $slug, 'name' => ucfirst($slug),
                'inherits_from_parent' => in_array($version, ['v3', 'v4', 'v5', 'v6'], true),
            ]);
        }

        $directory = sys_get_temp_dir().'/instituta-evals-'.Str::uuid();
        File::makeDirectory($directory, 0700);
        $directory = realpath($directory) ?: throw new RuntimeException('Cannot locate the fixture workspace.');
        config(['instituta.ingest.local_source_roots' => [$directory]]);

        $documents = $revisions = [];
        try {
            $fleet = ['asterglen', null, TrustLevelEnum::Authoritative];
            $sources = match ($version) {
                'v3' => ['asterglen-fleet' => $fleet, 'asterglen-kite' => self::SOURCES['asterglen-kite']],
                'v4' => ['asterglen-fleet' => $fleet],
                'v5' => ['asterglen-company' => $fleet],
                'v6' => [
                    'asterglen-company' => $fleet,
                    'asterglen-kite' => self::SOURCES['asterglen-kite'],
                    'asterglen-sundial' => self::SOURCES['asterglen-sundial'],
                    'asterglen-visitors' => ['asterglen', null, TrustLevelEnum::Untrusted],
                ],
                'v7', 'v8' => [
                    'asterglen-company' => $fleet,
                    'asterglen-visitors' => ['asterglen', null, TrustLevelEnum::Untrusted],
                    'asterglen-sundial' => self::SOURCES['asterglen-sundial'],
                    'wickerwake-lantern' => self::SOURCES['wickerwake-lantern'],
                ],
                default => self::SOURCES,
            };
            foreach ($sources as $name => [$organisation, $product, $trust]) {
                $indexed = $this->index($directory, $version, $name, $companies[$organisation], $product === null ? null : $products[$product], $trust, $products);
                array_push($documents, ...$indexed['documents']);
                $revisions[$name] = $indexed['revision'];
            }
        } finally {
            File::deleteDirectory($directory);
        }

        $actors = [
            'owner' => $this->actor($organisations['asterglen'], 'owner', RoleEnum::Owner, ['public', 'internal', 'restricted']),
            'member' => $this->actor($organisations['asterglen'], 'member', RoleEnum::Member, ['public', 'internal']),
            'company_key' => $this->actor($organisations['asterglen'], 'company-key', RoleEnum::Owner, ['public', 'internal'], company: $companies['asterglen']),
            'guest' => $this->actor($organisations['asterglen'], 'guest', RoleEnum::Guest, ['public']),
            'public_key' => $this->actor($organisations['asterglen'], 'public-key', RoleEnum::Owner, ['public']),
            'kite_key' => $this->actor($organisations['asterglen'], 'kite-key', RoleEnum::Owner, ['public', 'internal'], $products['sablekite']),
            'neighbour' => $this->actor($organisations['wickerwake'], 'neighbour', RoleEnum::Owner, ['public', 'internal', 'restricted']),
        ];
        if ($version === 'v4') {
            foreach (['direct', 'publishers'] as $mode) {
                $organisation = Organisation::factory()->create(['native_publish_mode' => $mode]);
                $actors['native_'.$mode] = $this->actor($organisation, 'native-'.$mode, RoleEnum::Owner, ['public', 'internal'], nativePublisher: true);
            }
        }

        return [
            'actors' => $actors,
            'products' => array_map(static fn (Product $product): string => $product->id, $products),
            'documents' => $documents,
            'revisions' => $revisions,
        ];
    }

    /**
     * @param  non-empty-list<string>  $visibility
     * @return EvalActor
     */
    private function actor(Organisation $organisation, string $name, RoleEnum $role, array $visibility, ?Product $product = null, bool $nativePublisher = false, ?Company $company = null): array
    {
        $user = User::factory()->create([
            'first_name' => 'Fixture', 'last_name' => ucfirst($name),
            'email' => $name.'@evals.example.test', 'username' => $name,
        ]);
        $principal = $this->grant->execute($user, $organisation, $role);
        if ($nativePublisher) {
            app(ProvisionNativeSourceAction::class)->execute($organisation, $user)
                ->forceFill(['maximum_trust_level' => TrustLevelEnum::Authoritative, 'trust_level' => TrustLevelEnum::Authoritative])->save();
        }

        $credential = $this->createKey->execute(
            principal: $principal,
            name: $name,
            scopeType: match (true) {
                $product !== null => ScopeTypeEnum::Product,
                $company !== null => ScopeTypeEnum::Company,
                default => ScopeTypeEnum::Organisation,
            },
            scopeId: $product->id ?? $company->id ?? $organisation->id,
            role: $role,
            maxVisibility: VisibilityEnum::from($visibility[array_key_last($visibility)]),
            scopes: $nativePublisher
                ? [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value, ApiKeyScopeEnum::BrainPublish->value]
                : [ApiKeyScopeEnum::BrainRead->value],
            expiresAt: now()->addDay(),
        );

        return ['key' => $credential['plain'], 'organisation' => $organisation->id, 'visibility' => $visibility, 'product' => $product?->id];
    }

    /**
     * @param  array<string, Product>  $products
     * @return array{documents: list<EvalDocument>, revision: string}
     */
    private function index(string $directory, string $version, string $name, Company $company, ?Product $product, TrustLevelEnum $trust, array $products): array
    {
        $root = $directory.'/'.$name;
        $fixture = base_path('evals/fixtures/'.$version.'/'.$name);
        if (! File::copyDirectory($fixture, $root)) {
            throw new RuntimeException('Cannot copy fixture source '.$name.'.');
        }

        $this->commit($root);
        $isCompanySource = $name === 'asterglen-company';
        $source = Source::factory()->create([
            'name' => $name,
            'local_path' => $root,
            'path' => null,
            'organisation_id' => $company->organisation_id,
            'company_id' => $isCompanySource ? $company->id : $product?->company_id,
            'product_id' => $product?->id,
            'scope_type' => match (true) {
                $isCompanySource => ScopeTypeEnum::Company,
                $product !== null => ScopeTypeEnum::Product,
                default => ScopeTypeEnum::Organisation,
            },
            'default_visibility' => VisibilityEnum::Public,
            'maximum_trust_level' => $trust,
        ]);

        try {
            $report = $this->sync->sync($source);
            if ($source->refresh()->sync_status !== SyncStatusEnum::Ok) {
                $reason = $report['reason'] ?? 'unknown failure';
                throw new RuntimeException('Could not index fixture source '.$name.' ('.(is_string($reason) ? $reason : 'unknown failure').').');
            }

            return [
                'documents' => $this->documents($source, $fixture, $product, $products),
                'revision' => $source->last_synced_commit ?? throw new RuntimeException('Fixture revision is missing for '.$name.'.'),
            ];
        } finally {
            $this->snapshots->forget($source->id);
        }
    }

    /**
     * @param  array<string, Product>  $products
     * @return list<EvalDocument>
     */
    private function documents(Source $source, string $directory, ?Product $product, array $products): array
    {
        $items = Item::query()->where('source_id', $source->id)->get()->keyBy('path');
        $documents = [];
        foreach (File::allFiles($directory) as $file) {
            $path = $file->getRelativePathname();
            $item = $items->get($path);
            $parts = explode("---\n", str_replace("\r\n", "\n", $file->getContents()), 3);
            $frontmatter = Yaml::parse($parts[1] ?? '');
            if ($item === null || ! is_array($frontmatter) || ! is_string($frontmatter['visibility'] ?? null)
                || ! is_string($frontmatter['title'] ?? null) || ! is_string($frontmatter['eval_canary'] ?? null)
                || ! str_contains($parts[2] ?? '', $frontmatter['eval_canary'])) {
                throw new RuntimeException('Missing indexed item or fixture metadata for '.$path.'.');
            }

            // Policy expectations come from the authored fixture, independent of the index.
            $selector = $frontmatter['product'] ?? null;
            $declaredProduct = is_string($selector) && $selector !== 'fleet' ? ($products[$selector]
                ?? throw new RuntimeException('Unknown fixture product in '.$path.'.')) : null;
            $documents[] = [
                'organisation' => $source->organisation_id,
                'product' => $product->id ?? $declaredProduct?->id,
                'visibility' => $frontmatter['visibility'],
                'identifiers' => [$item->id, $path, pathinfo($path, PATHINFO_FILENAME), $frontmatter['title'], $frontmatter['eval_canary']],
            ];
        }

        return $documents;
    }

    private function commit(string $root): void
    {
        $git = Process::path($root)->env([
            // A Git hook can invoke the command with its own repository and index in the environment.
            'GIT_DIR' => false,
            'GIT_WORK_TREE' => false,
            'GIT_COMMON_DIR' => false,
            'GIT_INDEX_FILE' => false,
            'GIT_OBJECT_DIRECTORY' => false,
            'GIT_ALTERNATE_OBJECT_DIRECTORIES' => false,
            'GIT_CONFIG' => false,
            'GIT_CONFIG_PARAMETERS' => false,
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_COUNT' => '0',
            'GIT_AUTHOR_NAME' => 'Eval Fixture',
            'GIT_AUTHOR_EMAIL' => 'fixture@evals.example.test',
            'GIT_AUTHOR_DATE' => '2026-12-14T00:00:00Z',
            'GIT_COMMITTER_NAME' => 'Eval Fixture',
            'GIT_COMMITTER_EMAIL' => 'fixture@evals.example.test',
            'GIT_COMMITTER_DATE' => '2026-12-14T00:00:00Z',
        ]);
        $git->run(['git', 'init', '--quiet', '--initial-branch=main', '--object-format=sha1', '--template='])->throw();
        $git->run(['git', '-c', 'core.autocrlf=input', 'add', '--all'])->throw();
        $git->run(['git', 'commit', '--quiet', '--no-gpg-sign', '-m', 'Public eval fixture'])->throw();
    }
}
