<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

it('collapses the breadcrumb to a link back to the parent on phones', function (string $scheme, int $width): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $organisation = Organisation::factory()->create();
    $client = Company::factory()->client()->create(['organisation_id' => $organisation->id, 'name' => 'Acme']);
    $owner = grantInstanceSuperAdmin(User::factory()->create(['locale' => 'en']));
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    Product::factory()->create(['company_id' => $client->id]);
    $this->actingAs($owner);
    $parent = route('clients.index', absolute: false);
    $pending = visit(route('clients.products.index', $client, false));
    $page = ($scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize($width, 844);
    $parentCrumb = 'nav[aria-label="Breadcrumb"] a[href="'.$parent.'"]';

    $page->assertSeeIn($parentCrumb, 'Clients')
        ->assertScript(<<<'JS'
        () => {
            const nav = document.querySelector('nav[aria-label="Breadcrumb"]');
            const items = [...nav.querySelectorAll('li')].filter((item) => item.offsetWidth > 0);
            const link = items[0].querySelector('a');
            const box = link.getBoundingClientRect();
            // The header clips the breadcrumb: measure the part that is on screen.
            const clip = nav.parentElement.getBoundingClientRect();
            const visibleWidth = Math.min(box.right, clip.right) - Math.max(box.left, clip.left);

            return items.length === 1
                && link.textContent.trim() === 'Back to Clients'
                && link.querySelector('svg').getBoundingClientRect().width === 16
                && visibleWidth >= 24
                && box.height >= 24;
        }
        JS)
        ->click($parentCrumb)
        ->assertPathIs($parent)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark'])->with([390, 320]);
