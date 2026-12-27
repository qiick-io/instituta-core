<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\User;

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
