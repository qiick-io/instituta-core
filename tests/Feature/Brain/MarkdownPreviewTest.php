<?php

declare(strict_types=1);

use App\Models\User;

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
