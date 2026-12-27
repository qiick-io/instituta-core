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

it('matches a singular and its plural at the same word position', function (): void {
    $terms = SearchQueryData::terms('retry retries');

    expect($terms)->toBe(['retry'])
        ->and(SearchQueryData::prefixVariants('retry'))->toBe(['retry', 'retries'])
        ->and(SearchQueryData::matches($terms, '', '', 'Wait before a retry.'))->toBe([0 => false])
        ->and(SearchQueryData::matches($terms, '', 'Scheduled retries', 'Wait before a retry.'))->toBe([0 => true])
        ->and(SearchQueryData::matches($terms, '', '', 'Retrieve the archived record.'))->toBe([]);
});

it('never counts Italian or German function words as distinctive', function (): void {
    expect(SearchQueryData::terms('Preparare la presentazione per la fiera di marzo'))->toBe(['preparare', 'presentazione', 'fiera', 'marzo'])
        ->and(SearchQueryData::terms('Die Präsentation für die Messe vorbereiten'))->toBe(['präsentation', 'messe', 'vorbereiten']);
});

it('keeps English acronyms that are also Italian or German function words', function (): void {
    expect(SearchQueryData::terms('AI model rules'))->toBe(['ai', 'model', 'rule'])
        ->and(SearchQueryData::phrases('AI model rules'))->toContain('ai model')
        ->and(SearchQueryData::terms('CI pipeline'))->toBe(['ci', 'pipeline'])
        ->and(SearchQueryData::phrases('CI pipeline'))->toBe(['ci pipeline'])
        ->and(SearchQueryData::terms('Aggiornare la CI per il deploy'))->toBe(['aggiornare', 'ci', 'deploy'])
        ->and(SearchQueryData::terms('Die CI-Pipeline für das Release'))->toBe(['ci', 'pipeline', 'release']);
});
