<?php

declare(strict_types=1);

use App\Brain\Data\BlockData;
use App\Brain\Data\CitationData;
use App\Brain\Data\LinkEdgeData;
use App\Brain\Data\ReadRequestData;
use App\Brain\Data\SectionData;
use App\Brain\Data\SkippedFileData;
use App\Brain\Data\StructuredTableData;
use App\Brain\Data\ValidationIssueData;
use App\Brain\Enums\BlockTypeEnum;
use App\Brain\Exceptions\UnsupportedManifestVersionException;
use App\Brain\Readers\BrainReader;
use App\Brain\Support\FrontmatterParser;
use App\Brain\Support\MarkdownStructureParser;
use App\Brain\Support\PathHelper;

function edgeFixture(string $name): string
{
    return dirname(__DIR__).'/Brain/Fixtures/'.$name;
}

it('validates a healthy native tree with no denylist issues', function (): void {
    $issues = BrainReader::withDefaults()->validate(new ReadRequestData(
        path: edgeFixture('native'),
        source: 'fixture',
        commit: 'deadbeef',
    ));

    expect($issues)->toBeArray();
});

it('reports unsupported manifest versions through validate', function (): void {
    $root = sys_get_temp_dir().'/instituta-manifest-'.uniqid();
    mkdir($root);
    file_put_contents($root.'/instituta.json', json_encode([
        'format' => 'instituta',
        'format_version' => 99,
    ]));

    $issues = BrainReader::withDefaults()->validate(new ReadRequestData(path: $root));

    expect($issues)->not->toBeEmpty()
        ->and($issues[0]->code)->toBe('manifest_version_unsupported');

    expect(fn () => BrainReader::withDefaults()->read(new ReadRequestData(path: $root)))
        ->toThrow(UnsupportedManifestVersionException::class);

    @unlink($root.'/instituta.json');
    @rmdir($root);
});

it('returns a path_not_directory issue for missing roots', function (): void {
    $result = BrainReader::withDefaults()->read(new ReadRequestData(
        path: sys_get_temp_dir().'/instituta-missing-'.uniqid(),
    ));

    expect($result->issues)->not->toBeEmpty()
        ->and($result->issues[0]->code)->toBe('path_not_directory')
        ->and($result->items)->toBeEmpty();
});

it('skips invalid registry json and records an issue', function (): void {
    $root = sys_get_temp_dir().'/instituta-registry-'.uniqid();
    mkdir($root);
    file_put_contents($root.'/registry.json', '{not-json');

    $result = BrainReader::withDefaults()->read(new ReadRequestData(path: $root));

    expect(collect($result->skipped)->pluck('reason')->all())->toContain('invalid_registry_json')
        ->and(collect($result->issues)->pluck('code')->all())->toContain('registry_json_invalid');

    @unlink($root.'/registry.json');
    @rmdir($root);
});

it('flags missing image alt text and invalid visibility', function (): void {
    $root = sys_get_temp_dir().'/instituta-md-'.uniqid();
    mkdir($root);
    file_put_contents($root.'/note.md', <<<'MD'
---
title: Broken note
visibility: no-such-level
---

# Broken note

![](./chart.png)

Some text with a [[Wiki Target]] link.
MD);

    $result = BrainReader::withDefaults()->read(new ReadRequestData(path: $root));
    $codes = collect($result->issues)->pluck('code')->all();

    expect($codes)->toContain('image_missing_alt')
        ->and($codes)->toContain('visibility_invalid');

    @unlink($root.'/note.md');
    @rmdir($root);
});

it('flags unparseable frontmatter fences', function (): void {
    $root = sys_get_temp_dir().'/instituta-fm-'.uniqid();
    mkdir($root);
    file_put_contents($root.'/bad.md', "---\n: not valid yaml: [[\n---\n\n# Body\n");

    $result = BrainReader::withDefaults()->read(new ReadRequestData(path: $root));

    expect(collect($result->issues)->pluck('code')->all())->toContain('frontmatter_unparseable');

    @unlink($root.'/bad.md');
    @rmdir($root);
});

it('skips vendor paths via path hygiene', function (): void {
    $root = sys_get_temp_dir().'/instituta-vendor-'.uniqid();
    mkdir($root.'/vendor/pkg', 0777, true);
    file_put_contents($root.'/vendor/pkg/README.md', "# Vendor\n");

    $result = BrainReader::withDefaults()->read(new ReadRequestData(path: $root));

    expect($result->items)->toBeEmpty()
        ->and(collect($result->skipped)->first()->reason)->toStartWith('path_hygiene:');

    @unlink($root.'/vendor/pkg/README.md');
    @rmdir($root.'/vendor/pkg');
    @rmdir($root.'/vendor');
    @rmdir($root);
});

it('never reads editor and trash folders and reports each file as skipped', function (string $folder, ?string $reported = null): void {
    $root = sys_get_temp_dir().'/instituta-tools-'.uniqid();
    File::ensureDirectoryExists($root.'/'.$folder.'/plugins/sync');
    File::put($root.'/note.md', "# Kept\n");
    File::put($root.'/about-'.trim(basename($folder), '.').'.md', "# Also kept\n");
    File::put($root.'/'.$folder.'/plugins/sync/README.md', "# Plugin\n");
    File::put($root.'/'.$folder.'/plugins/sync/data.json', '{"value":"synthetic"}');
    File::put($root.'/'.$folder.'/plugins/sync/registry.json', '{"items":[{"name":"card"}]}');
    File::put($root.'/'.$folder.'/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');

    try {
        $result = BrainReader::withDefaults()->read(new ReadRequestData(path: $root));
    } finally {
        File::deleteDirectory($root);
    }

    $reason = 'path_hygiene:'.($reported ?? $folder).'/';
    expect(collect($result->items)->pluck('title')->sort()->values()->all())->toBe(['Also kept', 'Kept'])
        ->and($result->filesRead)->toBe(2)
        ->and(collect($result->skipped)->pluck('reason', 'path')->all())->toBe([
            $folder.'/logo.svg' => $reason,
            $folder.'/plugins/sync/README.md' => $reason,
            $folder.'/plugins/sync/data.json' => $reason,
            $folder.'/plugins/sync/registry.json' => $reason,
        ]);
})->with([
    ['.obsidian'], ['.trash'], ['.vscode'], ['.idea'], ['.vs'], ['.fleet'], ['.zed'], ['.history'],
    ['team/.Obsidian', '.obsidian'], ['.obsidian-mobile', '.obsidian'], ['.Trash-1000', '.trash'],
]);

it('indexes no item from credential files, whatever they hold', function (string $name, string $contents): void {
    $root = sys_get_temp_dir().'/instituta-secret-types-'.uniqid();
    File::ensureDirectoryExists($root);
    // The same registry under its real name proves that the file type, and not its shape, keeps it out.
    File::put($root.'/registry.json', '{"items":[{"name":"card"}]}');
    File::put($root.'/'.$name, $contents);

    try {
        $result = BrainReader::withDefaults()->read(new ReadRequestData(path: $root));
    } finally {
        File::deleteDirectory($root);
    }

    expect(collect($result->items)->pluck('path')->all())->toBe(['registry.json', 'registry/card'])
        ->and(json_encode($result))->not->toContain('opaque-sample');
})->with([
    // None of these values looks like a secret to the content scanner, so only the file type protects them.
    'registry-shaped json' => ['credentials.json', '{"items":[{"name":"opaque-sample","type":"registry:ui"}]}'],
    'composer auth' => ['auth.json', '{"http-basic":{"repo.example.test":{"username":"opaque-sample","value":"opaque-sample"}}}'],
    'yaml' => ['secrets.yml', "title: opaque-sample\nvalue: opaque-sample\n"],
    'yaml list' => ['secrets.yaml', "items:\n  - name: opaque-sample\n"],
    'markdown in text' => ['token.txt', "---\ntitle: opaque-sample\n---\n\n# opaque-sample\n"],
    'certificate' => ['server.pem', "-----BEGIN CERTIFICATE-----\nopaque-sample\n-----END CERTIFICATE-----\n"],
    'key' => ['server.key', "# opaque-sample\n"],
    'key store' => ['store.p12', "\x30\x82opaque-sample"],
    'ssh key' => ['id_ed25519', "# opaque-sample\n"],
    'npm' => ['.npmrc', "//registry.example.test/:_auth=opaque-sample\n"],
    'netrc' => ['.netrc', "machine example.test login sample account opaque-sample\n"],
    'finder' => ['.DS_Store', "\0\0\0\1Bud1opaque-sample"],
]);

it('parses fenced code blocks and wiki links in structure parser', function (): void {
    $parser = new MarkdownStructureParser;
    $parsed = $parser->parse(<<<'MD'
# Title

Intro paragraph.

```php
echo "hi";
```

See [[Other Note]].
MD, 'demo.md');

    expect($parsed['sections'])->not->toBeEmpty()
        ->and(collect($parsed['sections'])->flatMap->blocks->contains(
            fn (BlockData $block): bool => $block->type === BlockTypeEnum::Code,
        ))->toBeTrue()
        ->and(collect($parsed['edges'])->pluck('target')->all())->toContain('Other Note');

    expect($parser->firstParagraphSummary(''))->toBe('')
        ->and($parser->firstParagraphSummary(str_repeat('word ', 80)))->toEndWith('…');
});

it('parses frontmatter and normalises paths', function (): void {
    $parser = new FrontmatterParser;
    $ok = $parser->parse("---\ntitle: Hi\n---\n\nBody\n");
    expect($ok['frontmatter']['title'])->toBe('Hi')
        ->and($ok['body'])->toContain('Body')
        ->and($ok['parse_error'])->toBeFalse();

    $empty = $parser->parse("No fences\n");
    expect($empty['frontmatter'])->toBe([])
        ->and($empty['parse_error'])->toBeFalse();

    expect(PathHelper::posixRelative('/tmp/root', '/tmp/root/a/b.md'))->toBe('a/b.md')
        ->and(PathHelper::posixRelative('/tmp/root', '/tmp/root'))->toBe('')
        ->and(PathHelper::extension('Foo.MD'))->toBe('md')
        ->and(PathHelper::filename('rules/coding.md'))->toBe('coding');
});

it('serialises contract-shaped data objects', function (): void {
    $citation = new CitationData('src', 'path.md', 'intro', 'abc');
    $block = new BlockData(BlockTypeEnum::Text, ['text' => 'hi']);
    $section = new SectionData('intro', 'Intro', 2, 0, 'body', [$block]);
    $table = new StructuredTableData('t', [['key' => 'a']], [['a' => 1]], 0);
    $edge = new LinkEdgeData('a.md', 'b.md', 'links_to', 'intro');
    $skip = new SkippedFileData('x.md', 'reason');
    $issue = new ValidationIssueData('x.md', 'code', 'msg');

    expect($citation->toArray()['commit'])->toBe('abc')
        ->and($block->toArray()['type'])->toBe('text')
        ->and($section->toArray()['anchor'])->toBe('intro')
        ->and($table->toArray()['table_key'])->toBe('t')
        ->and($edge->toArray()['relation'])->toBe('links_to')
        ->and($skip->toArray()['reason'])->toBe('reason')
        ->and($issue->toArray()['code'])->toBe('code');
});

it('keeps each section source markdown and line span, ignoring heading-like lines in code', function (): void {
    $body = "Intro.\n\n# Brand\n\nSome **bold** [link](x.md).\n\n## Colours\n\n```md\n# not a heading\n```\n\n## Type\n\nInter.\n";

    $sections = (new MarkdownStructureParser)->parse($body, 'brand.md')['sections'];

    expect(array_map(fn (SectionData $section): array => [$section->anchor, $section->startLine, $section->endLine], $sections))
        ->toBe([['body', 1, 2], ['brand', 3, 6], ['brand/colours', 7, 12], ['brand/type', 13, 16]])
        ->and($sections[1]->markdown)->toBe("# Brand\n\nSome **bold** [link](x.md).")
        ->and($sections[2]->markdown)->toBe("## Colours\n\n```md\n# not a heading\n```");
});

it('gives code-only headings distinct anchors while preserving existing prose and emoji anchors', function (): void {
    $parsed = (new MarkdownStructureParser)->parse(<<<'MD'
# Tools
## `instituta_gaps`
Read the [gap contract](gaps.md).
### Details
## `instituta_read`
## Use `instituta_search` now
## `search_tips`
## 🔎 Search tips
## 🧭
MD, 'tools.md');

    expect(array_map(fn (SectionData $section): array => [$section->heading, $section->anchor], $parsed['sections']))
        ->toBe([
            ['Tools', 'tools'],
            ['instituta_gaps', 'tools/instituta-gaps'],
            ['Details', 'tools/section/details'],
            ['instituta_read', 'tools/instituta-read'],
            ['Use  now', 'tools/use-now'],
            ['search_tips', 'tools/search-tips-2'],
            ['🔎 Search tips', 'tools/search-tips'],
            ['🧭', 'tools/section'],
        ])
        ->and($parsed['edges'][0]->fromSection)->toBe('tools/instituta-gaps');
});

it('suffixes repeated anchors and preserves the original anchors of later headings', function (): void {
    $sections = (new MarkdownStructureParser)->parse(<<<'MD'
# API
## Details
## Details
## Details 2
## Use `read`
## Use `write`
## `GET` / `POST`
## `PATCH` / `PUT`
# CLI
## Details
MD, 'tools.md')['sections'];

    expect(array_map(fn (SectionData $section): string => $section->anchor, $sections))->toBe([
        'api', 'api/details', 'api/details-3', 'api/details-2', 'api/use', 'api/use-2',
        'api/section', 'api/section-2', 'cli', 'cli/details',
    ]);
});

it('summarizes the first descriptive paragraph nested in Markdown blocks', function (string $body, string $summary): void {
    expect((new MarkdownStructureParser)->firstParagraphSummary($body))->toBe($summary);
})->with([
    'list' => ["- `ci`\n- Run `pest` before publishing.\n\nLater details.", 'Run pest before publishing.'],
    'blockquote' => ["> `ci`\n> Review the `summary` before sharing.\n\nLater details.", 'Review the summary before sharing.'],
]);
