<?php

declare(strict_types=1);

use Tests\Support\LessonIndexEvalService;

it('keeps the best 25 index lines in their original display order', function (): void {
    $index = [];

    foreach (range(1, 25) as $position) {
        $index['L'.$position] = 'Update application notes | Revising the handbook.';
    }

    $index['L26'] = 'Check archive permissions | Downloading an archived report.';
    $index['L27'] = 'Choose a font | Updating a page theme.';

    expect(LessonIndexEvalService::prefilter('Downloading archived reports', $index))
        ->toBe(array_slice($index, 0, 24, true) + ['L26' => $index['L26']]);
});
