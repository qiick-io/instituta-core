<?php

declare(strict_types=1);

use App\Actions\ProvisionFirstOwnerAction;
use App\Data\FirstOwnerData;
use App\Enums\CompanyKindEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Services\SetupTokenService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

it('keeps the own company when first-run names collide, with a distinct label', function (): void {
    $owner = new FirstOwnerData(
        organisationName: 'Instituta',
        organisationSlug: 'instituta',
        companyName: 'Instituta',
        firstName: 'Ada',
        lastName: 'Owner',
        email: 'ada@example.test',
        password: 'A-random-Password42!',
    );

    $created = app(SetupTokenService::class)->claimFromInstaller(
        fn () => app(ProvisionFirstOwnerAction::class)->execute($owner),
    );

    expect($created)->not->toBeNull()
        ->and($created->organisation->name)->toBe('Instituta')
        ->and($created->company->kind)->toBe(CompanyKindEnum::Own)
        ->and($created->company->name)->toBe('Instituta (own)');

    expect(Organisation::query()->count())->toBe(1)
        ->and(Company::query()->where('kind', CompanyKindEnum::Own)->count())->toBe(1);
});

it('leaves a distinct own-company name unchanged', function (): void {
    $owner = new FirstOwnerData(
        organisationName: 'Instituta',
        organisationSlug: 'instituta',
        companyName: 'Own',
        firstName: 'Ada',
        lastName: null,
        email: 'ada@example.test',
        password: 'A-random-Password42!',
    );

    $created = app(SetupTokenService::class)->claimFromInstaller(
        fn () => app(ProvisionFirstOwnerAction::class)->execute($owner),
    );

    expect($created->company->name)->toBe('Own');
});
