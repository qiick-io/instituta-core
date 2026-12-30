<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** A person drops text files into the native store and sees what happened to each one (#338). */
it('uploads text files from the source drawer with a status for each file', function (string $mode): void {
    $organisation = Organisation::factory()->create(['name' => 'Example Organisation']);
    $organisation->forceFill(['native_publish_mode' => 'direct'])->save();
    $user = User::factory()->create(['first_name' => 'Example', 'last_name' => 'User', 'locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Owner);
    app(ProvisionNativeSourceAction::class)->execute($organisation, $user);
    $this->actingAs($user);

    $directory = sys_get_temp_dir().'/upload-browser-'.uniqid();
    mkdir($directory);
    file_put_contents($directory.'/handbook.md', "# Handbook\n\nShip on Fridays.");
    file_put_contents($directory.'/policy.pdf', "%PDF-1.4\n");

    $browser = visit(route('repositories.index', absolute: false));
    $page = $mode === 'dark' ? $browser->inDarkMode() : $browser->inLightMode();
    $page->click('header button:has-text("Add source")')
        ->click('[role="dialog"] button:has-text("Upload files")')
        ->assertSee('saved in the native store of Example Organisation')
        ->assertSee('Agents use uploaded text as Evidence only.')
        ->attach('[role="dialog"] input[type="file"]', $directory.'/handbook.md')
        ->waitForText('Open the document')
        ->assertSee('Saved')
        ->attach('[role="dialog"] input[type="file"]', $directory.'/policy.pdf')
        ->waitForText('Not saved')
        ->assertSee('Ask your connected AI to read the file and save its text in Instituta.')
        ->assertVisible('a:has-text("How to do it")')
        ->assertNoAccessibilityIssues()
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'document-upload-'.$mode);

    expect(Item::query()->where('path', 'uploads/handbook.md')->exists())->toBeTrue();
})->with(['light', 'dark']);

it('retries a file whose response was lost and gets the proposal it already saved', function (): void {
    $organisation = Organisation::factory()->create(['name' => 'Example Organisation']);
    $organisation->forceFill(['native_publish_mode' => 'always_review'])->save();
    $user = User::factory()->create(['first_name' => 'Example', 'last_name' => 'User', 'locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Owner);
    app(ProvisionNativeSourceAction::class)->execute($organisation, $user);
    $this->actingAs($user);
    $file = sys_get_temp_dir().'/lost-'.uniqid().'.md';
    file_put_contents($file, "# Lost response\n\nSaved once.");

    $page = visit(route('repositories.index', absolute: false));
    // The server saves the file, then the browser loses the answer, as on a dropped connection.
    $page->script(<<<'JS'
        const realFetch = window.fetch;
        let isLost = false;
        window.fetch = async (...args) => {
            const response = await realFetch(...args);
            if (!isLost && String(args[0]).includes('/review/proposals/documents')) {
                isLost = true;
                throw new TypeError('Network connection lost');
            }
            return response;
        };
    JS);
    $page->click('header button:has-text("Add source")')
        ->click('[role="dialog"] button:has-text("Upload files")')
        ->attach('[role="dialog"] input[type="file"]', $file)
        ->waitForText('The upload did not finish. Try again.')
        ->click('[role="dialog"] button:has-text("Try again")')
        ->waitForText('Waiting for review')
        ->assertNoJavaScriptErrors();

    expect(Proposal::query()->count())->toBe(1)
        ->and(DB::table('connector_deliveries')->sole()->proposal_id)->toBe(Proposal::query()->sole()->id);
});
