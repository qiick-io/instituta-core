<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Qiick\BrowserParity\BrowserParityService;
use Tests\TestCase;

/*
 * Compares Instituta's rendered screens with app-ui's reviewed reference (docs/browser-parity.md),
 * seeded like Excubia's fixture: the same admin, locale, time zone and frozen clock.
 */
uses(TestCase::class, RefreshDatabase::class);

$parityRoot = getenv('QIICK_UI_PARITY_ROOT');

if ($parityRoot === false || ! is_file($parityRoot.'/BrowserParityService.php')) {
    throw new RuntimeException('Set QIICK_UI_PARITY_ROOT to the app-ui standards/browser-parity directory.');
}

require_once $parityRoot.'/BrowserParityService.php';

it('preserves the shared rendered UI contract', function (string $scenario, string $scheme): void {
    $this->travelTo(now()->parse(BrowserParityService::FIXTURE_INSTANT));
    config(['app.name' => 'Parity Studio', 'app.locale' => 'en']);
    $parity = new BrowserParityService(base_path('qiick-standards.json'));
    $admin = User::factory()->create([
        'first_name' => 'Ada',
        'last_name' => 'Admin',
        'email' => 'admin@example.test',
        'locale' => 'en',
        'timezone' => 'America/New_York',
    ]);
    app(GrantOrganisationAccessAction::class)->execute($admin, Organisation::factory()->create(['name' => 'Parity Studio']), RoleEnum::Owner);
    $this->actingAs($admin);

    $pending = visit(route('api-keys.index', absolute: false));
    $page = ($scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize(1280, 720);
    BrowserParityService::freezeBrowserClock($page->page());

    $root = '[data-test="api-key-create-dialog"]';
    $page->page()->locator('[data-test="api-key-create-open"]')->first()->click();
    $page->page()->locator($root)->waitFor();
    // The initial live region is mounted before its preview request settles.
    $page->page()->locator($root.' [data-test="api-key-section-permissions"] [role="status"]:has(p):not(:has(p[aria-hidden="true"]))')->waitFor();

    $parity->assertRendered($page->page(), $scenario, $root);
})->with([
    // ponytail: only the API key create drawer is wired; the other surfaces follow in #577.
    'api-keys/create',
])->with(getenv('QIICK_UI_PARITY_RECORD_DIR') === false ? ['light', 'dark'] : ['light']);
