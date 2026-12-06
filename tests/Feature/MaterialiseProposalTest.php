<?php

declare(strict_types=1);

use App\Actions\MaterialiseProposalAction;
use App\Brain\Support\FrontmatterParser;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Jobs\MaterialiseProposalJob;
use App\Models\Activity;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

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
    Process::fake();

    MaterialiseProposalJob::dispatchSync($proposal->id);
    expect($proposal->refresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed);
    $originalError = $proposal->materialisation_error;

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

it('materialises a github proposal as a pushed branch and pull request', function (): void {
    config(['instituta.ingest.github_token' => 'test-token']);

    $organisation = Organisation::factory()->create();
    $source = Source::factory()->github()->create([
        'organisation_id' => $organisation->id,
        'remote_url' => 'https://github.com/example/knowledge',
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

    Process::fake(function (PendingProcess $process) {
        $command = is_array($process->command)
            ? implode(' ', $process->command)
            : (string) $process->command;

        if (str_contains($command, 'rev-parse')) {
            return Process::result(output: "abcdef0123456789abcdef0123456789abcdef01\n");
        }

        return Process::result();
    });

    Http::fake([
        'api.github.com/repos/example/knowledge/pulls' => Http::response([
            'html_url' => 'https://github.com/example/knowledge/pull/42',
        ], 201),
    ]);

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
        && $request['head'] === 'instituta/proposal-'.$proposal->id
        && $request['base'] === 'main');

    Process::assertRan(function (PendingProcess $process): bool {
        return is_array($process->command)
            && in_array('push', $process->command, true)
            && in_array('https://github.com/example/knowledge', $process->command, true)
            && $process->environment['INSTITUTA_GIT_ASKPASS_PASSWORD'] === 'test-token';
    });

    MaterialiseProposalJob::dispatchSync($proposal->id);

    $proposal->refresh()->update(['materialisation_status' => ProposalMaterialisationStatusEnum::Merged]);
    MaterialiseProposalJob::dispatchSync($proposal->id);

    expect($proposal->refresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Merged);
    Http::assertSentCount(1);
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

it('refuses github materialisation without a token', function (): void {
    config(['instituta.ingest.github_token' => null]);

    $organisation = Organisation::factory()->create();
    $source = Source::factory()->github()->create([
        'organisation_id' => $organisation->id,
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

    MaterialiseProposalJob::dispatchSync($proposal->id);

    expect($proposal->refresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed)
        ->and($proposal->materialisation_error)->toContain('INSTITUTA_GITHUB_TOKEN with write access');
    Process::assertDidntRun(fn (PendingProcess $process): bool => is_array($process->command) && in_array('push', $process->command, true));
});

it('retains the proposal with a safe error when a Git repository refuses the review branch', function (): void {
    $source = Source::factory()->github()->create([
        'provider' => SourceProviderEnum::Git,
        'path' => null,
    ]);
    $mirror = storage_path('app/instituta/sources/'.$source->id);
    File::ensureDirectoryExists($mirror.'/.git');

    $proposal = Proposal::factory()->accepted()->for($source)->create([
        'organisation_id' => $source->organisation_id,
        'scope_id' => $source->organisation_id,
        'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);

    Process::fake(fn (PendingProcess $process) => is_array($process->command) && in_array('push', $process->command, true)
        ? Process::result(errorOutput: 'Repository is read-only. Remote diagnostic.', exitCode: 1)
        : Process::result());

    MaterialiseProposalJob::dispatchSync($proposal->id);
    MaterialiseProposalJob::dispatchSync($proposal->id);

    expect($proposal->refresh()->status)->toBe(ProposalStatusEnum::Accepted)
        ->and($proposal->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed)
        ->and($proposal->materialisation_error)->toBe('Instituta could not push a review branch. Check that the repository allows writes, then retry.');
    Process::assertRanTimes(fn (PendingProcess $process): bool => is_array($process->command) && in_array('push', $process->command, true), 1);
});
