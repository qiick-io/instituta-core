<?php

declare(strict_types=1);

use App\Data\AgentLessonData;
use App\Http\Requests\Api\ProposeBrainChangeRequest;
use App\Http\Requests\Api\ReportGapRequest;
use App\Mcp\Servers\HttpBrainServer;
use App\Mcp\Tools\Http\InstitutaFeedbackTool;
use App\Mcp\Tools\Http\InstitutaIdentityTool;
use App\Mcp\Tools\Http\InstitutaProposeTool;
use Laravel\Mcp\Server\Tool;

dataset('http mcp tools', (new ReflectionClass(HttpBrainServer::class))->getDefaultProperties()['tools']);

/**
 * A client sends only what the published schema names, so an accepted argument that is missing there cannot be used.
 */
it('publishes every argument that the tool accepts', function (string $class): void {
    /** @var Tool $tool */
    $tool = app($class);
    $reflection = new ReflectionClass($class);
    $source = (string) file_get_contents((string) $reflection->getFileName());
    preg_match_all('/\$(?:request->get\(|input\[|arguments\[)\'([a-z_]+)\'/', $source, $matches);

    $accepted = [
        ...$matches[1],
        ...($reflection->hasMethod('argumentRules') ? array_keys($reflection->getMethod('argumentRules')->invoke($tool)) : []),
        ...match ($class) {
            InstitutaProposeTool::class => [
                ...array_keys((new ProposeBrainChangeRequest)->rules()),
                'kind', 'activity_type', 'outcome_kind', 'situation', 'what_happened', 'takeaway', 'scope.product_id', 'expires_at',
                'evidence.*.item_id', 'evidence.*.revision_id', 'evidence.*.anchor',
            ],
            InstitutaFeedbackTool::class => array_keys((new ReportGapRequest)->rules()),
            default => [],
        },
    ];
    $schema = json_decode((string) json_encode($tool->toArray()['inputSchema']), true);
    if ($class === InstitutaIdentityTool::class) {
        expect($accepted)->toBeEmpty()->and($schema['properties'] ?? [])->toBeEmpty();

        return;
    }

    expect($accepted)->not->toBeEmpty();
    $missing = array_filter(array_unique($accepted), static function (string $path) use ($schema): bool {
        foreach (explode('.', $path) as $step) {
            $schema = $step === '*' ? ($schema['items'] ?? null) : ($schema['properties'][$step] ?? null);
            if ($schema === null) {
                return true;
            }
        }

        return false;
    });

    expect(array_values($missing))->toBe([]);
})->with('http mcp tools');

it('checks every field that a lesson accepts', function (): void {
    try {
        AgentLessonData::fromInput(['unknown' => true]);
    } catch (Throwable $exception) {
        preg_match('/only these fields: (.+)\.$/', $exception->getMessage(), $matches);
    }

    $schema = app(InstitutaProposeTool::class)->toArray()['inputSchema'];
    $lessonFields = explode(', ', $matches[1] ?? 'none');
    $properties = json_decode((string) json_encode($schema['properties']), true);
    expect(array_diff($lessonFields, array_keys($properties)))->toBe([]);

    // A lesson refuses the fields that every other single proposal requires, so their descriptions say so.
    foreach (['action', 'path'] as $field) {
        expect($lessonFields)->not->toContain($field)->and($properties[$field]['description'])->toContain('Not for a lesson');
    }
    expect($lessonFields)->toContain('title')->and($properties['title']['description'])->toContain('Optional for a lesson');
});
