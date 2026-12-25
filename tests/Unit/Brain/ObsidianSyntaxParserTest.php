<?php

declare(strict_types=1);

use App\Brain\Support\MarkdownStructureParser;
use App\Brain\Support\ObsidianSyntaxParser;
use App\Services\SectionHtmlRendererService;

it('reads tags as Obsidian does', function (string $text, array $tags): void {
    expect((new MarkdownStructureParser)->parse($text, 'note.md')['tags'])->toBe($tags);
})->with([
    'nested and unicode' => ["#area/topic and #café\n", ['area/topic', 'café']],
    'numbers and glued signs' => ["Issue #12, C# and a#b, https://example.test/#part\n", []],
    'mixed digits' => ["#2026-plan\n", ['2026-plan']],
    'list items stay apart' => ["- one #first\n- #second two\n", ['first', 'second']],
    'code' => ["`#inline`\n\n```\n#fenced\n```\n", []],
    'heading' => ["# Title #topic\n", ['topic']],
]);

it('resolves fragments to section anchors', function (string $target, ?string $anchor): void {
    $sections = array_map(
        static fn ($section): array => ['anchor' => $section->anchor, 'heading' => $section->heading, 'level' => $section->level, 'markdown' => $section->markdown],
        (new MarkdownStructureParser)->parse("# Plan\n\n## Alpha\n\n### Steps\n\nOne ^one\n\n## Beta\n\n### Steps\n\n- Two ^two-b\n\n## 日本語\n\nText ^x\n\n## 中文\n\nText\n", 'plan.md')['sections'],
    );

    expect(ObsidianSyntaxParser::sectionAnchor($target, $sections))->toBe($anchor);
})->with([
    ['plan', null],
    ['plan#Alpha', 'plan/alpha'],
    ['plan#Steps', 'plan/alpha/steps'],
    ['plan#Beta#Steps', 'plan/beta/steps'],
    ['plan#^two-b', 'plan/beta/steps'],
    ['plan#^missing', null],
    ['plan#Missing', null],
    ['plan#plan/beta/steps', 'plan/beta/steps'],
    ['plan#中文', 'plan/section-2'],
]);

it('leaves code as written and escapes callout titles', function (): void {
    $render = fn (string $markdown): string => (new SectionHtmlRendererService)->render($markdown, ['pic.png' => '/brain-assets/01a2a20e-bab3-7f68-8bb0-7e7c724b43b2']);

    expect($render("Use `![[pic.png]]` here.\n\n```\n![[pic.png]] ^id\n```\n"))->toContain('<code>![[pic.png]]</code>')->toContain('![[pic.png]] ^id')
        ->and($render("A stray ` mark.\n\n![[pic.png]]\n\nAnother ` mark.\n"))->toContain('<img src=')
        ->and($render("> [!<b>] Title\n> Body\n"))->toContain('<blockquote>')
        ->and($render("> [!note] <script>x</script> ![[pic.png]]\n> Body\n"))->not->toContain('<script>')
        ->and($render("![[Missing note]]\n"))->toBe('<p>Missing note</p>')
        ->and($render("![x](javascript:alert)\n"))->not->toContain('javascript:');
});

it('makes a card only from a resolved wiki embed', function (): void {
    $render = fn (string $markdown): string => (new SectionHtmlRendererService)->render($markdown, ['Plan' => '/explorer/plan']);

    expect($render('![[Plan]]'))->toContain('data-embed="card"')
        ->and($render('![x](/embed-card:https://evil.example/a)'))->not->toContain('data-embed')->not->toContain('href="https://evil.example')
        ->and($render('![x](https://evil.example/a)'))->not->toContain('data-embed')
        ->and($render('![[https://evil.example/a]]'))->not->toContain('data-embed');
});
