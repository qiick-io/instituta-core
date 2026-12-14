<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\QueueSourceSyncAction;
use App\Actions\ReconcileNativeSourcesAction;
use App\Actions\RemoveSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Source;
use App\Models\User;
use App\Services\SourceSyncScheduleService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('reconciles all live scope types with safe defaults and stable identities', function (): void {
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->for($organisation)->create();
    $product = Product::factory()->for($company)->create();
    Source::factory()->for($organisation)->create();

    $reconcile = app(ReconcileNativeSourcesAction::class);
    $reconcile->execute();

    $native = Source::query()->where('provider', SourceProviderEnum::Native);
    $ids = $native->orderBy('id')->pluck('id')->all();
    expect($ids)->toHaveCount(3);

    foreach ([
        ['organisation', null, null],
        ['company', $company->id, null],
        ['product', $company->id, $product->id],
    ] as [$scopeType, $companyId, $productId]) {
        $this->assertDatabaseHas('sources', [
            'organisation_id' => $organisation->id,
            'company_id' => $companyId,
            'product_id' => $productId,
            'scope_type' => $scopeType,
            'provider' => 'native',
            'selection_key' => hash('sha256', 'native'),
            'access_mode' => 'managed',
            'ingest_state' => 'active',
            'content_state' => 'visible',
            'default_visibility' => 'internal',
            'is_shared' => false,
            'trust_level' => 'untrusted',
            'maximum_trust_level' => 'untrusted',
            'personal_data_consent_id' => null,
            'connection_id' => null,
            'git_credential_id' => null,
            'remote_url' => null,
            'local_path' => null,
            'sync_interval_minutes' => null,
            'next_sync_at' => null,
        ]);
    }

    $reconcile->execute();
    expect($native->pluck('id')->all())->toBe($ids);
});

it('keeps the winning native source when provisioning encounters a duplicate insert', function (): void {
    $organisation = Organisation::factory()->create();
    $selectionKey = hash('sha256', 'native');
    $winningSource = null;
    DB::listen(static function (QueryExecuted $query) use ($organisation, $selectionKey, &$winningSource): void {
        if ($winningSource !== null || ! str_starts_with($query->sql, 'select') || ! in_array($selectionKey, $query->bindings, true)) {
            return;
        }

        // Interleave the winning insert after the initial lookup has already returned empty.
        $winningSource = Source::factory()->for($organisation)->create([
            'name' => 'Winning store',
            'provider' => SourceProviderEnum::Native,
            'selection_key' => $selectionKey,
            'access_mode' => 'managed',
            'content_state' => 'visible',
            'local_path' => null,
        ]);
    });

    app(ReconcileNativeSourcesAction::class)->execute();

    expect(Source::query()->whereBelongsTo($organisation)->sole()->id)->toBe($winningSource?->id);
    $this->assertDatabaseMissing('activity_log', ['event' => 'source.added']);
});

it('respects tenant boundaries and prevents ordinary removal, scope deletion and sync', function (): void {
    $organisation = Organisation::factory()->create();
    $other = Organisation::factory()->create();
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    app(ReconcileNativeSourcesAction::class)->execute();

    $source = Source::query()->whereBelongsTo($organisation)->sole();
    $foreign = Source::query()->whereBelongsTo($other)->sole();
    $this->actingAs($owner)->get(route('repositories.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('sources', 1)
            ->where('sources.0.id', $source->id)
            ->where('sources.0.provider', 'native'));
    $this->delete(route('repositories.destroy', $source))->assertForbidden();
    $this->delete(route('repositories.destroy', $foreign))->assertForbidden();
    $this->post(route('repositories.sync', $source))->assertForbidden();
    $this->postJson(route('sources.check-access'), [
        'provider' => 'native',
        'remote_url' => 'https://github.com/example/handbook',
    ])->assertUnprocessable()->assertJsonValidationErrors('provider');

    expect(fn () => app(RemoveSourceAction::class)->execute($source))->toThrow(HttpException::class)
        ->and(fn () => DB::transaction(fn () => $organisation->delete()))->toThrow(QueryException::class);
    $this->assertModelExists($source);

    Bus::fake();
    expect(app(QueueSourceSyncAction::class)->dispatchNow($source))->toBeFalse()
        ->and(app(SourceSyncScheduleService::class)->dueSources(now()))->toBeEmpty();
    Bus::assertNothingDispatched();
});
