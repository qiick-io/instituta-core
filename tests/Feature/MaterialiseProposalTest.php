<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\MaterialiseProposalAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Support\FrontmatterParser;
use App\Enums\GitCredentialKindEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Jobs\MaterialiseProposalJob;
use App\Models\Activity;
use App\Models\GitCredential;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\SourceSyncService;
use Illuminate\Http\Client\Request;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Symfony\Component\Process\Process as GitProcess;

/** Use a fixed public address for the Git transport without performing DNS or a network push. */
function fakeProposalGitResolution(string $host, int $attempts = 1): void
{
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with($host)->times($attempts)->andReturn(['8.8.8.8']);
    if ($host === 'github.com') {
        $resolver->shouldReceive('resolve')->with('api.github.com')->times($attempts)->andReturn(['93.184.215.14']);
    }
    app()->instance(HostResolverContract::class, $resolver);
    app()->forgetInstance(RemoteUrlGuard::class);
}

it('queues materialisation when a proposal is accepted via the API path job', function (): void {
    Queue::fake();

    $organisation = Organisation::factory()->create();
    $proposal = Proposal::factory()->create([
        'organisation_id' => $organisation->id,
        'scope_id' => $organisation->id,
        'status' => ProposalStatusEnum::Accepted,
        'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);

    MaterialiseProposalJob::dispatch($proposal->id);

    Queue::assertPushed(MaterialiseProposalJob::class, fn (MaterialiseProposalJob $job): bool => $job->proposalId === $proposal->id);
});

it('does not retry a recorded source failure when a repository is added later', function (): void {
    $proposal = Proposal::factory()->accepted()->create([
        'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);
    app(ProvisionNativeSourceAction::class)->execute(Organisation::query()->findOrFail($proposal->organisation_id));
    Process::fake();

    MaterialiseProposalJob::dispatchSync($proposal->id);
    expect($proposal->refresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed);
    $originalError = $proposal->materialisation_error;
    expect($originalError)->toStartWith('No writable source is configured for this proposal.');

    Source::factory()->create([
        'organisation_id' => $proposal->organisation_id,
        'local_path' => base_path('tests/Unit/Brain/Fixtures/native'),
        'path' => null,
    ]);

    MaterialiseProposalJob::dispatchSync($proposal->id);

    expect($proposal->refresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed)
        ->and($proposal->materialisation_error)->toBe($originalError)
        ->and($proposal->source_id)->toBeNull();
    expect(Activity::query()->where('event', 'proposal.materialisation_failed')->where('subject_id', $proposal->id)->count())->toBe(1);
    Process::assertNothingRan();
});

it('records a worker failure once without exposing the exception to the reviewer', function (): void {
    $proposal = Proposal::factory()->accepted()->create([
        'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);
    $job = new MaterialiseProposalJob($proposal->id);

    $job->failed(new RuntimeException('worker diagnostic'));
    $job->failed(new RuntimeException('another worker diagnostic'));

    expect($proposal->refresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed)
        ->and($proposal->materialisation_error)->toStartWith('Instituta could not apply this proposal.');
    expect(Activity::query()->where('event', 'proposal.materialisation_failed')->where('subject_id', $proposal->id)->count())->toBe(1);
});

it('fails a previously accepted Git proposal before running Git if its payload contains sensitive content', function (): void {
    $source = Source::factory()->github()->create();
    $proposal = Proposal::factory()->accepted()->create([
        'organisation_id' => $source->organisation_id,
        'scope_id' => $source->organisation_id,
        'source_id' => $source->id,
        'body' => '-----BEGIN PRIVATE KEY-----',
        'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);
    Process::fake();
    Http::fake();

    $result = app(MaterialiseProposalAction::class)->execute($proposal->fresh());

    expect($result->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed)
        ->and($result->materialisation_error)->toBe('Remove secrets or personal data and submit valid UTF-8 text.');
    Process::assertNothingRan();
    Http::assertNothingSent();
});

it('materialises a github proposal as a pushed branch and pull request', function (): void {
    $organisation = Organisation::factory()->create();
    $credential = GitCredential::factory()->for($organisation)->create(['secret' => 'example-organisation-token']);
    $source = Source::factory()->github()->create([
        'organisation_id' => $organisation->id,
        'connection_id' => $credential->id,
        'remote_url' => 'https://GitHub.com/example/knowledge.git',
        'ref' => 'main',
        'path' => null,
    ]);

    $mirror = storage_path('app/instituta/sources/'.$source->id);
    File::ensureDirectoryExists($mirror);
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $mirror);
    File::ensureDirectoryExists($mirror.'/.git');

    $proposal = Proposal::factory()->create([
        'organisation_id' => $organisation->id,
        'scope_id' => $organisation->id,
        'source_id' => $source->id,
        'status' => ProposalStatusEnum::Accepted,
        'action' => ProposalActionEnum::Create,
        'path' => 'rules/new-from-proposal.md',
        'stable_key' => 'rules/new-from-proposal',
        'title' => 'Add new rule',
        'body' => "# New rule\n\nBody stays out of audit.\n",
        'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);

    fakeProposalGitResolution('github.com');
    Process::fake(function (PendingProcess $process) {
        $command = is_array($process->command)
            ? implode(' ', $process->command)
            : (string) $process->command;

        if (str_contains($command, 'help --config')) {
            return Process::result(output: "http.curloptResolve\n");
        }

        if (str_contains($command, 'rev-parse')) {
            return Process::result(output: "abcdef0123456789abcdef0123456789abcdef01\n");
        }

        return Process::result();
    });

    Http::preventStrayRequests()->fake(function (Request $request, array $options) {
        expect($request->url())->toBe('https://api.github.com/repos/example/knowledge/pulls')
            ->and($options['curl'][CURLOPT_CONNECT_TO])->toBe(['::93.184.215.14:443'])
            ->and($options['allow_redirects'])->toBeFalse()
            ->and($options['proxy'])->toBe('');

        return Http::response([
            'html_url' => 'https://github.com/example/knowledge/pull/42',
        ], 201);
    });

    $updated = app(MaterialiseProposalAction::class)->execute($proposal->fresh());

    expect($updated->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Materialised)
        ->and($updated->remote_branch)->toBe('instituta/proposal-'.$proposal->id)
        ->and($updated->remote_pr_url)->toBe('https://github.com/example/knowledge/pull/42')
        ->and($updated->materialised_commit)->toBe('abcdef0123456789abcdef0123456789abcdef01')
        ->and($updated->materialisation_error)->toBeNull();

    $written = storage_path('app/instituta/proposals/'.$proposal->id.'/rules/new-from-proposal.md');
    expect(File::get($written))->toContain('Body stays out of audit');

    // Durable github mirror on disk is untouched (work copy only).
    expect(File::exists($mirror.'/rules/new-from-proposal.md'))->toBeFalse();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.github.com/repos/example/knowledge/pulls'
        && $request->hasHeader('Authorization', 'Bearer example-organisation-token')
        && $request['head'] === 'instituta/proposal-'.$proposal->id
        && $request['base'] === 'main');

    Process::assertRan(function (PendingProcess $process): bool {
        return is_array($process->command)
            && in_array('push', $process->command, true)
            && in_array('http.curloptResolve=github.com:443:8.8.8.8', $process->command, true)
            && in_array('https://github.com:443/example/knowledge.git', $process->command, true)
            && $process->environment['INSTITUTA_GIT_ASKPASS_PASSWORD'] === 'example-organisation-token';
    });

    MaterialiseProposalJob::dispatchSync($proposal->id);

    $proposal->refresh()->update(['materialisation_status' => ProposalMaterialisationStatusEnum::Merged]);
    MaterialiseProposalJob::dispatchSync($proposal->id);

    expect($proposal->refresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Merged);
    Http::assertSentCount(1);
});

it('pushes a fresh branch on retry when GitHub refused the first pull request after its branch was pushed', function (): void {
    $reviewer = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $credential = GitCredential::factory()->for($organisation)->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($reviewer, $organisation, RoleEnum::Owner);
    $remoteUrl = 'https://github.com:443/example/knowledge';
    $source = Source::factory()->github()->for($organisation)->create([
        'remote_url' => $remoteUrl,
        'connection_id' => $credential->id,
        'ref' => 'main',
        'path' => null,
    ]);
    $proposal = Proposal::factory()->accepted()->for($organisation)->for($source)->create([
        'scope_id' => $organisation->id,
        'proposed_by_principal_id' => $principal->id,
        'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);

    $mirror = storage_path('app/instituta/sources/'.$source->id);
    $workspace = storage_path('app/instituta/proposals/'.$proposal->id);
    $bareRemote = storage_path('framework/testing/proposal-remote-'.$proposal->id.'.git');
    $gitEnvironment = [
        'GIT_ALLOW_PROTOCOL' => 'file',
        'GIT_CONFIG_NOSYSTEM' => '1',
        'GIT_CONFIG_GLOBAL' => '/dev/null',
        'GIT_CONFIG_COUNT' => '1',
        'GIT_CONFIG_KEY_0' => 'url.'.$bareRemote.'.insteadOf',
        'GIT_CONFIG_VALUE_0' => $remoteUrl,
        'GIT_DIR' => false,
        'GIT_WORK_TREE' => false,
        'GIT_INDEX_FILE' => false,
    ];
    $git = fn (array $command, string $directory, array $environment = []): GitProcess => new GitProcess(
        $command, $directory, $gitEnvironment + $environment, timeout: 10,
    );

    File::ensureDirectoryExists($mirror);
    File::ensureDirectoryExists($bareRemote);

    try {
        $git(['git', 'init', '--template=', '--bare', '-b', 'main'], $bareRemote)->mustRun();
        $git(['git', 'init', '--template=', '-b', 'main'], $mirror)->mustRun();
        $git(['git', '-c', 'user.name=Instituta', '-c', 'user.email=instituta@localhost', 'commit', '--allow-empty', '-m', 'base'], $mirror)->mustRun();
        $git(['git', 'push', $remoteUrl, 'main'], $mirror)->mustRun();

        // Different commit times reproduce a non-fast-forward push if both attempts reuse a ref.
        $commitDate = '2026-12-06T12:00:00Z';
        fakeProposalGitResolution('github.com', attempts: 2);
        Process::fake(function (PendingProcess $pending) use ($git, &$commitDate): FakeProcessResult {
            if (in_array('help', (array) $pending->command, true)) {
                return Process::result(output: "http.curloptResolve\n");
            }

            expect($pending->command)->toBeArray()->and($pending->command[0])->toBe('git');
            $process = $git($pending->command, $pending->path, [
                'GIT_AUTHOR_DATE' => $commitDate,
                'GIT_COMMITTER_DATE' => $commitDate,
            ] + $pending->environment);
            $process->run();

            return Process::result($process->getOutput(), $process->getErrorOutput(), $process->getExitCode());
        });
        $pullRequestUrl = 'https://github.com/example/knowledge/pull/42';
        Http::preventStrayRequests()->fake(['api.github.com/repos/example/knowledge/pulls' => Http::sequence()
            ->pushStatus(403)
            ->push(['html_url' => $pullRequestUrl], 201)]);
        $initialBranch = 'instituta/proposal-'.$proposal->id;

        MaterialiseProposalJob::dispatchSync($proposal->id);
        expect($proposal->refresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed);
        $initialCommit = $git(['git', 'rev-parse', '--verify', 'refs/heads/'.$initialBranch], $bareRemote)->mustRun()->getOutput();

        $commitDate = '2026-12-06T12:01:00Z';
        $this->actingAs($reviewer)->post(route('review.proposals.retry', $proposal), ['attempt' => 0])
            ->assertRedirect(route('review.proposals.show', $proposal));

        $retryBranch = $initialBranch.'-attempt-1';
        expect($proposal->refresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Materialised)
            ->and($proposal->remote_branch)->toBe($retryBranch)
            ->and($proposal->remote_pr_url)->toBe($pullRequestUrl);
        expect($git(['git', 'rev-parse', '--verify', 'refs/heads/'.$initialBranch], $bareRemote)->mustRun()->getOutput())->toBe($initialCommit);
        expect(trim($git(['git', 'rev-parse', '--verify', 'refs/heads/'.$retryBranch], $bareRemote)->mustRun()->getOutput()))
            ->toBe($proposal->materialised_commit);
        Http::assertSent(fn ($request): bool => $request['head'] === $retryBranch);
    } finally {
        File::deleteDirectory($mirror);
        File::deleteDirectory($workspace);
        File::deleteDirectory($bareRemote);
    }
});

it('keeps local materialisation in a review workspace without mutating the source path', function (): void {
    $fixture = base_path('tests/Unit/Brain/Fixtures/native');
    $organisation = Organisation::factory()->create();
    $source = Source::factory()->create([
        'organisation_id' => $organisation->id,
        'provider' => SourceProviderEnum::Local,
        'local_path' => $fixture,
        'remote_url' => null,
        'path' => null,
    ]);

    $proposal = Proposal::factory()->create([
        'organisation_id' => $organisation->id,
        'scope_id' => $organisation->id,
        'source_id' => $source->id,
        'status' => ProposalStatusEnum::Accepted,
        'action' => ProposalActionEnum::Update,
        'path' => 'rules/coding.md',
        'stable_key' => 'rules/coding',
        'body' => "# Updated locally\n",
        'base_content_hash' => hash('sha256', "rules/coding.md\n".(new FrontmatterParser)->parse(File::get($fixture.'/rules/coding.md'))['body']),
        'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);

    Process::fake(function (PendingProcess $process) {
        $command = is_array($process->command)
            ? implode(' ', $process->command)
            : (string) $process->command;

        if (str_contains($command, 'rev-parse')) {
            return Process::result(output: "localcommit0123456789abcdef0123456789abcd\n");
        }

        return Process::result();
    });

    $original = File::get($fixture.'/rules/coding.md');

    $updated = app(MaterialiseProposalAction::class)->execute($proposal->fresh());

    expect($updated->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::LocalReview)
        ->and($updated->remote_pr_url)->toBeNull()
        ->and(File::get($fixture.'/rules/coding.md'))->toBe($original)
        ->and(File::get(storage_path('app/instituta/proposals/'.$proposal->id.'/rules/coding.md')))
        ->toStartWith("---\ntitle: Coding rules")
        ->toEndWith("---\n# Updated locally\n");
});

it('screens assembled Markdown before committing a frontmatter-only change', function (string $marker): void {
    $source = Source::factory()->create(['path' => null]);
    $fixture = storage_path('framework/testing/screened-proposal-'.$source->id);
    $contents = "# Existing note\n\n".$marker."\n";
    File::ensureDirectoryExists($fixture);
    File::put($fixture.'/note.md', $contents);
    config(['instituta.ingest.local_source_roots' => [dirname($fixture)]]);
    $source->update(['local_path' => $fixture]);

    $proposal = Proposal::factory()->accepted()->create([
        'organisation_id' => $source->organisation_id,
        'scope_id' => $source->organisation_id,
        'source_id' => $source->id,
        'action' => ProposalActionEnum::Update,
        'path' => 'note.md',
        'body' => null,
        'frontmatter_changes' => ['title' => 'New title'],
        'base_content_hash' => hash('sha256', "note.md\n".$contents),
        'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);
    $workspace = storage_path('app/instituta/proposals/'.$proposal->id);
    Process::fake();

    try {
        $result = app(MaterialiseProposalAction::class)->execute($proposal->fresh());

        expect($result->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed)
            ->and($result->materialisation_error)->toBe('Remove secrets or personal data and submit valid UTF-8 text.')
            ->and(File::get($workspace.'/note.md'))->toBe($contents);
        Process::assertNotRan(fn (PendingProcess $process): bool => in_array('commit', (array) $process->command, true));
    } finally {
        File::deleteDirectory($fixture);
        File::deleteDirectory($workspace);
    }
})->with([
    'literal PEM header' => ['-----BEGIN PRIVATE KEY-----'],
    'obfuscated PEM header' => ["-----BEGIN\u{200B} PRIVATE%20KEY-----"],
]);

it('preserves managed rule export bytes while materialising repository proposals', function (ProposalActionEnum $action, ?string $body, ?string $anchor, bool $isAllowed): void {
    $source = Source::factory()->create(['path' => null]);
    $fixture = storage_path('framework/testing/managed-rule-proposal-'.$source->id);
    File::ensureDirectoryExists($fixture);
    config(['instituta.ingest.local_source_roots' => [dirname($fixture)]]);
    $source->update(['local_path' => $fixture]);

    $block = "<!-- instituta-rules:begin digest=sample -->\r\n## Exported\r\n\r\nUse the checklist.\r\n<!-- instituta-rules:end -->\r\n";
    $before = "---\ntitle: Support handbook\n---\n\n## Before\n\nOpen the request.\n\n";
    $after = "\n## After\n\nRecord the outcome.\n";
    $contents = $before.$block.$after;
    File::put($fixture.'/AGENTS.md', $contents);
    $proposal = Proposal::factory()->accepted()->create([
        'organisation_id' => $source->organisation_id,
        'scope_id' => $source->organisation_id,
        'source_id' => $source->id,
        'action' => $action,
        'path' => 'AGENTS.md',
        'body' => $body === 'same block' ? str_replace('Open the request.', 'Open the request today.', $contents) : $body,
        'section_anchor' => $anchor,
        'base_section_hash' => match ($anchor) {
            'before' => ItemSection::hashOf("## Before\n\nOpen the request."),
            'before/after' => ItemSection::hashOf("## After\n\nRecord the outcome."),
            default => null,
        },
        'base_content_hash' => hash('sha256', "AGENTS.md\n".$contents),
        'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);
    $workspace = storage_path('app/instituta/proposals/'.$proposal->id);
    Process::fake();

    try {
        $result = app(MaterialiseProposalAction::class)->execute($proposal->fresh());

        expect(File::get($fixture.'/AGENTS.md'))->toBe($contents);
        if ($isAllowed) {
            expect($result->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::LocalReview)
                ->and(File::get($workspace.'/AGENTS.md'))->toBe(str_replace('Open the request.', 'Open the request today.', $contents));
        } else {
            expect($result->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Conflict)
                ->and($result->materialisation_error)->toContain('managed Instituta rule export')
                ->and(File::get($workspace.'/AGENTS.md'))->toBe($contents);
            Process::assertNotRan(fn (PendingProcess $process): bool => in_array('commit', (array) $process->command, true));
        }
    } finally {
        File::deleteDirectory($fixture);
        File::deleteDirectory($workspace);
    }
})->with([
    'replace only ordinary text' => [ProposalActionEnum::Update, 'same block', null, true],
    'edit a section containing the block' => [ProposalActionEnum::Update, "## Before\n\nOpen the request today.", 'before', true],
    'inject an unpaired begin from a section edit' => [ProposalActionEnum::Update, "## After\n\nRecord the outcome.\n\n<!-- instituta-rules:begin -->", 'before/after', false],
    'drop the block' => [ProposalActionEnum::Update, "## Before\n\nOpen the request today.", null, false],
    'change the block' => [ProposalActionEnum::Update, "<!-- instituta-rules:begin digest=sample -->\nDifferent guidance.\n<!-- instituta-rules:end -->\n", null, false],
    'delete the file' => [ProposalActionEnum::Delete, null, null, false],
    'create over the file' => [ProposalActionEnum::Create, "## New file\n", null, false],
]);

it('marks a managed whole-file proposal merged using its materialised frontmatter', function (bool $hasFrontmatterChanges): void {
    $source = Source::factory()->create(['path' => null]);
    $fixture = storage_path('framework/testing/managed-rule-merge-'.$source->id);
    File::ensureDirectoryExists($fixture);
    config(['instituta.ingest.local_source_roots' => [dirname($fixture)]]);
    $source->update(['local_path' => $fixture]);

    $filename = 'AGENTS.md';
    $frontmatter = "---\ntitle: Support handbook\n---\n";
    $block = "<!-- instituta-rules:begin -->\n## Exported\n\nUse the checklist.\n<!-- instituta-rules:end -->\n";
    $file = $fixture.'/'.$filename;
    File::put($file, $frontmatter."## Before\n\nOpen the request.\n\n".$block);
    Process::fake();

    $sync = app(SourceSyncService::class);
    $sync->sync($source->fresh());
    $item = Item::query()->where('source_id', $source->id)->sole();
    $proposal = Proposal::factory()->accepted()->create([
        'organisation_id' => $source->organisation_id,
        'scope_id' => $source->organisation_id,
        'source_id' => $source->id,
        'action' => ProposalActionEnum::Update,
        'path' => $filename,
        'stable_key' => $item->stable_key,
        'body' => ($hasFrontmatterChanges ? $frontmatter : '')."## Before\n\nOpen the request today.\n\n".$block,
        'frontmatter_changes' => $hasFrontmatterChanges ? ['title' => 'Updated handbook'] : null,
        'base_content_hash' => $item->content_hash,
        'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);
    $workspace = storage_path('app/instituta/proposals/'.$proposal->id);

    try {
        expect(app(MaterialiseProposalAction::class)->execute($proposal)->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::LocalReview);
        $materialised = File::get($workspace.'/'.$filename);
        File::put($file, str_replace('today.', 'tomorrow.', $materialised));
        $sync->sync($source->fresh());
        expect($proposal->fresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::LocalReview);

        File::put($file, $materialised);
        $sync->sync($source->fresh());
        expect($proposal->fresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Merged)
            ->and($proposal->fresh()->item_revision_id)->toBeUuid();
    } finally {
        File::deleteDirectory($fixture);
        File::deleteDirectory($workspace);
    }
})->with([
    'preserve source frontmatter' => [false],
    'apply explicit frontmatter changes' => [true],
]);

it('refuses unsafe relative paths', function (): void {
    $organisation = Organisation::factory()->create();
    $source = Source::factory()->create([
        'organisation_id' => $organisation->id,
        'provider' => SourceProviderEnum::Local,
        'local_path' => base_path('tests/Unit/Brain/Fixtures/native'),
        'path' => null,
    ]);

    $proposal = Proposal::factory()->create([
        'organisation_id' => $organisation->id,
        'scope_id' => $organisation->id,
        'source_id' => $source->id,
        'status' => ProposalStatusEnum::Accepted,
        'path' => '../escape.md',
        'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);

    Process::fake();

    expect(fn () => app(MaterialiseProposalAction::class)->execute($proposal->fresh()))
        ->toThrow(InvalidArgumentException::class);

    expect($proposal->fresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed);
});

it('refuses to publish without a writable credential', function (SourceProviderEnum $provider, bool $isReadOnly = false): void {
    // A worker with obsolete cached configuration must still ignore the old instance token.
    config(['instituta.ingest.github_token' => 'example-obsolete-instance-token']);

    $organisation = Organisation::factory()->create();
    $credential = $isReadOnly ? GitCredential::factory()->for($organisation)->create(['is_read_only' => true]) : null;
    $source = Source::factory()->github()->create([
        'organisation_id' => $organisation->id,
        'provider' => $provider,
        'connection_id' => $credential?->id,
        'remote_url' => 'https://github.com/example/knowledge',
        'path' => null,
    ]);

    $mirror = storage_path('app/instituta/sources/'.$source->id);
    File::ensureDirectoryExists($mirror);
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $mirror);
    File::ensureDirectoryExists($mirror.'/.git');

    $proposal = Proposal::factory()->create([
        'organisation_id' => $organisation->id,
        'scope_id' => $organisation->id,
        'source_id' => $source->id,
        'status' => ProposalStatusEnum::Accepted,
        'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);

    Process::fake();
    Http::preventStrayRequests()->fake();

    MaterialiseProposalJob::dispatchSync($proposal->id);

    expect($proposal->refresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed)
        ->and($proposal->materialisation_error)->toContain('needs a writable source credential');
    Process::assertNothingRan();
    Http::assertNothingSent();
})->with([
    'GitHub without a linked credential' => [SourceProviderEnum::Github, false],
    'Git without a linked credential' => [SourceProviderEnum::Git, false],
    'GitHub with an onboarding connection' => [SourceProviderEnum::Github, true],
]);

it('refuses GitHub publishing on any other Git host', function (): void {
    config(['instituta.ingest.git_allowed_hosts' => 'git.example.com:443']);
    $credential = GitCredential::factory()->forHost('git.example.com')->create();
    $source = Source::factory()->github()->create([
        'organisation_id' => $credential->organisation_id,
        'connection_id' => $credential->id,
        'remote_url' => 'https://git.example.com/team/knowledge',
    ]);
    $proposal = Proposal::factory()->accepted()->for($source)->create([
        'organisation_id' => $source->organisation_id,
        'scope_id' => $source->organisation_id,
        'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);
    Process::fake();
    Http::preventStrayRequests()->fake();

    MaterialiseProposalJob::dispatchSync($proposal->id);

    expect($proposal->refresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed)
        ->and($proposal->materialisation_error)->toContain('Configure a github.com repository URL');
    Process::assertNothingRan();
    Http::assertNothingSent();
});

it('retains the proposal with a safe error when a Git repository refuses the review branch', function (): void {
    config(['instituta.ingest.git_allowed_hosts' => 'git.example.com:443']);
    $credential = GitCredential::factory()->forHost('git.example.com')->create([
        'kind' => GitCredentialKindEnum::UsernameToken,
        'username' => 'example-reviewer',
        'secret' => 'example-git-publish-token',
    ]);
    $source = Source::factory()->github()->create([
        'organisation_id' => $credential->organisation_id,
        'provider' => SourceProviderEnum::Git,
        'remote_url' => 'https://git.example.com/team/knowledge',
        'connection_id' => $credential->id,
        'path' => null,
    ]);
    $mirror = storage_path('app/instituta/sources/'.$source->id);
    File::ensureDirectoryExists($mirror.'/.git');

    $proposal = Proposal::factory()->accepted()->for($source)->create([
        'organisation_id' => $source->organisation_id,
        'scope_id' => $source->organisation_id,
        'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);

    fakeProposalGitResolution('git.example.com');
    Process::fake(fn (PendingProcess $process) => match (true) {
        in_array('help', (array) $process->command, true) => Process::result(output: "http.curloptResolve\n"),
        in_array('push', (array) $process->command, true) => Process::result(errorOutput: 'Repository is read-only. Remote diagnostic.', exitCode: 1),
        default => Process::result(),
    });
    Http::preventStrayRequests()->fake();

    MaterialiseProposalJob::dispatchSync($proposal->id);
    MaterialiseProposalJob::dispatchSync($proposal->id);

    expect($proposal->refresh()->status)->toBe(ProposalStatusEnum::Accepted)
        ->and($proposal->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed)
        ->and($proposal->materialisation_error)->toBe('Instituta could not push a review branch. Check that the linked Git credential can write to the repository, then retry.');
    Process::assertRanTimes(fn (PendingProcess $process): bool => is_array($process->command) && in_array('push', $process->command, true), 1);
    Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command)
        && in_array('push', $process->command, true)
        && in_array('http.curloptResolve=git.example.com:443:8.8.8.8', $process->command, true)
        && in_array('http.followRedirects=false', $process->command, true)
        && in_array('credential.helper=', $process->command, true)
        && ! str_contains(implode(' ', $process->command), 'example-git-publish-token')
        && $process->environment['HOME'] === '/dev/null'
        && $process->environment['GIT_CONFIG_GLOBAL'] === '/dev/null'
        && $process->environment['GIT_CONFIG_NOSYSTEM'] === '1'
        && $process->environment['GIT_ALLOW_PROTOCOL'] === 'https'
        && $process->environment['INSTITUTA_GIT_ASKPASS_USERNAME'] === 'example-reviewer'
        && $process->environment['INSTITUTA_GIT_ASKPASS_PASSWORD'] === 'example-git-publish-token');
    Http::assertNothingSent();
});
