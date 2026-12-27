<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Support\FrontmatterParser;
use App\Brain\Support\ManagedRuleBlocksService;
use App\Brain\Support\MarkdownStructureParser;
use App\Data\ResolvedGitAuthData;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Exceptions\ProposalConflictException;
use App\Exceptions\ProposalTargetUnavailableException;
use App\Models\ItemSection;
use App\Models\Proposal;
use App\Models\Source;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use Qiick\Outbound\Ssrf\UnsafeUrlException;
use RuntimeException;
use Throwable;

/**
 * Turns an accepted proposal into a reviewable git change (branch + PR on GitHub).
 *
 * Never updates the brain index and never mutates a local source path in place:
 * work happens under storage/app/instituta/proposals/{id}.
 *
 * Updates and deletes are checked against the version their author read before anything is
 * written (#198): a whole-file change needs the file's content hash to match, a one-section
 * edit only that section's hash (other sections may have changed). A mismatch ends in
 * `conflict`, never in an overwrite.
 *
 * @phpstan-type GitPublishingTarget array{remote: array{url: string, host: string, port: int}, auth: ResolvedGitAuthData, githubRepository: array{string, string}|null}
 */
final class MaterialiseProposalService
{
    private const string NO_WRITABLE_SOURCE = 'No writable source is configured for this proposal. Reopen it with an explicit source_id.';

    private const string NEEDS_WRITABLE_CREDENTIAL = 'This proposal needs a writable source credential. Link a Git credential with write access under Settings → Sources, then retry.';

    private const string MANAGED_RULE_CONFLICT = 'The proposal would change a managed Instituta rule export. Edit an ordinary section or update the export through its own pull request.';

    public function __construct(
        private readonly DenylistGuardService $denylist = new DenylistGuardService,
        private readonly FrontmatterParser $frontmatter = new FrontmatterParser,
        private readonly MarkdownStructureParser $structure = new MarkdownStructureParser,
        private readonly FrontmatterEditorService $frontmatterEditor = new FrontmatterEditorService,
        private readonly ActivityEventLoggerService $activity = new ActivityEventLoggerService,
        private readonly GitSourceSyncService $git = new GitSourceSyncService,
        private readonly ProposalContentScreeningService $screening = new ProposalContentScreeningService,
    ) {}

    /**
     * @side-effect Writes a review workspace, runs git, may call the GitHub API; updates proposal materialisation columns (never logs body).
     */
    public function materialise(Proposal $proposal): Proposal
    {
        if ($proposal->status !== ProposalStatusEnum::Accepted) {
            throw new InvalidArgumentException('Only accepted proposals can be materialised.');
        }

        if ($proposal->materialisation_status !== null
            && $proposal->materialisation_status !== ProposalMaterialisationStatusEnum::Pending) {
            return $proposal;
        }

        try {
            $source = $this->resolveSource($proposal);

            if ($source === null) {
                return $this->recordFailure($proposal, self::NO_WRITABLE_SOURCE);
            }

            $this->screening->assertSafe([
                $proposal->stable_key, $proposal->title, $proposal->path, $proposal->area, $proposal->body, $proposal->section_anchor,
            ], $proposal->frontmatter_changes);
            $this->denylist->assertAllowed($proposal->title.' '.$proposal->path, $source->remote_url, $source->local_path);
            $this->assertSafeRelativePath($proposal->path);
            $target = $source->provider === SourceProviderEnum::Local ? null : $this->publishingTarget($source);

            $branch = 'instituta/proposal-'.$proposal->id;
            // A failed attempt can already have published a commit on its review branch.
            if ($proposal->materialisation_attempt > 0) {
                $branch .= '-attempt-'.$proposal->materialisation_attempt;
            }

            [$repoRoot, $contentRoot] = $this->prepareWorkspace($proposal, $source);
            $this->ensureGitRepository($repoRoot);
            $this->checkoutBranch($repoRoot, $branch, $source->ref ?? 'main');
            $materialisedContentHash = $this->applyChange($contentRoot, $proposal);
            $commit = $this->commitChange($repoRoot, $proposal, $source->path);
            $result = $target === null
                ? ['status' => ProposalMaterialisationStatusEnum::LocalReview, 'pr_url' => null]
                : $this->publish($repoRoot, $proposal, $source, $branch, $target);

            $proposal->forceFill([
                'materialisation_status' => $result['status'],
                'remote_branch' => $branch,
                'remote_pr_url' => $result['pr_url'],
                'materialised_commit' => $commit,
                'materialised_content_hash' => $materialisedContentHash,
                'materialised_at' => now(),
                'materialisation_error' => null,
            ])->save();
        } catch (ProposalTargetUnavailableException|ContractException $unavailable) {
            return $this->recordFailure($proposal, $unavailable->getMessage());
        } catch (ProposalConflictException $conflict) {
            // Not retried: the author has to re-read and propose again.
            $proposal->forceFill([
                'materialisation_status' => ProposalMaterialisationStatusEnum::Conflict,
                'materialisation_error' => mb_substr($conflict->getMessage(), 0, 1000),
            ])->save();

            return $proposal->refresh();
        } catch (Throwable $exception) {
            $this->recordFailure($proposal);

            throw $exception;
        }

        return $proposal->refresh();
    }

    /** Persists and audits a terminal failure once, including failures reported by the queue worker. */
    public function recordFailure(
        Proposal $proposal,
        string $message = 'Instituta could not apply this proposal. Check the repository, then retry.',
    ): Proposal {
        $proposal->getConnection()->transaction(function () use ($proposal, $message): void {
            $updated = Proposal::query()->whereKey($proposal->id)
                ->where('status', ProposalStatusEnum::Accepted)
                ->where('materialisation_attempt', $proposal->materialisation_attempt)
                ->where(fn ($query) => $query->whereNull('materialisation_status')
                    ->orWhere('materialisation_status', ProposalMaterialisationStatusEnum::Pending))
                ->update([
                    'materialisation_status' => ProposalMaterialisationStatusEnum::Failed,
                    'materialisation_error' => $message,
                ]);

            if ($updated === 1) {
                $this->activity->log('brain', 'proposal.materialisation_failed', 'proposal.materialisation_failed', $proposal, properties: [
                    'organisation_id' => $proposal->organisation_id,
                    'proposal_id' => $proposal->id,
                    'attempt' => $proposal->materialisation_attempt,
                    'reason' => $message,
                ]);
            }
        });

        return $proposal->refresh();
    }

    private function resolveSource(Proposal $proposal): ?Source
    {
        if ($proposal->source_id === null) {
            return null;
        }

        $sources = Source::query()->useWritePdo()->syncable()->where('organisation_id', $proposal->organisation_id);

        // A create retains the exact scope it was submitted to even if the source moves.
        if ($proposal->action === ProposalActionEnum::Create) {
            $sources->where('scope_type', $proposal->scope_type)
                ->where('company_id', $proposal->company_id)->where('product_id', $proposal->product_id);
        } else {
            match ($proposal->scope_type) {
                ScopeTypeEnum::Organisation => null,
                ScopeTypeEnum::Company => $sources->where('company_id', $proposal->scope_id),
                ScopeTypeEnum::Product => $sources->where('product_id', $proposal->scope_id),
            };

        }

        return $sources->find($proposal->source_id);
    }

    private function assertSafeRelativePath(string $path): void
    {
        if ($path === ''
            || str_starts_with($path, '/')
            || str_contains($path, '..')
            || str_contains($path, "\0")) {
            throw new InvalidArgumentException('Proposal path is not a safe relative path.');
        }
    }

    /**
     * @return array{0: string, 1: string} repo root (with .git) and content root (optional source.path).
     */
    private function prepareWorkspace(Proposal $proposal, Source $source): array
    {
        $repoRoot = storage_path('app/instituta/proposals/'.$proposal->id);
        File::ensureDirectoryExists(dirname($repoRoot));

        if (is_dir($repoRoot)) {
            File::deleteDirectory($repoRoot);
        }

        $paths = app(SourcePathService::class);
        $origin = match ($source->provider) {
            SourceProviderEnum::Local => $paths->root($source->local_path, shouldRequireCanonical: true),
            SourceProviderEnum::Git, SourceProviderEnum::Github => storage_path('app/instituta/sources/'.$source->id),
            SourceProviderEnum::Native => throw new ProposalTargetUnavailableException(self::NO_WRITABLE_SOURCE),
        };

        if (! is_dir($origin)) {
            throw new ProposalTargetUnavailableException('The repository has no source workspace. Sync it under Settings → Sources, then retry.');
        }

        if ($source->provider === SourceProviderEnum::Local) {
            $originState = $paths->directoryState($origin);
            $paths->subdirectory($origin, $source->path);
            $this->denylist->assertAllowed($source->name, null, $origin);
            $paths->copyLocalTree($origin, $repoRoot, $originState);
        } else {
            $paths->assertNoSymlinks($origin);
            File::copyDirectory($origin, $repoRoot);
        }

        return [$repoRoot, $paths->subdirectory($repoRoot, $source->path)];
    }

    private function ensureGitRepository(string $workspace): void
    {
        if (is_dir($workspace.DIRECTORY_SEPARATOR.'.git')) {
            return;
        }

        $init = $this->runGit($workspace, ['init']);
        if ($init->failed()) {
            throw new RuntimeException('git init failed: '.trim($init->errorOutput().' '.$init->output()));
        }

        $this->runGit($workspace, ['config', 'user.email', 'instituta@localhost']);
        $this->runGit($workspace, ['config', 'user.name', 'Instituta']);
    }

    private function checkoutBranch(string $workspace, string $branch, string $baseRef): void
    {
        $checkoutBase = $this->runGit($workspace, ['checkout', $baseRef]);
        if ($checkoutBase->failed()) {
            // Fresh init / fixture without the named ref: stay on current HEAD.
        }

        $checkout = $this->runGit($workspace, ['checkout', '-B', $branch]);
        if ($checkout->failed()) {
            throw new RuntimeException('git checkout failed: '.trim($checkout->errorOutput().' '.$checkout->output()));
        }
    }

    /** Return the exact file hash for a whole-file edit that preserves a managed export. */
    private function applyChange(string $workspace, Proposal $proposal): ?string
    {
        $absolutePath = $workspace.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $proposal->path);
        $realWorkspace = realpath($workspace);

        if ($realWorkspace === false) {
            throw new RuntimeException('Review workspace is not readable.');
        }

        $contents = $proposal->body ?? '';
        $currentContents = is_file($absolutePath) ? file_get_contents($absolutePath) : null;
        if ($currentContents === false) {
            throw new ProposalConflictException('The source file could not be read; re-read and propose again.');
        }

        $currentBlocks = ManagedRuleBlocksService::blocks($currentContents ?? '');
        $currentMarkers = ManagedRuleBlocksService::markerLines($currentContents ?? '');

        if ($proposal->action !== ProposalActionEnum::Create) {
            if ($currentContents === null) {
                throw new ProposalConflictException('The file no longer exists in the source; re-read and propose again.');
            }

            app(GapDraftPolicyService::class)->assertStillApplies($proposal, $currentContents);

            if ($proposal->section_anchor !== null) {
                $contents = $this->replaceSection($currentContents, $proposal);
            } else {
                $this->assertFileUnchanged($currentContents, $proposal);
                // A frontmatter-only proposal keeps the body as it is (#219).
                $contents = $proposal->body === null || $proposal->body === ''
                    ? $currentContents
                    : $this->keepFrontmatter($currentContents, $contents);
            }

            if ($proposal->frontmatter_changes !== null && $proposal->frontmatter_changes !== []) {
                $contents = $this->frontmatterEditor->apply($contents, $proposal->frontmatter_changes);
            }
        }

        if ($currentMarkers !== [] && in_array($proposal->action, [ProposalActionEnum::Create, ProposalActionEnum::Delete], true)) {
            throw new ProposalConflictException(self::MANAGED_RULE_CONFLICT);
        }

        if ($proposal->action === ProposalActionEnum::Delete) {
            unlink($absolutePath);

            return null;
        }

        // Request bodies arrive trimmed; a text file ends with exactly one newline.
        if ($contents !== '' && $currentBlocks === []) {
            $contents = rtrim($contents, "\r\n")."\n";
        }

        if (ManagedRuleBlocksService::markerLines($contents) !== $currentMarkers
            || ManagedRuleBlocksService::blocks($contents) !== $currentBlocks) {
            throw new ProposalConflictException(self::MANAGED_RULE_CONFLICT);
        }

        // A section or frontmatter edit can preserve text that was not in the proposal.
        $this->screening->assertSafe([$contents]);
        File::ensureDirectoryExists(dirname($absolutePath));

        if (file_put_contents($absolutePath, $contents) === false) {
            throw new RuntimeException('Failed to write proposal body into the review workspace.');
        }

        $realFile = realpath($absolutePath);
        if ($realFile === false || ! str_starts_with($realFile, $realWorkspace.DIRECTORY_SEPARATOR)) {
            @unlink($absolutePath);
            throw new InvalidArgumentException('Proposal path escaped the review workspace.');
        }

        return $currentBlocks !== [] && $proposal->section_anchor === null && $proposal->body !== null && $proposal->body !== ''
            ? hash('sha256', $proposal->path."\n".$contents)
            : null;
    }

    /**
     * @throws ProposalConflictException When the file is not the version the author read.
     */
    private function assertFileUnchanged(string $currentContents, Proposal $proposal): void
    {
        $currentHash = ManagedRuleBlocksService::wholeFileHash($proposal->path, $currentContents)
            ?? hash('sha256', $proposal->path."\n".$this->frontmatter->parse($currentContents)['body']);

        if ($proposal->base_content_hash === null || ! hash_equals($proposal->base_content_hash, $currentHash)) {
            throw new ProposalConflictException('The file changed after the proposal was written; re-read and propose again.');
        }
    }

    /**
     * Readers see an item's body and fields, not its raw frontmatter: a whole-file update
     * without frontmatter fences keeps the file's current frontmatter instead of dropping it.
     */
    private function keepFrontmatter(string $currentContents, string $proposedContents): string
    {
        if (str_starts_with(ltrim($proposedContents), '---')) {
            return $proposedContents;
        }

        $currentBody = $this->frontmatter->parse($currentContents)['body'];
        $frontmatterPrefix = substr($currentContents, 0, strlen($currentContents) - strlen($currentBody));

        return $frontmatterPrefix.$proposedContents;
    }

    /**
     * The file with only the proposal's section replaced (heading line included); frontmatter
     * and every other section stay byte for byte as they are.
     *
     * @throws ProposalConflictException When the section is gone or changed since the author read it.
     */
    private function replaceSection(string $currentContents, Proposal $proposal): string
    {
        $visibleContents = ManagedRuleBlocksService::strip($currentContents);
        $body = $this->frontmatter->parse($visibleContents)['body'];
        $prefixLength = strlen($visibleContents) - strlen($body);

        $section = null;
        foreach ($this->structure->parse($body, $proposal->path)['sections'] as $candidate) {
            if ($candidate->anchor === $proposal->section_anchor) {
                $section = $candidate;

                break;
            }
        }

        if ($section === null || $section->startLine < 1) {
            throw new ProposalConflictException('The section no longer exists in the file; re-read and propose again.');
        }

        $currentSectionHash = ItemSection::hashOf($section->markdown);
        if ($proposal->base_section_hash === null || $currentSectionHash === null || ! hash_equals($proposal->base_section_hash, $currentSectionHash)) {
            throw new ProposalConflictException('The section changed after the proposal was written; re-read and propose again.');
        }

        $bodyLines = preg_split('/\r\n|\n|\r/', $body, flags: PREG_SPLIT_OFFSET_CAPTURE) ?: [];
        $start = $bodyLines[$section->startLine - 1][1] ?? strlen($body);
        $end = $bodyLines[$section->endLine][1] ?? strlen($body);
        // The separator can span a managed block. Keep those original line endings and blank lines.
        $end = $start + strlen(rtrim(substr($body, $start, $end - $start), "\r\n"));

        return ManagedRuleBlocksService::replaceVisibleRange(
            $currentContents, $prefixLength + $start, $prefixLength + $end, rtrim($proposal->body ?? ''),
        );
    }

    private function commitChange(string $repoRoot, Proposal $proposal, ?string $sourceSubdir): string
    {
        $relativePath = ($sourceSubdir !== null && $sourceSubdir !== '')
            ? trim($sourceSubdir, '/').'/'.$proposal->path
            : $proposal->path;

        $add = $this->runGit($repoRoot, ['add', '-A', '--', $relativePath]);
        if ($add->failed()) {
            throw new RuntimeException('git add failed: '.trim($add->errorOutput().' '.$add->output()));
        }

        $message = 'instituta: '.$proposal->action->value.' '.$proposal->stable_key;
        $commit = $this->runGit($repoRoot, [
            '-c',
            'user.email=instituta@localhost',
            '-c',
            'user.name=Instituta',
            'commit',
            '-m',
            $message,
            '--allow-empty',
        ]);
        if ($commit->failed()) {
            throw new RuntimeException('git commit failed: '.trim($commit->errorOutput().' '.$commit->output()));
        }

        $rev = $this->runGit($repoRoot, ['rev-parse', 'HEAD']);
        if ($rev->failed()) {
            throw new RuntimeException('git rev-parse failed: '.trim($rev->errorOutput().' '.$rev->output()));
        }

        $hash = trim($rev->output());

        return $hash !== '' ? $hash : 'HEAD';
    }

    /**
     * Local Git steps also run with isolated config so host hooks and filters stay out of the review workspace.
     *
     * @param  list<string>  $arguments
     */
    private function runGit(string $workspace, array $arguments): ProcessResult
    {
        return Process::path($workspace)->env(array_replace($this->git->environment(), ['GIT_ALLOW_PROTOCOL' => '']))
            ->run(['git', '-c', 'core.hooksPath=/dev/null', ...$arguments]);
    }

    /**
     * Fail before opening a review workspace when the source cannot authorise a write.
     *
     * @return GitPublishingTarget
     */
    private function publishingTarget(Source $source): array
    {
        try {
            $remote = $this->git->validateRemote($source->remote_url);
        } catch (InvalidArgumentException) {
            throw new ProposalTargetUnavailableException('Configure an approved HTTPS repository URL under Settings → Sources, then retry.');
        }

        try {
            $auth = app(ResolveGitAuthService::class)->forSource($source, $remote['host']);
        } catch (RuntimeException) {
            throw new ProposalTargetUnavailableException(self::NEEDS_WRITABLE_CREDENTIAL);
        }

        if ($auth === null || $auth->credential?->is_read_only) {
            throw new ProposalTargetUnavailableException(self::NEEDS_WRITABLE_CREDENTIAL);
        }

        return [
            'remote' => $remote,
            'auth' => $auth,
            'githubRepository' => $source->provider === SourceProviderEnum::Github ? $this->githubRepository($remote) : null,
        ];
    }

    /**
     * @param  GitPublishingTarget  $target
     * @return array{status: ProposalMaterialisationStatusEnum, pr_url: string|null}
     */
    private function publish(
        string $workspace,
        Proposal $proposal,
        Source $source,
        string $branch,
        array $target,
    ): array {
        $this->pushReviewBranch($workspace, $target['remote'], $branch, $target['auth']);

        if ($target['githubRepository'] === null) {
            return ['status' => ProposalMaterialisationStatusEnum::Materialised, 'pr_url' => null];
        }

        [$owner, $repo] = $target['githubRepository'];
        $base = $source->ref !== null && $source->ref !== '' ? $source->ref : 'main';

        $response = Http::connectTimeout(3)
            ->timeout(20)
            ->withoutRedirecting()
            ->withToken($target['auth']->password)
            ->acceptJson()
            ->asJson()
            ->post("https://api.github.com/repos/{$owner}/{$repo}/pulls", [
                'title' => $proposal->title,
                'head' => $branch,
                'base' => $base,
                'body' => 'Instituta proposal `'.$proposal->id."`.\n\nStable key: `{$proposal->stable_key}`\nAction: `{$proposal->action->value}`\n",
            ]);

        if (in_array($response->status(), [401, 403, 404], true)) {
            throw new ProposalTargetUnavailableException('GitHub refused to open a pull request. Give the linked Git credential permission to create pull requests, then retry.');
        }

        if ($response->failed()) {
            throw new RuntimeException('GitHub pull request create failed (HTTP '.$response->status().').');
        }

        $prUrl = $response->json('html_url');
        if (! is_string($prUrl) || $prUrl === '') {
            throw new RuntimeException('GitHub pull request create returned no html_url.');
        }

        return [
            'status' => ProposalMaterialisationStatusEnum::Materialised,
            'pr_url' => $prUrl,
        ];
    }

    /**
     * Use the same HTTPS pin and isolated environment as source sync, with no inherited credential helpers.
     *
     * @param  array{url: string, host: string, port: int}  $remote
     */
    private function pushReviewBranch(string $workspace, array $remote, string $branch, #[\SensitiveParameter] ResolvedGitAuthData $auth): void
    {
        try {
            $transport = $this->git->pinnedHttpOptions($remote);
        } catch (UnsafeUrlException) {
            throw new ProposalTargetUnavailableException('The Git repository destination was refused. Check the repository URL, then retry.');
        }

        $environment = $this->git->environment();
        $this->git->requireCurloptResolveSupport($workspace, $environment, Config::integer('instituta.ingest.git_max_mib') * 1024 * 1024);
        [$environment, $authOptions] = app(GitCredentialAuthEnvironmentService::class)->apply($environment, $auth, $remote['host'], $remote['port']);

        try {
            $push = Process::path($workspace)->env($environment)->timeout(Config::integer('instituta.ingest.git_timeout_seconds'))
                ->quietly()->run([
                    'git', '-c', 'core.hooksPath=/dev/null', '-c', 'credential.helper=',
                    ...$transport, ...$authOptions,
                    'push', '-u', '--no-recurse-submodules', '--', $remote['url'], 'HEAD:'.$branch,
                ]);
        } catch (ProcessTimedOutException) {
            throw new ProposalTargetUnavailableException('The Git push timed out. Check the repository connection, then retry.');
        }

        if ($push->failed()) {
            throw new ProposalTargetUnavailableException('Instituta could not push a review branch. Check that the linked Git credential can write to the repository, then retry.');
        }
    }

    /**
     * Only use a github.com credential for the public GitHub API and the matching repository.
     *
     * @param  array{url: string, host: string, port: int}  $remote
     * @return array{string, string}
     */
    private function githubRepository(array $remote): array
    {
        $path = parse_url($remote['url'], PHP_URL_PATH);
        if ($remote['host'] !== 'github.com' || $remote['port'] !== 443 || ! is_string($path)
            || preg_match('#\A/(?P<owner>[a-zA-Z0-9-]+)/(?P<repo>[a-zA-Z0-9_.-]+?)(?:\.git)?/?\z#', $path, $matches) !== 1
            || in_array($matches['repo'], ['.', '..'], true)) {
            throw new ProposalTargetUnavailableException('Configure a github.com repository URL under Settings → Sources, then retry.');
        }

        return [$matches['owner'], $matches['repo']];
    }
}
