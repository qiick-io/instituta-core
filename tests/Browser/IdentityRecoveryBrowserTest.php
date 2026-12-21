<?php

declare(strict_types=1);

use App\Models\User;

it('places Cancel then Security with a gap on the account recovery footer', function (): void {
    $this->actingAs(User::factory()->create());

    visit(route('identity-confirmation.recover-passkey', absolute: false))
        ->assertSee('Open Security to set up a passkey or an authenticator app.')
        ->assertScript(<<<'JS'
            () => {
                const cancel = document.querySelector('[data-test="recover-passkey-actions-cancel"]');
                const primary = document.querySelector('[data-test="recover-passkey-actions-primary"]');

                if (!cancel || !primary) {
                    return false;
                }

                const cancelBox = cancel.getBoundingClientRect();
                const primaryBox = primary.getBoundingClientRect();
                const overlap = !(
                    cancelBox.right <= primaryBox.left
                    || primaryBox.right <= cancelBox.left
                    || cancelBox.bottom <= primaryBox.top
                    || primaryBox.bottom <= cancelBox.top
                );
                const stacked = window.innerWidth < 640;
                const gap = stacked
                    ? cancelBox.top - primaryBox.bottom
                    : primaryBox.left - cancelBox.right;

                return !overlap
                    && cancel.textContent.trim() === 'Cancel'
                    && primary.textContent.trim() === 'Security'
                    && gap >= 8
                    && (stacked || cancelBox.left < primaryBox.left);
            }
            JS, true)
        ->assertNoJavaScriptErrors();
});
