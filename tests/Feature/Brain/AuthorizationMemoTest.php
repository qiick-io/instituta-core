<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\User;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\BrainGrantService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\BrainRequestScopeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Qiick\Access\Data\PerimeterRequestData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Resources\WriteResourceGrantAction;

it('resolves an actor and grants once per epoch and rereads a revoked grant on the same request', function (): void {
    $this->freezeSecond();
    $organisation = Organisation::factory()->create();
    $user = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Member);
    $principal = Principal::query()->where('user_id', $user->id)->where('organisation_id', $organisation->id)->sole();
    $grant = createBrainGrant(['principal_id' => $principal->id, 'role' => RoleEnum::Owner]);
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $organisation->id);

    Route::get('/__test/brain-authorization-memo', function () use ($principal, $perimeter, $grant, $user): array {
        $resolver = app(BrainPerimeterActorResolverService::class);
        $grants = app(BrainGrantService::class);
        $request = new PerimeterRequestData(BrainResourceRegistryService::RESOURCE, BrainResourceRegistryService::READ, $principal->organisation_id, new ResourceScopeData('organisation', $principal->organisation_id));
        $resolver->associate($request, $perimeter);
        DB::enableQueryLog();
        $before = $grants->availableFor($principal);
        $actor = $resolver->forRecipient($user, fn () => $resolver->resolve($request));
        $afterFirst = count(DB::getQueryLog());

        expect($actor?->principalId)->toBe($principal->id)
            ->and($before)->not->toBeEmpty()
            ->and($grants->availableFor($principal))->toEqual($before)
            ->and($resolver->forRecipient($user, fn () => $resolver->resolve($request)))->toEqual($actor)
            ->and(DB::getQueryLog())->toHaveCount($afterFirst);

        app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteResourceGrantAction::class)
            ->revoke($grant->publicId, $principal->organisation_id, 'memo-test'));
        $after = $grants->availableFor($principal);

        return ['has_revoked_grant' => $after->contains(fn ($candidate): bool => $candidate->publicId === $grant->publicId)];
    });

    $this->getJson('/__test/brain-authorization-memo')->assertOk()->assertJsonPath('has_revoked_grant', false);
});
