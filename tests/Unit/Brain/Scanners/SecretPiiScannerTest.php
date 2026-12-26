<?php

declare(strict_types=1);

use App\Brain\Scanners\SecretPiiScanner;

it('classifies all matched secret and personal data rule codes without returning values', function (): void {
    $scanner = new SecretPiiScanner;
    $text = implode("\n", [
        'Contact coordinator@fixture.localhost.',
        'Phone +12025550123.',
        'IBAN GB82 WEST 1234 5698 7654 32.',
        'Post 123 Sample Street.',
    ]);

    $personal = $scanner->classify($text);
    expect($personal->secrets)->toBe([])
        ->and($personal->personalData)->toBe(['email_address', 'phone_number', 'postal_address', 'iban'])
        ->and($personal->skipReason())->toBe('secret_pii:email_address')
        ->and($personal->skipReason(true))->toBeNull();

    $mixed = $scanner->classify($text."\nPASSWORD=synthetic-local-password");
    expect($mixed->secrets)->toBe(['env_assignment', 'credential_assignment'])
        ->and($mixed->personalData)->toBe($personal->personalData)
        ->and($mixed->skipReason(true))->toBe('secret_pii:env_assignment');
});

it('allows documentation examples and structured numbers', function (string $contents): void {
    $reason = (new SecretPiiScanner)->skipReasonForContent($contents);

    expect($reason)->toBeNull();
})->with([
    'the shape of an Instituta key' => 'A key starts with ins_live_ or ins_test_ and a random part.',
    'a test name' => 'Run it_test_the_whole_review_of_many_products and skb_test_suite.',
    'a vendor key placeholder' => 'Set ANTHROPIC to sk-ant-your-own-key-goes-here.',
    'reserved example.com' => 'Write to person@example.com.',
    'reserved example.org subdomain' => 'Write to person@mail.Example.ORG.',
    'reserved example.net' => 'Write to person@example.net.',
    'test domain' => 'Sign in as person@portal.test.',
    'Unicode subdomain on reserved domain' => 'Sign in as fixture@büro.example.org.',
    'Unicode test domain' => 'Sign in as fixture@büro.test.',
    'example top-level domain' => 'Sign in as person@portal.example.',
    'invalid top-level domain' => 'Write to person@portal.invalid.',
    'GitHub no-reply address with ID' => 'Git author is 123456+sample-username@users.noreply.github.com.',
    'GitHub no-reply address without ID' => 'Git author is sample-username@users.noreply.github.com.',
    'placeholder credentials on reserved host' => 'Example: https://user:pass@api.example.org:8443/path.',
    'short placeholder credentials on example host' => 'Example URL: `http://u:p@HOST/`.',
    'ISO date and timestamp' => 'Released 2026-03-16 at 2026-03-16T12:34:56Z.',
    'UUID with numeric groups' => 'Revision 01966b4c-5678-7123-8123-0123456789ab.',
    'unambiguous bare version' => 'Upgraded to 23.105.4.',
    'prefixed version' => 'Upgraded to v2026.123.456-rc.1.',
    'bare prerelease version' => 'Upgraded to 2026.123.456-rc.1.',
    'labelled version' => 'Version: 2026.123.456.',
    'full trademark registration' => 'Filed under DE 30 2008 123 456.7.',
    'registry-labelled trademark number' => 'Registry number: DE **30 2025 456 789**.',
    'trademark registration with mark name' => 'DE word mark Example 30 2025 456 789.',
    'trademark registration in parentheses without a check digit' => 'Use the new trademark (DE 30 2025 456 789).',
    'inline trademark reference without a check digit' => 'See DE 30 2025 456 789 for the old trademark.',
    'trademark with a quoted word mark' => 'Trademark DE **30 2025 456 789** "Example".',
    'trademark with the register file reference' => 'Trademark DE 30 2025 456 789 (AKZ 3020254567891).',
    'trademark number cited on another line than the register' => "The trademark search found a conflict.\n\nDo not launch as \"Example\" (DE 30 2025 456 789).",
    'technical prose with a version' => 'Query via PostgreSQL GIN indexes or MySQL 8.',
    'technical prose with a duration' => 'Authenticate via backend-generated JWT tokens valid up to 24 hours.',
    'prose ending in a year' => 'Report it via the reporting platform from 2026.',
    'number before ordinary prose' => 'Change the 31 the other way.',
    'IPv4' => 'Documentation IP is 192.168.100.220.',
    'IPv4-mapped IPv6' => 'Documentation IP is ::ffff:192.168.100.220.',
    'octal IPv4' => 'Documentation IP in octal is 0300.0000.0002.0206.',
    'short plus-prefixed number' => 'Increase the quota by +1024.',
    'number longer than E.164' => 'Reference +1234567890123456.',
    'number embedded in an identifier' => 'Revision r0049000000000.',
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
    'example name under an ordinary country domain' => ['Write to scanner-fixture@example.co.uk.', 'email_address'],
    'example label under another top-level domain' => ['Write to scanner-fixture@example.community.', 'email_address'],
    'domain with a hyphen after example.com' => ['Write to scanner-fixture@example.com-mail.local.', 'email_address'],
    'reserved domain in the local part' => ['Write to example.com@workplace.local.', 'email_address'],
    'address after an additional at-sign' => ['Write to fixture@example.com@workplace.local.', 'email_address'],
    'test label under an ordinary domain' => ['Write to scanner-fixture@foo.test.local.', 'email_address'],
    'email with a Unicode domain label' => ['Write to fixture@büro.local.', 'email_address'],
    'email with a decomposed Unicode domain label' => ["Write to fixture@bu\u{0308}ro.local.", 'email_address'],
    'email with a Unicode local part and top-level domain' => ['Write to prüfung@büro.рф.', 'email_address'],
    'email with a punycode top-level domain' => ['Write to fixture@büro.xn--p1ai.', 'email_address'],
    'email with a Unicode suffix beyond a reserved name' => ['Write to fixture@example.org.рф.', 'email_address'],
    'placeholder credentials on an ordinary host' => ['Open https://user:pass@workplace.local/path.', 'password_in_url'],
    'placeholder host followed by an ordinary domain' => ['Open https://u:p@host.workplace.local/.', 'password_in_url'],
    'ordinary password on a reserved host' => ['Open https://fixture:synthetic-value@example.com/.', 'password_in_url'],
    'token as URL user info' => ['Open https://synthetic-token@portal.test/.', 'password_in_url'],
    'password with an email as URL username' => ['Open https://fixture@example.org:synthetic-value@portal.test/.', 'password_in_url'],
    'placeholder followed by another authority separator' => ['Open https://user:pass@example.com@workplace.local/.', 'password_in_url'],
    'credential after a documentation URL' => ['Compare https://user:pass@example.com/ with https://service:synthetic-value@portal.test/.', 'password_in_url'],
    'phone after a trademark number' => ['DE 30 2025 456 789. Call +1 415-555-0132.', 'phone_number'],
    'phone after IP on the same line' => ['Address 192.168.100.220, phone 415.555.0132.', 'phone_number'],
    'phone after version' => ['Version: 2026.123.456. Call (415) 555-0132.', 'phone_number'],
    'phone after a date' => ['On 2026-03-16 call +39 347 123 4567.', 'phone_number'],
    'phone after a UUID' => ['Revision 01966b4c-5678-7123-8123-0123456789ab. Call +1 415-555-0132.', 'phone_number'],
    'Italian dashed landline' => ['Call +39 06-1234-5678.', 'phone_number'],
    'German mobile' => ['Call +49 151 2345 6789.', 'phone_number'],
    'compact E.164' => ['Call +14155550132.', 'phone_number'],
    'Italian international dialling prefix' => ['Call 0039 347 1234567.', 'phone_number'],
    'Italian international dialling prefix without spaces' => ['Call 00393471234567.', 'phone_number'],
    'German international dialling prefix' => ['Call 0049-151-23456789.', 'phone_number'],
    'German international dialling prefix without spaces' => ['Call 004915123456789.', 'phone_number'],
    'caller ID' => ['Caller ID: 415 555 0132.', 'phone_number'],
    'mobile ID' => ['Mobile id: 347 123 4567.', 'phone_number'],
    'customer ID' => ['Customer ID: 089 1234 5678.', 'phone_number'],
    'German phone with country label' => ['Tel DE 30 2025 456 789.', 'phone_number'],
    'labelled German phone in parentheses' => ['Telephone: (DE 30 2025 456 789).', 'phone_number'],
    'abbreviated telephone label with punctuation' => ['Tel.: (DE 30 2025 456 789)', 'phone_number'],
    'phone number label' => ['Phone number: (DE 30 2025 456 789)', 'phone_number'],
    'Telefonnummer label' => ['Telefonnummer: (DE 30 2025 456 789)', 'phone_number'],
    'Rufnummer label' => ['Rufnummer (DE 30 2025 456 789)', 'phone_number'],
    'mobile no label' => ['Mobile no. (DE 30 2025 456 789)', 'phone_number'],
    'contact instructions' => ['Contact the office (DE 30 2025 456 789)', 'phone_number'],
    'WhatsApp with quoted name' => ['WhatsApp: DE 30 2025 456 789 "Anna"', 'phone_number'],
    'parentheses alone' => ['Reach us (DE 30 2025 456 789).', 'phone_number'],
    'see alone' => ['See DE 30 2025 456 789.', 'phone_number'],
    'quotes alone' => ['DE 30 2025 456 789 "Example".', 'phone_number'],
    'case reference alone' => ['DE 30 2025 456 789 (AKZ 3020254567891).', 'phone_number'],
    'labelled phone in a note about trademarks' => ["Trademark notes.\n\nTel DE 30 2025 456 789.", 'phone_number'],
    'number without a country code in a note about trademarks' => ["Trademark notes.\n\nReach us on 30 2025 456 789.", 'phone_number'],
    'contact label with trademark context' => ['Trademark office contact: (DE 30 2025 456 789).', 'phone_number'],
    'unlabelled phone before trademark registration' => ['+14155550132. Trademark DE 30 2025 456 789.', 'phone_number'],
    'phone adjacent to trademark registration' => ['New name (DE 30 2025 456 789), then call +1 415-555-0132.', 'phone_number'],
    'short English address' => ['Ship it to 31 Orchard Way.', 'postal_address'],
    'English address starting with The' => ['Ship it to 31 The Other Way.', 'postal_address'],
    'lower-case Italian address' => ['via san michele 12', 'postal_address'],
    'Italian address in prose' => ['La sede è in via dei fiori 31.', 'postal_address'],
    'French address in prose' => ['Déposer à la rue des Tilleuls 12.', 'postal_address'],
    'German address in prose' => ['Zum Lindenweg 31b.', 'postal_address'],
    'phone with groups shaped like trademark and no registry context' => ['Call 30 2025 456 789.', 'phone_number'],
    'international phone with groups shaped like a trademark' => ['Call +49 30 2025 456 789.', 'phone_number'],
    'international phone with a dotted extension' => ['Reach Anna on +49 30 2025 456 789.1', 'phone_number'],
    'international phone with a zero-prefixed country code and dotted extension' => ['Reach us at 0049 30 2025 456 789.1', 'phone_number'],
    'international phone beside a trademark registration' => ['Trademark DE 30 2025 456 789.7. Reach us at +49 30 2025 123 987.1.', 'phone_number'],
    'Mobil label with trademark context' => ['Trademark reference. Mobil: (DE 30 2025 456 789).', 'phone_number'],
    'Telefonnr label with trademark context' => ['Trademark reference. Telefonnr.: (DE 30 2025 456 789).', 'phone_number'],
    'Cellulare label with trademark context' => ['Trademark reference. Cellulare: (DE 30 2025 456 789).', 'phone_number'],
    'Dial label with trademark context' => ['Trademark reference. Dial (DE 30 2025 456 789).', 'phone_number'],
    'SMS label with trademark context' => ['Trademark reference. SMS: (DE 30 2025 456 789).', 'phone_number'],
    'ambiguous unlabelled dotted number' => ['Call 415.555.123.', 'phone_number'],
    'private key label' => ['Example user person@example.org. -----BEGIN OPENSSH PRIVATE KEY-----', 'private_key'],
    'PKCS#8 private key label' => ['-----BEGIN PRIVATE KEY-----', 'private_key'],
    'encrypted PKCS#8 private key label' => ['-----BEGIN ENCRYPTED PRIVATE KEY-----', 'private_key'],
    'Instituta key' => ['Use the connection '.'ins_live_'.str_repeat('a1B2', 10).'.', 'api_token'],
    'Excubia key' => ['Key '.'exc_test_'.str_repeat('a1B2', 10), 'api_token'],
    'Signaculum key in a URL' => ['https://id.example.com/?key='.'sig_live_'.str_repeat('a1B2', 10), 'api_token'],
    'Externa key' => ['`'.'ext_live_'.str_repeat('a1B2', 10).'`', 'api_token'],
    'older Externa key' => ['Key '.'ek_'.str_repeat('a1B2', 10), 'api_token'],
    'Excubia project token' => ['Token '.'excubia_'.str_repeat('a1B2', 10), 'api_token'],
    'Anthropic key' => ['Key '.'sk-ant-'.'api03-'.str_repeat('a1B2', 10), 'api_token'],
    'Slack token' => ['Bot '.'xoxb-'.'1234567890-'.str_repeat('a1B2', 6), 'api_token'],
    'classic GitHub token' => ['GitHub credential: '.'ghp_'.str_repeat('A1b2', 9), 'api_token'],
    'environment credential' => ["Example user person@example.org.\nexport DB_PASSWORD=synthetic-value", 'env_assignment'],
]);

it('preserves phone detection after long version lists', function (): void {
    $contents = str_repeat("v2.105.307\n", 3000).'Support phone: +1 415-555-0132.';

    $skipReason = (new SecretPiiScanner)->skipReasonForContent($contents);
    $regexError = preg_last_error();

    expect($skipReason)->toBe('secret_pii:phone_number')
        ->and($regexError)->toBe(PREG_NO_ERROR);
});

it('withholds the file if a scanner rule cannot finish', function (): void {
    $previousLimit = ini_set('pcre.backtrack_limit', '0');

    try {
        $hits = (new SecretPiiScanner)->classify('A release note.');

        expect($hits->secrets)->toContain('scan_failed')
            ->and($hits->skipReason(true))->toBe('secret_pii:scan_failed');
    } finally {
        ini_set('pcre.backtrack_limit', (string) $previousLimit);
    }
});

it('withholds provider credentials and compact account numbers', function (string $contents, string $reason): void {
    expect((new SecretPiiScanner)->skipReasonForContent($contents))->toBe('secret_pii:'.$reason);
})->with([
    'Stripe live key' => ['Stripe credential: '.'sk_live_'.str_repeat('a1B2', 6), 'api_token'],
    'Stripe restricted live key' => ['Stripe credential: '.'rk_live_'.str_repeat('C3d4', 6), 'api_token'],
    'Stripe test key' => ['Stripe credential: '.'sk_test_'.str_repeat('a1B2', 6), 'api_token'],
    'Stripe restricted test key' => ['Stripe credential: '.'rk_test_'.str_repeat('C3d4', 6), 'api_token'],
    'AWS access key ID' => ['AWS key: '.'AKIA'.str_repeat('A1', 8), 'api_token'],
    'AWS temporary credential pair' => ['aws_access_key_id = '.'ASIA'.str_repeat('B2', 8)."\naws_secret_access_key = ".str_repeat('C3d/', 10), 'api_token'],
    'AWS secret access key in JSON' => ['"SecretAccessKey": "'.str_repeat('A1b/', 10).'"', 'api_token'],
    'fine-grained GitHub token' => ['GitHub credential: '.'github_pat_'.str_repeat('E5f6', 5).'_'.str_repeat('G7h8', 15), 'api_token'],
    'signed JWT' => ['Bearer '.implode('.', ['eyJhbGciOiJIUzI1NiJ9', 'eyJzdWIiOiJmaXh0dXJlIn0', str_repeat('a', 43)]), 'api_token'],
    'encrypted JWT' => ['Bearer '.implode('.', ['eyJhbGciOiJkaXIiLCJlbmMiOiJBMTI4R0NNIn0', '', 'fixtureIV', 'fixtureCiphertext', 'fixtureTag']), 'api_token'],
    'German compact IBAN' => ['IBAN '.implode('', ['DE89', '37040044', '0532013000']), 'iban'],
    'UK compact IBAN with an alphanumeric account' => ['IBAN '.implode('', ['GB29', 'NWBK', '60161331926819']), 'iban'],
    'Norwegian compact IBAN with the shortest registered length' => ['IBAN NO1300000000000', 'iban'],
    'Kosovo compact IBAN with a registered prefix' => ['IBAN XK320000000000000000', 'iban'],
    'valid IBAN after invalid reference' => ['Reference DE88370400440532013000. IBAN '.implode('', ['DE89', '37040044', '0532013000']), 'iban'],
]);

it('allows compact references that do not meet the IBAN format', function (string $reference): void {
    expect((new SecretPiiScanner)->skipReasonForContent('Reference '.$reference.'.'))->toBeNull();
})->with([
    'incorrect checksum' => 'DE88370400440532013000',
    'valid checksum with an unregistered prefix' => 'ZZ66000000000000000000',
    'valid checksum with the wrong length for Germany' => 'DE3600000000000000000',
]);

it('finds a credential inside a sentence', function (string $text): void {
    expect((new SecretPiiScanner)->hasInlineCredential($text))->toBeTrue();
})->with([
    'The call failed: API_KEY=synthetic in the log.',
    'Connection refused (DB_PASS=synthetic).',
    'The script printed password: synthetic before it stopped.',
    'The client sent {"client_secret":"synthetic"} twice.',
    'The header X-Api-Key: synthetic was rejected.',
    'Retry sent access token = "synthetic".',
    'The call used Bearer synthetic-opaque-value and failed.',
    'The token is synthetic1234 on staging.',
    'Anmeldung mit Passwort: synthetisch fehlgeschlagen.',
    'La chiave API: sintetica era nel log.',
    'password: *synthetic',
    'The dump listed APP_KEY=base64:c3ludGhldGljLXN5bnRoZXRpYy1zeW50aGV0aWMtMTI= before the stack trace.',
    'Boot failed with app_key "base64:c3ludGhldGljLXN5bnRoZXRpYy1zeW50aGV0aWMtMTI=" on staging.',
    'The config had APP_PREVIOUS_KEYS=base64:c3ludGhldGljLXN5bnRoZXRpYw== in it.',
    'The worker reported STRIPE_KEY: synthetic and stopped.',
    'password: missing-synthetic1',
]);

it('allows prose about credentials and masked values', function (string $text): void {
    expect((new SecretPiiScanner)->hasInlineCredential($text))->toBeFalse();
})->with([
    'The API key had expired, so the request got a 401.',
    'The form reported password: missing.',
    'The log showed token=*** and API_KEY=[redacted].',
    'Rotate the secret before the token expires.',
    'The endpoint needs bearer authentication and a basic understanding of scopes.',
    'The estimate was 300 tokens: too many for the budget.',
    'Two tests pass: the third one is flaky.',
    'The parser expected a base64: prefix and the APP_KEY was missing.',
    'The primary_key = id mapping was wrong.',
    'Das Token Authentifizierungsverfahren wurde geändert.',
]);
