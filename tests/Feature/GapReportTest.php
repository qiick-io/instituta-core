<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Http\Middleware\HandleInertiaRequests;
use App\Jobs\NotifyOrganisationUsersJob;
use App\Mcp\Servers\HttpBrainServer;
use App\Mcp\Tools\Http\InstitutaFeedbackTool;
use App\Models\Company;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\User;
use App\Notifications\GapReportedNotification;
use App\Notifications\SyncFinishedNotification;
use App\Services\BrainRequestScopeService;
use App\Services\GapGroupingService;
use App\Services\NotifyOrganisationUsersService;
use App\Services\SessionPerimeterService;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Agents report gaps and contradictions; owners turn them into proposals or dismiss them (#229).
 */
beforeEach(function (): void {
    Queue::fake()->except(NotifyOrganisationUsersJob::class);
    Notification::fake();
    $this->withoutVite();
    config(['instituta.mcp.enabled' => true]);

    $this->brainPath = storage_path('framework/testing/gaps-'.uniqid());
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $this->brainPath);

    $otherOrganisation = Organisation::factory()->create();
    $otherSource = app(SourceRegistryService::class)->add($otherOrganisation, 'Other', SourceProviderEnum::Local, localPath: $this->brainPath, ref: null, isShared: true);
    app(SourceSyncService::class)->sync($otherSource->fresh());
    $this->otherTenantItemId = Item::query()->where('stable_key', 'rules/coding')->sole()->id;

    $this->organisation = Organisation::factory()->create();
    $source = app(SourceRegistryService::class)->add($this->organisation, 'Fixture', SourceProviderEnum::Local, localPath: $this->brainPath, ref: null, isShared: true);
    app(SourceSyncService::class)->sync($source->fresh());

    $this->source = $source;
    $this->owner = User::factory()->create();
    $ownerPrincipal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);

    $agent = Principal::factory()->agent()->create(['organisation_id' => $this->organisation->id, 'owner_principal_id' => $ownerPrincipal->id, 'name' => 'Docs agent']);
    createBrainGrant(['principal_id' => $agent->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $this->organisation->id, 'role' => RoleEnum::Guest, 'max_visibility' => VisibilityEnum::Internal]);
    $created = app(CreateApiKeyAction::class)->execute(
        principal: $agent,
        name: 'reader',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $this->organisation->id,
        role: RoleEnum::Guest,
        maxVisibility: VisibilityEnum::Internal,
        scopes: [ApiKeyScopeEnum::BrainRead->value],
    );
    $this->headers = ['Authorization' => 'Bearer '.$created['plain']];
    $this->key = $created['key'];
});

afterEach(function (): void {
    File::deleteDirectory($this->brainPath);
});

function reportGap(array $overrides = []): TestResponse
{
    return test()->postJson('/api/v1/gaps', [
        'kind' => 'contradiction',
        'summary' => 'Coding rules and the one-repo decision disagree on PR size',
        'question' => 'How big may a PR be?',
        'related' => [['item' => 'rules/coding', 'anchor' => 'coding-rules/style'], ['item' => 'decisions/one-repo']],
        ...$overrides,
    ], test()->headers);
}

it('lets a read-only agent key report a gap and notifies only owners who can see it', function (): void {
    $member = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($member, $this->organisation, RoleEnum::Member);
    $limitedOwner = User::factory()->create();
    $principal = Principal::factory()->create(['user_id' => $limitedOwner->id, 'organisation_id' => $this->organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'areas' => ['brand']], isOwner: true);

    $gapId = reportGap()->assertCreated()->assertJsonPath('status', 'open')->json('id');

    $gapReport = GapReport::query()->findOrFail($gapId);

    expect($gapReport->related)->toHaveCount(2)
        ->and($gapReport->related[0])->toMatchArray(['stable_key' => 'rules/coding', 'anchor' => 'coding-rules/style'])
        ->and($gapReport->reporter?->name)->toBe('Docs agent');

    Notification::assertSentTo($this->owner, GapReportedNotification::class);
    Notification::assertNotSentTo($member, GapReportedNotification::class);
    Notification::assertNotSentTo($limitedOwner, GapReportedNotification::class);
});

it('limits new gap reports across credentials of the same principal', function (): void {
    foreach (range(1, 10) as $number) {
        reportGap(['summary' => 'Workshop report '.$number])->assertCreated();
    }

    $second = app(CreateApiKeyAction::class)->execute(
        principal: $this->key->principal,
        name: 'another reader',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $this->organisation->id,
        role: RoleEnum::Guest,
        maxVisibility: VisibilityEnum::Internal,
        scopes: [ApiKeyScopeEnum::BrainRead->value],
    )['plain'];
    $this->headers = ['Authorization' => 'Bearer '.$second];
    reportGap()->assertTooManyRequests()->assertJsonPath('error', 'rate_limited')
        ->assertHeader('X-RateLimit-Limit', '10')->assertHeader('X-RateLimit-Remaining', '0')->assertHeader('Retry-After');
    $this->assertDatabaseCount('gap_reports', 10);

    $this->travel(61)->minutes();
    reportGap()->assertCreated();
    $this->assertDatabaseCount('gap_reports', 11);
});

it('counts duplicate MCP feedback and limits each credential independently with a retry time', function (): void {
    $this->freezeSecond();
    $feedback = fn (array $headers): TestResponse => $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'instituta_feedback', 'arguments' => ['kind' => 'missing', 'summary' => 'No rule for handling a late return.']],
    ], ['Accept' => 'application/json, text/event-stream', ...$headers]);

    foreach (range(1, 30) as $report) {
        $feedback($this->headers)->assertOk()->assertJsonPath('result.structuredContent.status', 'open');
    }
    $refusal = $feedback($this->headers)->assertTooManyRequests()->assertHeader('Retry-After');
    $retryAfter = (int) $refusal->headers->get('Retry-After');
    expect($retryAfter)->toBeGreaterThan(0)->toBeLessThanOrEqual(300);
    $refusal->assertSee("[rate_limited] This credential has reached the feedback limit. Retry after {$retryAfter} s.", false)
        ->assertJsonPath('result._meta.instituta/error.code', 'rate_limited')
        ->assertJsonPath('result._meta.instituta/error.retry_after_seconds', $retryAfter);
    $reports = app(GapGroupingService::class)->group(GapReport::query()->oldest()->limit(3)->get());
    expect($reports)->toHaveCount(1)->and($reports[0]['reports'])->toHaveCount(3)->and($reports[0]['duplicate_ids'])->toHaveCount(2);
    $this->assertDatabaseCount('gap_reports', 30);

    $second = app(CreateApiKeyAction::class)->execute(
        principal: $this->key->principal,
        name: 'another reader',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $this->organisation->id,
        role: RoleEnum::Guest,
        maxVisibility: VisibilityEnum::Internal,
        scopes: [ApiKeyScopeEnum::BrainRead->value],
    )['plain'];
    $feedback(['Authorization' => 'Bearer '.$second])->assertOk()->assertJsonPath('result.structuredContent.status', 'open');
    $this->travel($retryAfter)->seconds();
    $feedback($this->headers)->assertOk()->assertJsonPath('result.structuredContent.status', 'open');
    $this->assertDatabaseCount('gap_reports', 32);

    // Simulate earlier activity in the same hour without another 87 notification-producing requests.
    RateLimiter::increment('instituta:mcp:feedback-principal:'.$this->key->principal->id, 3600, 87);
    $feedback($this->headers)->assertOk()->assertJsonPath('result.structuredContent.status', 'open');
    $principalRetry = 3600 - $retryAfter;
    $feedback(['Authorization' => 'Bearer '.$second])->assertTooManyRequests()->assertHeader('Retry-After', (string) $principalRetry)
        ->assertSee("[rate_limited] This principal has reached the hourly feedback limit across credentials. Retry after {$principalRetry} s.", false)
        ->assertJsonPath('result._meta.instituta/error.retry_after_seconds', $principalRetry);
    $this->assertDatabaseCount('gap_reports', 33);
    $this->travel($principalRetry)->seconds();
    $feedback(['Authorization' => 'Bearer '.$second])->assertOk()->assertJsonPath('result.structuredContent.status', 'open');
    $this->assertDatabaseCount('gap_reports', 34);
});

it('refuses gap reports whose overview could render differently from their stored text', function (array $fields): void {
    reportGap($fields)->assertUnprocessable();
    $this->assertDatabaseEmpty('gap_reports');
    Notification::assertNothingSent();
})->with([
    'multiline summary' => [['summary' => "Workshop\nreport"]],
    'invisible character in summary' => [['summary' => 'Workshop​ report']],
    'direction marker in question' => [['question' => 'When is the workshop‮ open?']],
]);

it('withholds sync details from a user outside the source perimeter', function (): void {
    $outsider = User::factory()->create();
    Principal::factory()->create(['user_id' => $outsider->id, 'organisation_id' => $this->organisation->id]);
    $notice = new SyncFinishedNotification($this->source, 1);

    app(NotifyOrganisationUsersService::class)->notifyAboutSource($this->source, $notice);

    Notification::assertSentTo($this->owner, SyncFinishedNotification::class);
    Notification::assertNotSentTo($outsider, SyncFinishedNotification::class);
});

it('paginates visible gap reports and searches across pages', function (): void {
    $gap = GapReport::query()->findOrFail(reportGap(['summary' => 'Original gap'])->json('id'));
    foreach (range(1, 25) as $index) {
        $gap->replicate()->forceFill(['summary' => 'New gap '.$index, 'created_at' => now()->addSecond()])->save();
    }

    $this->actingAs($this->owner)->get(route('review.gaps.index'))
        ->assertInertia(fn (Assert $page) => $page->has('gaps', 25)->where('pagination.next', fn (?string $url): bool => $url !== null));
    $this->get(route('review.gaps.index', ['page' => 2]))
        ->assertInertia(fn (Assert $page) => $page->has('gaps', 1)->where('gaps.0.summary', 'Original gap'));
    $this->get(route('review.gaps.index', ['search' => 'Original']))
        ->assertInertia(fn (Assert $page) => $page->has('gaps', 1)->where('gaps.0.summary', 'Original gap'));
});

/** Recognises the page query with or without the linked-source existence projection. */
function isGapListQuery(string $sql): bool
{
    return preg_match(
        '~^select (?:/\*\+.*?\*/ )?(?:gap_reports\.)?\*(?:, exists\s*\(.*?\) as resolution_source_exists)? from gap_reports\b~is',
        str_replace(['"', '`'], '', $sql),
    ) === 1;
}

it('keeps the gap list query budget fixed as the page fills', function (): void {
    $gap = GapReport::query()->findOrFail(reportGap()->assertCreated()->json('id'));
    $this->actingAs($this->owner);
    $connection = DB::connection();
    $readPage = function (int $rowCount) use ($connection): int {
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        try {
            $this->get(route('review.gaps.index'))
                ->assertInertia(fn (Assert $page) => $page->has('gaps', $rowCount));

            return count(array_filter(
                $connection->getQueryLog(),
                static function (array $query): bool {
                    $sql = str_replace(['"', '`'], '', $query['query']);

                    return isGapListQuery($query['query'])
                        || str_contains($sql, 'from principals where principals.id in (')
                        || str_contains($sql, ') as items where items.id in (');
                },
            ));
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
    };

    expect($readPage(1))->toBe(3);

    for ($index = 0; $index < 26; $index++) {
        $gap->replicate()->forceFill(['summary' => "Other gap {$index}"])->save();
    }

    expect($readPage(25))->toBe(3);
});

it('shows a retryable gaps page when a database read is interrupted', function (int $driverCode): void {
    reportGap()->assertCreated();
    Exceptions::fake();
    $connection = DB::connection();
    $shouldInterrupt = true;
    $connection->beforeExecuting(static function (string $query, array $bindings) use ($driverCode, &$shouldInterrupt): void {
        if ($shouldInterrupt && str_contains($query, 'gap_reports')) {
            $shouldInterrupt = false;
            $exception = new PDOException('Private database details.');
            $exception->errorInfo = ['HY000', $driverCode, 'Private database details.'];

            throw new QueryException('mysql', $query, $bindings, $exception);
        }
    });

    $this->actingAs($this->owner)->get(route('review.gaps.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('hasGapLoadError', true)->has('gaps', 0))
        ->assertDontSee('Private database details.');
    Exceptions::assertReported(fn (QueryException $exception): bool => $exception->errorInfo[1] === $driverCode);

    $this->get(route('review.gaps.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('hasGapLoadError', false)->has('gaps', 1));
})->with([2013, 3024]);

it('does not reload the gap list on a badge-only visit', function (): void {
    reportGap()->assertCreated();
    $connection = DB::connection();
    $connection->beforeExecuting(static function (string $query): void {
        expect(isGapListQuery($query))->toBeFalse();
    });

    $this->actingAs($this->owner)->get(route('review.gaps.index'), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'brain/gaps',
        'X-Inertia-Partial-Data' => 'review,notifications',
    ])->assertOk()
        ->assertJsonPath('props.review.open_gaps', 1)
        ->assertJsonMissingPath('props.gaps');
});

it('keeps the review page usable when its deferred count times out', function (): void {
    reportGap()->assertCreated();
    Exceptions::fake();
    DB::connection()->beforeExecuting(static function (string $query, array $bindings): void {
        if (str_contains($query, 'gap_reports')) {
            $exception = new PDOException('Private database details.');
            $exception->errorInfo = ['HY000', 3024, 'Private database details.'];

            throw new QueryException('mysql', $query, $bindings, $exception);
        }
    });

    $this->actingAs($this->owner)->get(route('review.gaps.index'), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'brain/gaps',
        'X-Inertia-Partial-Data' => 'review,notifications',
    ])->assertOk()
        ->assertJsonMissingPath('props.review')
        ->assertJsonPath('props.notifications.unread_count', 0);
    Exceptions::assertReported(QueryException::class);
});

it('shows related-less gaps only in their authorised product scope', function (): void {
    $company = Company::factory()->for($this->organisation)->create();
    $product = Product::factory()->for($company)->create();
    $principal = $this->owner->principals()->sole();
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $product->id], isOwner: true);

    $organisationGap = GapReport::query()->findOrFail(reportGap(['related' => []])->assertCreated()->json('id'));
    $productGap = $organisationGap->replicate()->forceFill([
        'scope_type' => ScopeTypeEnum::Product,
        'scope_id' => $product->id,
        'product_id' => $product->id,
        'company_id' => $company->id,
        'related' => null,
    ]);
    $productGap->save();

    $this->actingAs($this->owner)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => ScopeTypeEnum::Product->value,
        SessionPerimeterService::SESSION_SCOPE_ID => $product->id,
    ])->get(route('review.gaps.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('gaps', 1)->where('gaps.0.id', $productGap->id));
});

it('refuses a related item outside the perimeter and an invalid kind', function (): void {
    reportGap(['related' => [['item' => $this->otherTenantItemId]]])
        ->assertUnprocessable()
        ->assertJsonPath('error', 'not_found');

    reportGap(['related' => [['item' => 'rules/coding', 'anchor' => 'nope']]])->assertUnprocessable();
    reportGap(['kind' => 'rant'])->assertUnprocessable()->assertJsonPath('error', 'validation_failed');

    expect(GapReport::query()->count())->toBe(0);
});

it('shows reports to owners only and never another tenant\'s', function (): void {
    reportGap()->assertCreated();

    $otherOwner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($otherOwner, Organisation::factory()->create(), RoleEnum::Owner);
    $member = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($member, $this->organisation, RoleEnum::Member);

    $this->actingAs($this->owner)->get(route('review.gaps.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('brain/gaps')
            ->where('isOwner', true)
            ->has('gaps', 1)
            ->where('gaps.0.kind', 'contradiction')
            ->where('gaps.0.reporter', 'Docs agent'));

    $this->actingAs($member)->get(route('review.gaps.index'))
        ->assertInertia(fn (Assert $page) => $page->where('isOwner', false)->has('gaps', 0));

    $this->actingAs($otherOwner)->get(route('review.gaps.index'))
        ->assertInertia(fn (Assert $page) => $page->has('gaps', 0));
});

it('preserves related items hidden from an owner dismissing a report', function (): void {
    $gap = GapReport::query()->findOrFail(reportGap()->assertCreated()->json('id'));
    $limitedOwner = User::factory()->create();
    $principal = Principal::factory()->create(['user_id' => $limitedOwner->id, 'organisation_id' => $this->organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'areas' => ['rules']], isOwner: true);

    $this->actingAs($limitedOwner)->delete(route('review.gaps.destroy', $gap->id))
        ->assertRedirect(route('review.gaps.index'));
    expect($gap->fresh()->status)->toBe(GapReportStatusEnum::Dismissed)
        ->and($gap->fresh()->related)->toBe($gap->related);
});

it('lets an owner dismiss a report, but not a member', function (): void {
    $gapId = reportGap()->json('id');
    $member = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($member, $this->organisation, RoleEnum::Member);

    $this->actingAs($member)->delete(route('review.gaps.destroy', $gapId))->assertForbidden();

    $this->actingAs($this->owner)->delete(route('review.gaps.destroy', $gapId))->assertRedirect(route('review.gaps.index'));
    expect(GapReport::query()->findOrFail($gapId)->status)->toBe(GapReportStatusEnum::Dismissed);

    $this->actingAs($this->owner)->delete(route('review.gaps.destroy', $gapId))->assertSessionHasErrors('gap');

    $this->actingAs($this->owner)->get(route('review.gaps.index', ['status' => 'dismissed']))
        ->assertInertia(fn (Assert $page) => $page->where('statusFilter', 'dismissed')->has('gaps', 1));
});

it('converts a report when the owner opens the proposal that answers it', function (): void {
    $gapId = reportGap()->json('id');

    $this->actingAs($this->owner)->post(route('review.proposals.store'), [
        'action' => 'create',
        'title' => 'PR size rule',
        'stable_key' => 'rules/pr-size',
        'path' => 'rules/pr-size.md',
        'area' => 'rules',
        'body' => "# PR size\n\nKeep PRs under 400 lines.",
        'gap_report_id' => $gapId,
    ])->assertRedirect();

    $gapReport = GapReport::query()->findOrFail($gapId);

    expect($gapReport->status)->toBe(GapReportStatusEnum::Converted)
        ->and($gapReport->proposal_id)->toBe(Proposal::query()->where('stable_key', 'rules/pr-size')->sole()->id)
        ->and($gapReport->decided_by_user_id)->toBe($this->owner->id);
});

it('reports a gap over MCP', function (): void {
    request()->attributes->set('instituta.api_key', $this->key->fresh('principal'));
    request()->attributes->set('instituta.perimeter', app(BrainRequestScopeService::class)->fromApiKey($this->key->fresh('principal')));

    HttpBrainServer::tool(InstitutaFeedbackTool::class, ['kind' => 'missing', 'summary' => 'No rule on commit messages', 'related' => [['item' => 'rules/coding']]])
        ->assertOk()
        ->assertSee('open');

    HttpBrainServer::tool(InstitutaFeedbackTool::class, ['kind' => 'missing', 'summary' => 'x', 'related' => [['item' => $this->otherTenantItemId]]])
        ->assertHasErrors(['[not_found]']);
    HttpBrainServer::tool(InstitutaFeedbackTool::class, ['kind' => 'rant', 'summary' => 'x'])
        ->assertHasErrors(['[validation_failed]']);
    HttpBrainServer::tool(InstitutaFeedbackTool::class, ['kind' => 'missing', 'summary' => 'x', 'related' => ['not an object']])
        ->assertHasErrors(['[validation_failed]']);

    expect(GapReport::query()->where('kind', 'missing')->count())->toBe(1);
});

it('holds a report over MCP to the limits of the REST endpoint', function (): void {
    request()->attributes->set('instituta.api_key', $this->key->fresh('principal'));
    request()->attributes->set('instituta.perimeter', app(BrainRequestScopeService::class)->fromApiKey($this->key->fresh('principal')));
    $report = ['kind' => 'missing', 'summary' => str_repeat('s', 2000), 'question' => str_repeat('q', 2000)];
    $tooLong = [
        ['summary' => str_repeat('s', 2001)], ['question' => str_repeat('q', 2001)],
        ['related' => [['item' => str_repeat('i', 513)]]], ['related' => [['item' => 'rules/coding', 'anchor' => str_repeat('a', 256)]]],
    ];

    foreach ($tooLong as $fields) {
        HttpBrainServer::tool(InstitutaFeedbackTool::class, [...$report, ...$fields])->assertHasErrors(['[validation_failed]']);
        $this->postJson('/api/v1/gaps', [...$report, ...$fields], $this->headers)->assertUnprocessable();
    }
    expect(GapReport::query()->count())->toBe(0);

    HttpBrainServer::tool(InstitutaFeedbackTool::class, [...$report, 'related' => [['item' => 'rules/coding', 'anchor' => '']]])->assertOk();
    expect(GapReport::query()->sole()->related[0]['anchor'])->toBeNull();
});

it('refuses a credential inside a sentence over MCP and REST before storing a report', function (array $fields): void {
    request()->attributes->set('instituta.api_key', $this->key->fresh('principal'));
    request()->attributes->set('instituta.perimeter', app(BrainRequestScopeService::class)->fromApiKey($this->key->fresh('principal')));
    $report = ['kind' => 'missing', 'summary' => 'No rule on test logins', ...$fields];

    HttpBrainServer::tool(InstitutaFeedbackTool::class, $report)->assertHasErrors(['[invalid_change] Remove secrets or personal data'])->assertDontSee('hunter2');
    $this->postJson('/api/v1/gaps', $report, $this->headers)->assertUnprocessable()
        ->assertJsonPath('error', 'invalid_change')->assertDontSee('hunter2');

    expect(GapReport::query()->count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'summary' => [['summary' => 'The login failed because password: hunter2-not-real was in use.']],
    'question' => [['question' => 'Why does password: hunter2-not-real fail?']],
    'anchor' => [['related' => [['item' => 'rules/coding', 'anchor' => 'password: hunter2-not-real']]]],
    'item' => [['related' => [['item' => 'password: hunter2-not-real']]]],
    'later item' => [['related' => [['item' => 'rules/coding'], ['item' => 'password: hunter2-not-real', 'anchor' => 'rules']]]],
]);

it('names the position of an unavailable related item and never repeats what was sent', function (): void {
    request()->attributes->set('instituta.api_key', $this->key->fresh('principal'));
    request()->attributes->set('instituta.perimeter', app(BrainRequestScopeService::class)->fromApiKey($this->key->fresh('principal')));

    foreach ([['item' => 'hunter2-not-real'], ['item' => 'rules/coding', 'anchor' => 'hunter2-not-real']] as $entry) {
        $report = ['kind' => 'missing', 'summary' => 'No rule on test logins', 'related' => [['item' => 'rules/coding'], $entry]];
        HttpBrainServer::tool(InstitutaFeedbackTool::class, $report)->assertHasErrors(['[not_found] A related item or section is not in your perimeter: related.1.'])->assertDontSee('hunter2');
        $this->postJson('/api/v1/gaps', $report, $this->headers)->assertUnprocessable()->assertJsonPath('error', 'not_found')->assertDontSee('hunter2');
    }
    expect(GapReport::query()->count())->toBe(0);
});
