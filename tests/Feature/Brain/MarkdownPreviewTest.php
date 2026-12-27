<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Support\Str;

/** The note editor previews Markdown as the reading view renders it, with raw HTML escaped (#343). */
it('renders the whole note, headings included, and escapes raw HTML', function (): void {
    $this->actingAs(User::factory()->create())
        ->postJson(route('review.proposals.preview'), ['body' => "# Agenda\n\n- **Ship** on Fridays\n\n<script>alert(1)</script>\n\n[link](javascript:alert(1))"])
        ->assertOk()
        ->assertJsonPath('html', fn (string $html): bool => str_contains($html, '<h1>Agenda</h1>')
            && str_contains($html, '<strong>Ship</strong>')
            && ! str_contains($html, '<script>')
            && ! str_contains($html, 'javascript:'));
});

it('needs a signed-in person', function (): void {
    $this->postJson(route('review.proposals.preview'), ['body' => '# A'])->assertUnauthorized();
});

it('measures the preview in bytes, like the save', function (): void {
    $this->actingAs(User::factory()->create())
        ->postJson(route('review.proposals.preview'), ['body' => str_repeat('€', 30_000)])
        ->assertUnprocessable()->assertJsonValidationErrors(['body' => 'Native Markdown must be at most 64 KiB.']);
});

it('refuses a note when the current scope changed after the editor showed it', function (): void {
    $organisation = Organisation::factory()->create();
    $user = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Owner);
    app(ProvisionNativeSourceAction::class)->execute($organisation, $user);

    $this->actingAs($user)->post(route('review.proposals.store'), [
        'action' => 'create', 'target' => 'native', 'title' => 'Moved', 'path' => 'notes/moved.md', 'body' => '# Moved',
        'scope_id' => (string) Str::uuid7(),
    ])->assertSessionHasErrors('body');
    $this->assertDatabaseEmpty('proposals');

    $this->post(route('review.proposals.store'), [
        'action' => 'create', 'target' => 'native', 'title' => 'Kept', 'path' => 'notes/kept.md', 'body' => '# Kept',
        'scope_id' => $organisation->id,
    ])->assertSessionHasNoErrors();
    $this->assertDatabaseCount('proposals', 1);
});
