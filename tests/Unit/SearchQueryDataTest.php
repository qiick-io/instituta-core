<?php

declare(strict_types=1);

use App\Brain\Data\SearchQueryData;

it('uses short prefixes for regular English inflections', function (): void {
    expect(SearchQueryData::terms('Hashed keys, inspected latches, moved policies'))->toBe([
        'hash', 'key', 'inspect', 'latch', 'mov', 'polic',
    ])->and(SearchQueryData::phrases('hashed keys'))->toBe(['hash key'])
        ->and(SearchQueryData::terms('status DB_CLIENT', isUnderscorePartOfWord: true))->toBe(['status', 'db_client']);
});
