<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Ai\Agents\ProposalDraftWriter;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Support\DocumentTextExtractor;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum as ApplicationRoleEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Company;
use App\Models\Item;
use App\Models\OffboardingRequest;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use App\Services\BrainRequestScopeService;
use App\Services\ClientErasureService;
use App\Services\ClientExportService;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PdfFixture;

const PERSONAL_DATA_REVIEW_TOKEN = 'ghp_'.'aB2aB2aB2aB2aB2aB2aB2aB2aB2aB2aB2aB2';

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    Queue::fake();
    Storage::fake('local');
    config(['instituta.mcp.enabled' => true, 'instituta.files_disk' => 'local', 'ai.assistant.enabled' => true]);
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create();
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->brainPath = storage_path('framework/testing/probe545-'.Str::uuid7());
    File::ensureDirectoryExists($this->brainPath);
    File::put($this->brainPath.'/operations.md', "# Operations\n\nOrdinary handbook text.");
    $this->source = app(SourceRegistryService::class)->add(
        $this->organisation, 'Probe Handbook', SourceProviderEnum::Local,
        localPath: $this->brainPath, ref: null, isShared: true,
    );
});

afterEach(function (): void {
    File::deleteDirectory($this->brainPath);
});

/** @return array<string, bool|string> */
function probeEnable(Source $source): array
{
    return [
        'allows_personal_data' => true,
        'personal_data_configuration' => $source->refresh()->personalDataConfigurationFingerprint(),
        'confirmed' => true,
        'password' => 'password',
    ];
}

/** @param array<string, string> $entries */
function probeZip(string $path, array $entries): void
{
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($entries as $name => $contents) {
        $zip->addFromString($name, $contents);
    }
    $zip->close();
}

/** @return list<string> */
function probePaths(Source $source): array
{
    return array_values(Item::query()->where('source_id', $source->id)->orderBy('path')->pluck('path')->all());
}

it('does not ingest a zip that contains a private key or .env secret', function (): void {
    probeZip($this->brainPath.'/backup.zip', ['.env' => "DB_PASSWORD=synthetic\nTOKEN=".PERSONAL_DATA_REVIEW_TOKEN, 'id_rsa' => "-----BEGIN OPENSSH PRIVATE KEY-----\nx"]);
    $this->actingAs($this->owner)->patch(route('repositories.personal-data.update', $this->source), probeEnable($this->source))->assertRedirect();
    app(SourceSyncService::class)->sync($this->source);
    expect(probePaths($this->source))->not->toContain('backup.zip');
});

it('does not ingest a legacy .xls/.doc carrying a token in plain bytes', function (): void {
    File::put($this->brainPath.'/legacy.xls', "\xD0\xCF\x11\xE0 token ".PERSONAL_DATA_REVIEW_TOKEN.' end');
    File::put($this->brainPath.'/legacy.doc', "\xD0\xCF\x11\xE0 DB_PASSWORD=synthetic-local\n");
    File::put($this->brainPath.'/legacy.ppt', "\xD0\xCF\x11\xE0 DB_PASSWORD=synthetic-local\n");
    app(SourceSyncService::class)->sync($this->source);
    expect(probePaths($this->source))->not->toContain('legacy.xls', 'legacy.doc', 'legacy.ppt');
});

it('skips a malformed PDF even when the source is approved', function (): void {
    File::put($this->brainPath.'/broken.pdf', "%PDF-1.4\n1 0 obj << /Title (".PERSONAL_DATA_REVIEW_TOKEN.") >> endobj\n%%EOF");
    $this->actingAs($this->owner)->patch(route('repositories.personal-data.update', $this->source), probeEnable($this->source))->assertRedirect();

    $report = app(SourceSyncService::class)->sync($this->source);

    expect(collect($report['skipped'])->pluck('reason', 'path')->get('broken.pdf'))->toBe('asset_unscannable')
        ->and(probePaths($this->source))->not->toContain('broken.pdf');
});

it('blocks a PDF containing a secret only in its document metadata', function (): void {
    $title = bin2hex(PERSONAL_DATA_REVIEW_TOKEN);
    File::put($this->brainPath.'/info.pdf', PdfFixture::withPages(['Plain page'], "/Title <$title> /Author (ada@fixture.localhost)"));
    $this->actingAs($this->owner)->patch(route('repositories.personal-data.update', $this->source), probeEnable($this->source))->assertRedirect();

    $report = app(SourceSyncService::class)->sync($this->source);

    expect(collect($report['skipped'])->pluck('reason', 'path')->get('info.pdf'))->toBe('secret_pii:api_token')
        ->and(probePaths($this->source))->not->toContain('info.pdf');
});

it('screens printable PDF bytes outside the page text and document properties', function (): void {
    $pdf = PdfFixture::withPages(['Plain page'], "/Title (Report)\n% ".PERSONAL_DATA_REVIEW_TOKEN."\n");
    File::put($this->brainPath.'/comment.pdf', $pdf);

    $report = app(SourceSyncService::class)->sync($this->source);

    expect(collect($report['skipped'])->pluck('reason', 'path')->get('comment.pdf'))->toBe('secret_pii:api_token')
        ->and(probePaths($this->source))->not->toContain('comment.pdf');
});

it('skips a PDF with an embedded file it cannot screen', function (): void {
    $pdf = PdfFixture::withPages(['Plain page'], embeddedText: 'token '.PERSONAL_DATA_REVIEW_TOKEN);
    File::put($this->brainPath.'/attachment.pdf', $pdf);

    $report = app(SourceSyncService::class)->sync($this->source);

    expect(collect($report['skipped'])->pluck('reason', 'path')->get('attachment.pdf'))->toBe('asset_unscannable')
        ->and(probePaths($this->source))->not->toContain('attachment.pdf');
});

it('applies source approval to personal data in PDF metadata without indexing it', function (): void {
    $author = bin2hex('ada@fixture.localhost');
    File::put($this->brainPath.'/contacts.pdf', PdfFixture::withPages(['Plain page'], "/Author <$author>"));

    $report = app(SourceSyncService::class)->sync($this->source);
    expect(collect($report['skipped'])->pluck('reason', 'path')->get('contacts.pdf'))->toBe('secret_pii:email_address');

    $this->actingAs($this->owner)->patch(route('repositories.personal-data.update', $this->source), probeEnable($this->source))->assertRedirect();
    app(SourceSyncService::class)->sync($this->source);

    $item = Item::query()->where('source_id', $this->source->id)->where('path', 'contacts.pdf')->sole();
    expect($item->hasPersonalData())->toBeTrue()
        ->and($item->visibility)->toBe(VisibilityEnum::Restricted)
        ->and($item->sections()->sole()->body)->toContain('Plain page')->not->toContain('ada@fixture.localhost');
});

it('skips unsupported binary font files even when the source is approved', function (): void {
    $fonts = [
        'brand.ttf' => "\x00\x01\x00\x00name ",
        'brand.otf' => "OTTO\x00name ",
        'brand.woff' => "wOFF\x00 ",
        'brand.woff2' => "wOF2\x00 ",
    ];
    foreach ($fonts as $path => $header) {
        File::put($this->brainPath.'/'.$path, $header.PERSONAL_DATA_REVIEW_TOKEN);
    }
    $this->actingAs($this->owner)->patch(route('repositories.personal-data.update', $this->source), probeEnable($this->source))->assertRedirect();

    $report = app(SourceSyncService::class)->sync($this->source);
    $reasons = collect($report['skipped'])->pluck('reason', 'path')->all();

    expect($reasons)->toMatchArray(array_fill_keys(array_keys($fonts), 'asset_unscannable'))
        ->and(probePaths($this->source))->not->toContain(...array_keys($fonts));
});

it('does not ingest a docx whose header or footer holds a secret', function (string $part): void {
    probeZip($this->brainPath.'/memo.docx', [
        '[Content_Types].xml' => '<Types/>',
        'word/document.xml' => '<w:document><w:body><w:p><w:r><w:t>Plain memo</w:t></w:r></w:p></w:body></w:document>',
        'word/'.$part.'1.xml' => '<w:p><w:r><w:t>'.PERSONAL_DATA_REVIEW_TOKEN.'</w:t></w:r></w:p>',
    ]);
    app(SourceSyncService::class)->sync($this->source);
    expect(probePaths($this->source))->not->toContain('memo.docx');
})->with(['header', 'footer']);

it('does not ingest an xlsx with a secret in an inline string cell', function (): void {
    probeZip($this->brainPath.'/keys.xlsx', [
        '[Content_Types].xml' => '<Types/>',
        'xl/workbook.xml' => '<workbook><sheets><sheet name="S" sheetId="1"/></sheets></workbook>',
        'xl/sharedStrings.xml' => '<sst><si><t>Name</t></si></sst>',
        'xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row><c t="inlineStr"><is><t>'.PERSONAL_DATA_REVIEW_TOKEN.'</t></is></c></row></sheetData></worksheet>',
    ]);
    app(SourceSyncService::class)->sync($this->source);
    expect(probePaths($this->source))->not->toContain('keys.xlsx');
});

it('keeps personal data in a zip out of an unapproved source', function (): void {
    probeZip($this->brainPath.'/contacts.zip', ['contacts.csv' => "name,email\nAda,ada@fixture.localhost\n"]);
    app(SourceSyncService::class)->sync($this->source);
    expect(probePaths($this->source))->not->toContain('contacts.zip');

    $this->actingAs($this->owner)->patch(route('repositories.personal-data.update', $this->source), probeEnable($this->source))->assertRedirect();
    app(SourceSyncService::class)->sync($this->source);
    $item = Item::query()->where('source_id', $this->source->id)->where('path', 'contacts.zip')->sole();
    expect($item->hasPersonalData())->toBeTrue()->and($item->visibility)->toBe(VisibilityEnum::Restricted);
});

it('skips a document when its extracted text exceeds the screening limit', function (): void {
    probeZip($this->brainPath.'/too-long.docx', [
        'word/document.xml' => '<w:document><w:p><w:t>Start'.str_repeat(' ', DocumentTextExtractor::MAX_TEXT_CHARS).'End</w:t></w:p></w:document>',
    ]);

    $report = app(SourceSyncService::class)->sync($this->source);

    expect(collect($report['skipped'])->pluck('reason', 'path')->get('too-long.docx'))->toBe('asset_unscannable')
        ->and(probePaths($this->source))->not->toContain('too-long.docx');
});

it('blocks common plain password notations even with the flag on', function (string $body): void {
    $this->actingAs($this->owner)->patch(route('repositories.personal-data.update', $this->source), probeEnable($this->source))->assertRedirect();
    File::put($this->brainPath.'/creds.md', str_starts_with($body, '---') ? $body."\n" : "# Creds\n\n".$body."\n");
    app(SourceSyncService::class)->sync($this->source);
    expect(probePaths($this->source))->not->toContain('creds.md');
})->with([
    'list item' => '- password: hunter2-synthetic',
    'bold label' => '**Password:** hunter2-synthetic',
    'php var' => '$password = "hunter2-synthetic";',
    'js camel' => 'const apiKey = "abcd1234efgh5678ijkl";',
    'yaml escaped token' => "---\ntitle: x\nnote: \"\\u0067hp_aB2aB2aB2aB2aB2aB2aB2aB2aB2aB2aB2aB2\"\n---\n# x",
    'html entity token' => '&#103;hp_aB2aB2aB2aB2aB2aB2aB2aB2aB2aB2aB2aB2',
    'fenced env' => "```\nexport DEMO_PASSWORD=local-fixture-password\n```",
    'basic auth header' => 'Authorization: Basic dXNlcjpwYXNzd29yZA==',
    'short basic auth header' => 'Authorization: Basic dTpw',
    'bearer header' => 'Authorization: Bearer abcdefghijklmnopqrstuvwxyz012345',
]);

it('never sends a protected item to the AI draft provider', function (): void {
    assignOrganisationRole($this->owner, ApplicationRoleEnum::Admin, $this->organisation->id);
    File::put($this->brainPath.'/directory.md', "---\nid: people/directory\n---\n# Directory\n\nContact coordinator@fixture.localhost.");
    $this->actingAs($this->owner)->patch(route('repositories.personal-data.update', $this->source), probeEnable($this->source))->assertRedirect();
    app(SourceSyncService::class)->sync($this->source);
    $item = Item::query()->where('path', 'directory.md')->sole();
    expect($item->hasPersonalData())->toBeTrue();
    ProposalDraftWriter::fake(['# x']);
    $this->postJson(route('ai.drafts'), ['request' => 'Rewrite', 'stable_key' => $item->stable_key])->assertUnprocessable();
    ProposalDraftWriter::assertNeverPrompted();
});

it('refuses a CLI key export that would omit protected live items or revisions', function (): void {
    $company = Company::factory()->client()->create(['organisation_id' => $this->organisation->id]);
    $source = app(SourceRegistryService::class)->add(
        $this->organisation, 'Client handbook', SourceProviderEnum::Local,
        localPath: $this->brainPath, ref: null, scopeType: ScopeTypeEnum::Company, companyId: $company->id,
    );
    File::put($this->brainPath.'/directory.md', "# Directory\n\nContact coordinator@fixture.localhost.");
    $this->actingAs($this->owner)->patch(route('repositories.personal-data.update', $source), probeEnable($source))->assertRedirect();
    app(SourceSyncService::class)->sync($source);
    $key = app(CreateApiKeyAction::class)->execute(
        $this->principal, 'Export key', ScopeTypeEnum::Organisation, $this->organisation->id,
        RoleEnum::Owner, VisibilityEnum::Restricted,
    );
    $args = ['company' => $company->id, '--path' => $this->brainPath.'/export'];
    putenv('INSTITUTA_API_KEY='.$key['plain']);
    try {
        $this->artisan('instituta:export', $args)
            ->expectsOutputToContain('Client export would omit 1 item(s) and 1 protected revision(s).')->assertFailed();

        $this->patch(route('repositories.personal-data.update', $source), [
            'allows_personal_data' => false,
            'personal_data_configuration' => $source->refresh()->personalDataConfigurationFingerprint(),
        ])->assertRedirect();
        app(SourceSyncService::class)->sync($source);

        $this->artisan('instituta:export', $args)
            ->expectsOutputToContain('Client export would omit 0 item(s) and 1 protected revision(s).')->assertFailed();
    } finally {
        putenv('INSTITUTA_API_KEY');
    }

    expect(OffboardingRequest::query()->where('company_id', $company->id)->exists())->toBeFalse()
        ->and(File::isDirectory($this->brainPath.'/export'))->toBeFalse();
});

it('refuses erasure when a client sync published items after the previous export', function (): void {
    $company = Company::factory()->client()->create(['organisation_id' => $this->organisation->id]);
    $source = app(SourceRegistryService::class)->add(
        $this->organisation, 'Client handbook', SourceProviderEnum::Local,
        localPath: $this->brainPath, ref: null, scopeType: ScopeTypeEnum::Company, companyId: $company->id,
    );
    $this->actingAs($this->owner);
    app(SourceSyncService::class)->sync($source);
    $perimeter = app(BrainRequestScopeService::class)->forScope($this->principal, ScopeTypeEnum::Organisation, $this->organisation->id);
    $export = app(ClientExportService::class)->export($company, $perimeter, $this->brainPath.'/export');

    File::put($this->brainPath.'/later.md', "# Later\n\nWritten after the export.");
    app(SourceSyncService::class)->sync($source);

    expect(fn () => app(ClientErasureService::class)->erase($export['request']))
        ->toThrow(InvalidArgumentException::class, 'The preceding export omits items or protected revisions that would be erased. Create a complete client export first.');
    expect(probePaths($source))->toBe(['later.md', 'operations.md']);
});

it('hides protected items from API key search, context and changes', function (): void {
    File::put($this->brainPath.'/directory.md', "# Staffdirectoryprobe\n\nContact coordinator@fixture.localhost.");
    $this->actingAs($this->owner)->patch(route('repositories.personal-data.update', $this->source), probeEnable($this->source))->assertRedirect();
    app(SourceSyncService::class)->sync($this->source);
    $this->app['auth']->guard('web')->logout();
    $key = app(CreateApiKeyAction::class)->execute(
        $this->principal, 'Agent key', ScopeTypeEnum::Organisation, $this->organisation->id,
        RoleEnum::Owner, VisibilityEnum::Restricted,
    );
    $headers = ['Authorization' => 'Bearer '.$key['plain']];
    $org = $this->organisation->id;
    foreach (["/api/v1/search?scope={$org}&q=Staffdirectoryprobe", "/api/v1/context?scope={$org}&q=Staffdirectoryprobe", "/api/v1/changes?scope={$org}&since=2000-01-01T00:00:00Z", "/api/v1/search?scope={$org}&q=Ordinary"] as $url) {
        $response = $this->getJson($url, $headers);
        expect($response->status())->toBe(200)->and($response->getContent())->not->toContain('coordinator@fixture.localhost')->not->toContain('Staffdirectoryprobe', $url.' '.$response->status());
    }
});

it('rejects a user whose permission comes from another organisation', function (): void {
    $other = Organisation::factory()->create();
    $user = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($user, $this->organisation, RoleEnum::Member);
    assignOrganisationRole($user, ApplicationRoleEnum::Admin, $this->organisation->id);
    app(GrantOrganisationAccessAction::class)->execute($user, $other, RoleEnum::Member);
    assignOrganisationRole($user, ApplicationRoleEnum::Admin, $other->id);
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($other->id);
    $user->givePermissionTo(PermissionEnum::CanManageSourcePersonalData->value);
    $registrar->setPermissionsTeamId($this->organisation->id);
    $this->actingAs($user)->patchJson(route('repositories.personal-data.update', $this->source), probeEnable($this->source))->assertForbidden();
    expect($this->source->refresh()->personal_data_consent_id)->toBeNull();

    $user->givePermissionTo(PermissionEnum::CanManageSourcePersonalData->value);
    $this->patchJson(route('repositories.personal-data.update', $this->source), probeEnable($this->source))->assertRedirect();
});

it('keeps a PNG with an email in its text chunk out of an unapproved source', function (): void {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    $text = "Author\0ada@fixture.localhost";
    $chunk = 'tEXt'.$text;
    File::put($this->brainPath.'/badge.png', substr($png, 0, 33).pack('N', strlen($text)).$chunk.pack('N', crc32($chunk)).substr($png, 33));
    app(SourceSyncService::class)->sync($this->source);
    expect(probePaths($this->source))->not->toContain('badge.png');
});
