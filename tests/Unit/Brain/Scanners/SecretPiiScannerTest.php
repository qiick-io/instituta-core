<?php

declare(strict_types=1);

use App\Brain\Scanners\SecretPiiScanner;

it('allows documentation examples and structured numbers', function (string $contents): void {
    $reason = (new SecretPiiScanner)->skipReasonForContent($contents);

    expect($reason)->toBeNull();
})->with([
    'reserved example.com' => 'Write to person@example.com.',
    'reserved example.org subdomain' => 'Write to person@mail.Example.ORG.',
    'reserved example.net' => 'Write to person@example.net.',
    'test domain' => 'Sign in as person@portal.test.',
    'example top-level domain' => 'Sign in as person@portal.example.',
    'invalid top-level domain' => 'Write to person@portal.invalid.',
    'GitHub no-reply address with ID' => 'Git author is 123456+sample-username@users.noreply.github.com.',
    'GitHub no-reply address without ID' => 'Git author is sample-username@users.noreply.github.com.',
    'placeholder credentials on reserved host' => 'Example: https://user:pass@api.example.org:8443/path.',
    'short placeholder credentials on example host' => 'Example URL: `http://u:p@HOST/`.',
    'ISO date and timestamp' => 'Released 2026-03-16 at 2026-03-16T12:34:56Z.',
    'unambiguous bare version' => 'Upgraded to 23.105.4.',
    'prefixed version' => 'Upgraded to v2026.123.456-rc.1.',
    'bare prerelease version' => 'Upgraded to 2026.123.456-rc.1.',
    'labelled version' => 'Version: 2026.123.456.',
    'labelled ID' => 'ID: 122 345 6789.',
    'trademark registration' => 'Registry number: DE **30 2025 456 789**.',
    'trademark registration with mark name' => 'DE word mark Example 30 2025 456 789.',
    'IPv4' => 'Documentation IP is 192.168.100.220.',
    'IPv4-mapped IPv6' => 'Documentation IP is ::ffff:192.168.100.220.',
    'octal IPv4' => 'Documentation IP in octal is 0300.0000.0002.0206.',
    'SVG viewBox' => 'Crop to viewBox `20 40 400 600`.',
    'SVG viewBox attribute' => '<svg viewBox="20 40 400 600">',
]);

it('still skips private data alongside documentation examples', function (string $contents, string $reason): void {
    $skipReason = (new SecretPiiScanner)->skipReasonForContent($contents);

    expect($skipReason)->toBe('secret_pii:'.$reason);
})->with([
    'email after example on the same line' => ['Write to flags@example.com or scanner-fixture@workplace.local.', 'email_address'],
    'domain resembling reserved example domain' => ['Write to scanner-fixture@example.com.workplace.local.', 'email_address'],
    'domain resembling no-reply domain' => ['Write to scanner-fixture@users.noreply.github.com.workplace.local.', 'email_address'],
    'placeholder credentials on an ordinary host' => ['Open https://user:pass@workplace.local/path.', 'password_in_url'],
    'placeholder host followed by an ordinary domain' => ['Open https://u:p@host.workplace.local/.', 'password_in_url'],
    'credential after a documentation URL' => ['Compare https://user:pass@example.com/ with https://service:synthetic-value@portal.test/.', 'password_in_url'],
    'phone after a trademark number' => ['DE 30 2025 456 789. Call +1 415-555-0132.', 'phone_number'],
    'phone after IP on the same line' => ['Address 192.168.100.220, phone 415.555.0132.', 'phone_number'],
    'phone after version' => ['Version: 2026.123.456. Call (415) 555-0132.', 'phone_number'],
    'phone adjacent to labelled ID' => ['ID: 122 345 6789 415 555 0132.', 'phone_number'],
    'phone with groups shaped like trademark and no registry context' => ['Call 30 2025 456 789.', 'phone_number'],
    'ambiguous unlabelled dotted number' => ['Call 415.555.123.', 'phone_number'],
    'private key label' => ['Example user person@example.org. -----BEGIN OPENSSH PRIVATE KEY-----', 'private_key'],
    'environment credential' => ["Example user person@example.org.\nexport DB_PASSWORD=synthetic-value", 'env_assignment'],
]);
