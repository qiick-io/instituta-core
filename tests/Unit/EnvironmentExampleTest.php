<?php

declare(strict_types=1);

use Dotenv\Dotenv;

it('documents the runtime configuration keys while leaving the passkey secret unset', function (): void {
    $example = (string) file_get_contents(base_path('.env.example'));
    preg_match_all('/^\h*(?:#\h*)?([A-Z][A-Z0-9_]*)=/m', $example, $documented);

    foreach (['ai', 'api', 'instituta', 'activitylog', 'fortify'] as $name) {
        $configuration = (string) file_get_contents(config_path($name.'.php'));
        preg_match_all('/\benv\(\s*[\'"]([A-Z][A-Z0-9_]*)[\'"]/', $configuration, $used);
        expect(array_values(array_diff($used[1], $documented[1])))->toBe([], $name.'.php');
    }

    expect(Dotenv::parse($example))->not->toHaveKey('PASSKEYS_USER_HANDLE_SECRET');
});
