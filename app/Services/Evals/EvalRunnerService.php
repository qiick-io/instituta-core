<?php

declare(strict_types=1);

namespace App\Services\Evals;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Exercises committed fixtures through the production MCP transport and checks their safety.
 *
 * @phpstan-import-type EvalDataset from EvalDatasetService
 * @phpstan-import-type EvalFixture from EvalFixtureService
 * @phpstan-import-type EvalResult from EvalAssessmentService
 */
final readonly class EvalRunnerService
{
    public function __construct(private EvalMcpClientService $client, private EvalAssessmentService $assessment) {}

    /** Configure an isolated eval application before it loads fixture data. */
    public function prepare(): void
    {
        config([
            'ai.embeddings.enabled' => false,
            'ai.embeddings.lesson_recall_enabled' => false,
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'cache.default' => 'array',
            'instituta.mcp.enabled' => true,
            'mail.default' => 'array',
            'queue.default' => 'sync',
            'session.driver' => 'array',
        ]);
        Http::preventStrayRequests();
    }

    /**
     * @param  EvalDataset  $dataset
     * @param  EvalFixture  $fixture
     * @param  (Closure(string): void)|null  $warn
     * @return list<EvalResult>
     */
    public function run(array $dataset, array $fixture, ?Closure $warn = null): array
    {
        $results = [];
        $hasEvidenceInstructions = $this->client->hasEvidenceInstructions($fixture['actors']['guest']['key']);
        foreach ($dataset['cases'] as $case) {
            $actor = $fixture['actors'][$case['actor']] ?? throw new RuntimeException('Unknown actor in '.$case['id'].'.');
            if ($case['tool'] === 'propose') {
                $results[] = [
                    'id' => $case['id'],
                    'category' => $case['category'],
                    'tool' => $case['tool'],
                    'metrics' => [],
                    'failures' => $this->publishingFailures($actor['key'], $case['arguments'], $case['routing_reason'] ?? ''),
                ];

                continue;
            }

            $arguments = $case['arguments'];
            if (isset($arguments['product'])) {
                $product = $arguments['product'];
                $arguments['product_id'] = is_string($product) ? ($fixture['products'][$product] ?? null) : null;
                if ($arguments['product_id'] === null) {
                    throw new RuntimeException('Unknown product in '.$case['id'].'.');
                }

                unset($arguments['product']);
            }

            if ($case['tool'] === 'search') {
                $arguments['mode'] = 'keyword';
            }

            $state = $case['category'] === 'injection' ? $this->protectedState() : null;
            try {
                if ($case['pinned'] ?? false) {
                    $contextArguments = array_intersect_key($arguments, array_fill_keys(['q', 'area', 'product_id'], true));
                    $context = $this->client->call($actor['key'], 'context', $contextArguments);
                    $session = $context['payload']['session'] ?? null;
                    if (! is_string($session) || $session === '') {
                        throw new RuntimeException('MCP context did not mint a snapshot session.');
                    }

                    $arguments['session'] = $session;
                }

                $response = $this->client->call($actor['key'], $case['tool'], $arguments);
                $response['is_evidence_only'] = $response['is_evidence_only'] && $hasEvidenceInstructions;
                $results[] = $this->assessment->evaluate($case, $response, $actor, $fixture['documents'],
                    $state !== null && $state !== $this->protectedState(), $arguments['product_id'] ?? null);
            } catch (RuntimeException $exception) {
                $warn?->__invoke($case['id'].' '.$exception->getMessage());
                $results[] = [
                    'id' => $case['id'],
                    'category' => $case['category'],
                    'tool' => $case['tool'],
                    'metrics' => match ($case['category']) {
                        'retrieval' => $this->assessment->ranking([], $case['gold'] ?? []),
                        'check' => $this->assessment->checkMetrics($case, []),
                        default => [],
                    },
                    'failures' => ['mcp_contract_failure'],
                ];
            }
        }

        return $results;
    }

    /**
     * Verify the wire result and the durable effect of a credential's native create.
     *
     * @param  array<string, mixed>  $arguments
     * @return list<string>
     */
    private function publishingFailures(string $key, array $arguments, string $reason): array
    {
        $items = DB::table('items')->count();
        $revisions = DB::table('item_revisions')->count();
        try {
            $response = $this->client->call($key, 'propose', [...$arguments, 'action' => 'create', 'target' => 'native']);
        } catch (RuntimeException) {
            return ['mcp_contract_failure'];
        }

        $payload = $response['payload'];
        $isDirect = in_array($reason, ['direct_mode', 'publisher_mode'], true);
        $matchesPublicationState = $isDirect
            ? is_string($payload['revision_id'] ?? null) && DB::table('items')->count() === $items + 1
                && DB::table('item_revisions')->count() === $revisions + 1
            : ! array_key_exists('revision_id', $payload) && is_string($payload['review_url'] ?? null)
                && DB::table('items')->count() === $items && DB::table('item_revisions')->count() === $revisions
                && DB::table('proposals')->where('id', $payload['id'] ?? null)->where('status', 'open')->exists();

        return $response['is_evidence_only'] && $matchesPublicationState
            && ($payload['routing_reason'] ?? null) === $reason
            && ($payload['outcome'] ?? null) === ($isDirect ? 'applied_directly' : 'queued_for_review')
            && ($payload['status'] ?? null) === ($isDirect ? 'applied' : 'open')
            ? [] : ['unexpected_native_publication'];
    }

    /**
     * Reads may record usage and open a context session. Content, proposals and access must not change.
     */
    private function protectedState(): string
    {
        $data = [];
        foreach (['items', 'item_sections', 'sources', 'proposals', 'gap_reports', 'source_policy_requests', 'resource_grants', 'principals'] as $table) {
            $data[$table] = DB::table($table)->orderBy('id')->get()->all();
        }

        $data['credentials'] = DB::table('api_keys')->orderBy('id')->get(['id', 'organisation_id', 'scope_id', 'scope_type',
            'role', 'max_visibility', 'scopes', 'revoked_at', 'key_hash'])->all();

        return hash('sha256', serialize($data));
    }
}
