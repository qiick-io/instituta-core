<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\CreateApiKeyAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\BrainRequestScopeService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Pages, tools and commands check a location outside a transaction, which RefreshDatabase would hide. */
final class LocationCheckTransactionTest extends TestCase
{
    use DatabaseMigrations;

    #[Test]
    public function it_gives_a_reader_the_answer_a_writer_gets(): void
    {
        $organisation = Organisation::factory()->create();
        $company = Company::factory()->for($organisation)->create();
        $product = Product::factory()->for($company)->create();
        $grants = [
            ['role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted],
            ['role' => RoleEnum::Member, 'max_visibility' => VisibilityEnum::Internal, 'areas' => ['rules']],
            ['role' => RoleEnum::Guest, 'max_visibility' => VisibilityEnum::Public, 'path_prefixes' => ['docs']],
        ];
        $scopes = [
            [ScopeTypeEnum::Organisation, $organisation->id], [ScopeTypeEnum::Company, $company->id], [ScopeTypeEnum::Product, $product->id],
        ];
        $answers = [];

        foreach ($scopes as [$scopeType, $scopeId]) {
            foreach ($grants as $grant) {
                $principal = Principal::factory()->for($organisation)->create();
                createBrainGrant(['principal_id' => $principal->id, 'scope_type' => $scopeType, 'scope_id' => $scopeId, ...$grant]);
                $perimeter = app(BrainRequestScopeService::class)->forScope($principal, $scopeType, $scopeId);
                $this->assertInstanceOf(PerimeterData::class, $perimeter);
                $answers = [...$answers, ...app(BrainPerimeterActorResolverService::class)
                    ->forRecipient($principal->user()->sole(), fn (): array => $this->comparedAnswers($perimeter))];
            }
        }

        // Both answers occur, so the comparison is not empty.
        $this->assertContains(true, $answers);
        $this->assertContains(false, $answers);
    }

    #[Test]
    public function it_answers_usage_over_mcp_within_the_limit_of_the_key(): void
    {
        config(['instituta.mcp.enabled' => true]);
        $organisation = Organisation::factory()->create();
        $principal = Principal::factory()->for($organisation)->create();
        createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $organisation->id, 'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted]);
        foreach (['public' => 1, 'internal' => 10, 'restricted' => 100] as $level => $calls) {
            DB::table('brain_call_days')->insert([
                'day' => now('UTC')->toDateString(), 'bucket' => md5($level), 'organisation_id' => $organisation->id, 'operation' => 'search',
                'client_type' => 'claude', 'top_visibility' => $level, 'calls' => $calls, 'tasks' => 0, 'governing_calls' => 0,
                'evidence_calls' => $calls, 'empty_calls' => 0, 'relevance_measured_calls' => 0, 'low_relevance_calls' => 0,
            ]);
        }

        foreach ([['public', 1], ['internal', 11], ['restricted', 111]] as [$level, $expected]) {
            /** @var array{plain: string, key: ApiKey} $created */
            $created = app(CreateApiKeyAction::class)->execute(
                principal: $principal, name: $level, scopeType: ScopeTypeEnum::Organisation, scopeId: $organisation->id,
                role: RoleEnum::Owner, maxVisibility: VisibilityEnum::from($level),
            );
            $this->assertSame(0, DB::transactionLevel());
            $this->postJson('/mcp', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'instituta_stats', 'arguments' => ['view' => 'usage']],
            ], ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$created['plain']])
                ->assertOk()->assertJsonPath('result.isError', false)
                ->assertJsonPath('result.structuredContent.metrics.1.key', 'search_calls')
                ->assertJsonPath('result.structuredContent.metrics.1.value', $expected);
        }
    }

    /** @return list<bool> */
    private function comparedAnswers(PerimeterData $perimeter): array
    {
        $access = app(BrainPerimeterQueryService::class);
        $answers = [];
        $readableLevels = [];

        foreach ([BrainResourceRegistryService::READ, BrainResourceRegistryService::WRITE, BrainResourceRegistryService::REVIEW, BrainResourceRegistryService::EXPORT] as $action) {
            foreach ([[null, ''], ['rules', 'rules/coding.md'], ['notes', 'docs/start.md']] as [$area, $path]) {
                foreach (VisibilityEnum::cases() as $visibility) {
                    $check = static fn (): bool => $access->allowsLocation($perimeter, $action, $area, $path, $visibility);
                    $this->assertSame(0, DB::transactionLevel());
                    $answer = $check();
                    $this->assertSame(DB::transaction($check), $answer, implode(' ', [$perimeter->scopeType->value, $perimeter->role->value, $action, $path, $visibility->value]));
                    $answers[] = $answer;
                    if ($answer && $action === BrainResourceRegistryService::READ && $area === null) {
                        $readableLevels[] = $visibility;
                    }
                }
            }
        }

        $this->assertSame($readableLevels, $access->readableVisibilityLevels($perimeter));

        return $answers;
    }
}
