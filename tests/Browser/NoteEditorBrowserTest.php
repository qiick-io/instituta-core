<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\User;

/** A person writes a note with a preview, then replaces it with a file (#343). */
it('writes a note from the source drawer and replaces it with a file', function (string $mode): void {
    $organisation = Organisation::factory()->create(['name' => 'Example Organisation']);
    $organisation->forceFill(['native_publish_mode' => 'direct'])->save();
    $user = User::factory()->create(['first_name' => 'Example', 'last_name' => 'User', 'locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Owner);
    app(ProvisionNativeSourceAction::class)->execute($organisation, $user);
    $this->actingAs($user);

    $browser = visit(route('repositories.index', absolute: false));
    $page = $mode === 'dark' ? $browser->inDarkMode() : $browser->inLightMode();
    $page->click('header button:has-text("Add source")')
        ->click('[role="dialog"] button:has-text("New note")')
        ->assertSee('The note is saved in the native store of Example Organisation')
        ->type('#note_title', 'Release checklist')
        ->type('#note_body', "# Release checklist\n\n- **Tag** the release")
        ->click('[role="dialog"] [role="tab"]:has-text("Preview")')
        ->waitForText('Tag')
        ->assertPresent('[role="dialog"] [role="tabpanel"] h1')
        ->assertPresent('[role="dialog"] [role="tabpanel"] strong')
        ->assertNoAccessibilityIssues()
        ->click('[role="dialog"] button:has-text("Save note")')
        ->waitForText('Native change published')
        ->assertNoJavaScriptErrors();

    $item = Item::query()->where('path', 'notes/release-checklist.md')->sole();
    expect($item->trust_level->value)->toBe('untrusted');

    $file = sys_get_temp_dir().'/release-checklist-'.uniqid().'.md';
    file_put_contents($file, "# Release checklist\n\n- Tag the release\n- Announce it");
    visit(route('explorer.show', $item->stable_key, absolute: false))
        ->click('button:has-text("Replace with a file")')
        ->assertSee('The file becomes a new revision of “Release checklist”')
        ->attach('[role="dialog"] input[type="file"]', $file)
        ->waitForText('Open the document')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'note-replace-'.$mode);

    expect(ItemRevision::query()->where('item_id', $item->id)->count())->toBe(2);
})->with(['light', 'dark']);
