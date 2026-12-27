<?php

declare(strict_types=1);

use App\Brain\Data\SearchQueryData;
use App\Services\ActionCheckService;

it('uses short prefixes for regular English inflections', function (): void {
    expect(SearchQueryData::terms('Hashed keys, inspected latches, moved policies'))->toBe([
        'hash', 'key', 'inspect', 'latch', 'mov', 'policy',
    ])->and(SearchQueryData::phrases('hashed keys'))->toBe(['hash key'])
        ->and(SearchQueryData::terms('status DB_CLIENT', isUnderscorePartOfWord: true))->toBe(['status', 'db_client'])
        ->and(SearchQueryData::terms('Webhook signing and retries'))->toBe(['webhook', 'signing', 'retry'])
        ->and(SearchQueryData::matchedWords([0 => false, 1 => true, 2 => true], 2))->toBe(2);
});

it('matches a singular and its plural at the same word position', function (): void {
    $terms = SearchQueryData::terms('retry retries');

    expect($terms)->toBe(['retry'])
        ->and(SearchQueryData::prefixVariants('retry'))->toBe(['retry', 'retries'])
        ->and(SearchQueryData::matches($terms, '', '', 'Wait before a retry.'))->toBe([0 => false])
        ->and(SearchQueryData::matches($terms, '', 'Scheduled retries', 'Wait before a retry.'))->toBe([0 => true])
        ->and(SearchQueryData::matches($terms, '', '', 'Retrieve the archived record.'))->toBe([]);
});

it('keeps shared search terms as on develop for acronyms and words that are also Italian or German', function (string $query, array $terms, array $phrases): void {
    expect(SearchQueryData::terms($query))->toBe($terms)
        ->and(SearchQueryData::phrases($query))->toBe($phrases);
})->with([
    'lowercase ai' => ['ai model rules', ['ai', 'model', 'rule'], ['ai model', 'model rule']],
    'uppercase AI' => ['AI model rules', ['ai', 'model', 'rule'], ['ai model', 'model rule']],
    'lowercase ci' => ['ci pipeline', ['ci', 'pipeline'], ['ci pipeline']],
    'die casting' => ['die casting', ['die', 'casting'], ['die casting']],
    'Italian' => ['fiera di marzo', ['fiera', 'di', 'marzo'], ['fiera di', 'di marzo']],
]);

it('drops Italian and German function words only from the text an action check matches', function (): void {
    expect(ActionCheckService::matchText('Preparare la presentazione per la fiera di marzo'))->toBe('Preparare presentazione fiera marzo')
        ->and(ActionCheckService::matchText('Die CI-Pipeline für das Release'))->toBe('CI-Pipeline Release')
        ->and(ActionCheckService::matchText('Per la'))->toBe('Per la');
});
