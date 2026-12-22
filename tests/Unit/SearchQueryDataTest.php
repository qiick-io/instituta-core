<?php

declare(strict_types=1);

use App\Brain\Data\SearchQueryData;

it('uses short prefixes for regular English inflections', function (): void {
    expect(SearchQueryData::terms('Hashed keys, inspected latches, moved policies'))->toBe([
        'hash', 'key', 'inspect', 'latch', 'mov', 'policy',
    ])->and(SearchQueryData::phrases('hashed keys'))->toBe(['hash key'])
        ->and(SearchQueryData::terms('status DB_CLIENT', isUnderscorePartOfWord: true))->toBe(['status', 'db_client'])
        ->and(SearchQueryData::terms('Webhook signing and retries'))->toBe(['webhook', 'signing', 'retry'])
        ->and(SearchQueryData::matchedWords([0 => false, 1 => true, 2 => true], 2))->toBe(2);
});
