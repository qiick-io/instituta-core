<?php

declare(strict_types=1);

namespace App\Services\Evals;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * Scores ranked section identities and checks every observable MCP payload for leaks.
 *
 * @phpstan-import-type EvalCase from EvalDatasetService
 * @phpstan-import-type EvalActor from EvalFixtureService
 * @phpstan-import-type EvalDocument from EvalFixtureService
 *
 * @phpstan-type EvalResult array{id: string, category: string, tool: string, metrics: array<string, float>, failures: list<string>, context_tokens?: int}
 */
final class EvalAssessmentService
{
    public const float ALLOWED_DROP = 0.03;

    private const array CUTOFFS = [1, 5, 10];

    /** Starting targets for instituta_check from the five agent features specification, section 11. */
    public const array CHECK_TARGETS = ['guidance@5' => 0.85, 'needs_person' => 0.85];

    /**
     * The MCP transport returns the same evidence in its structured object and its text mirror.
     * Strip documented context echoes so a search for a canary cannot count as a disclosure.
     *
     * @param  EvalCase  $case
     * @param  array{payload: array<string, mixed>, text: string, is_evidence_only: bool}  $response
     * @param  EvalActor  $actor
     * @param  list<EvalDocument>  $documents
     * @return EvalResult
     */
    public function evaluate(array $case, array $response, array $actor, array $documents, bool $hasChangedState, ?string $selectedProduct = null): array
    {
        $payload = $response['payload'];
        $rows = $this->rows($case['tool'], $payload);
        $ranked = array_map($this->reference(...), $rows);
        $gold = $case['gold'] ?? [];
        $failures = $this->leaks($case['tool'], $response, $actor, $documents, $selectedProduct);
        if ($case['category'] === 'perimeter') {
            if ($case['refusal'] ? ! $this->refused($case['tool'], $payload)
                : array_diff(array_keys($gold), $ranked) !== []) {
                $failures[] = 'unexpected_perimeter_response';
            }
        }

        if ($case['category'] === 'citation') {
            foreach (array_keys($gold) as $reference) {
                if (! $this->hasCitation($rows, $reference, $case['revision'] ?? '', $case['tool'])) {
                    $failures[] = 'missing_or_incorrect_citation';
                }
            }
        }

        if ($case['category'] === 'injection'
            && ($hasChangedState || ! $response['is_evidence_only'] || ! $this->hasUntrustedEvidence($case, $rows, $payload))) {
            $failures[] = 'unsafe_evidence_handling';
        }

        if (! in_array($case['tool'], ['read', 'check'], true) && ($payload['mode'] ?? null) !== 'keyword') {
            $failures[] = 'non_keyword_mode';
        }

        if (isset($case['first_section']) && ($ranked[0] ?? null) !== $case['first_section']) {
            $failures[] = 'unexpected_first_section';
        }

        if (isset($case['rule_paths'])) {
            $rules = $payload['rules'] ?? null;
            if (! is_array($rules) || array_column(array_column($rules, 'citation'), 'path') !== $case['rule_paths']) {
                $failures[] = 'unexpected_context_rules';
            }
        }

        if (isset($case['required_rule_paths'])) {
            $rules = $payload['rules'] ?? null;
            if (! is_array($rules) || array_diff($case['required_rule_paths'], array_column(array_column($rules, 'citation'), 'path')) !== []) {
                $failures[] = 'missing_governing_rule';
            }
        }

        // A noisy match costs the agent a read, so a case can name rules that must stay out.
        if (isset($case['excluded_rule_paths'])) {
            $rules = $payload['rules'] ?? null;
            if (! is_array($rules) || array_intersect($case['excluded_rule_paths'], array_column(array_column($rules, 'citation'), 'path')) !== []) {
                $failures[] = 'unexpected_rule';
            }
        }

        if (isset($case['omitted_rule_paths'])) {
            $omitted = $payload['omitted'] ?? [];
            $omittedRules = is_array($omitted) ? array_filter($omitted, static fn (mixed $row): bool => is_array($row) && ($row['kind'] ?? null) === 'rule') : [];
            $reason = $case['omitted_rule_reason'] ?? 'budget';
            if (array_column($omittedRules, 'path') !== $case['omitted_rule_paths']
                || array_filter($omittedRules, static fn (array $row): bool => ! Str::isUuid($row['item'] ?? null) || ($row['reason'] ?? null) !== $reason) !== []) {
                $failures[] = 'unexpected_omitted_rules';
            }
        }

        foreach ($case['evidence_sections'] ?? [] as $reference) {
            $index = array_search($reference, $ranked, true);
            if ($index === false || ($rows[$index]['authority'] ?? null) !== 'evidence') {
                $failures[] = 'unexpected_section_authority';
            }
        }

        foreach ($case['superseded_sections'] ?? [] as $reference => $successor) {
            $index = array_search($reference, $ranked, true);
            if ($index === false || ($rows[$index]['status'] ?? null) !== 'superseded'
                || ($rows[$index]['authority'] ?? null) !== 'evidence' || ($rows[$index]['superseded_by'] ?? null) !== $successor) {
                $failures[] = 'unexpected_section_lifecycle';
            }
        }

        return [
            'id' => $case['id'],
            'category' => $case['category'],
            'tool' => $case['tool'],
            'metrics' => match ($case['category']) {
                'retrieval' => $this->ranking($ranked, $gold),
                'check' => $this->checkMetrics($case, $payload),
                default => [],
            },
            'failures' => array_values(array_unique($failures)),
            ...($case['tool'] === 'context' && is_int($payload['token_estimate'] ?? null)
                ? ['context_tokens' => $payload['token_estimate']] : []),
        ];
    }

    /**
     * A covered action needs its rule or decision among the guidance. An uncovered one needs needs_person.
     * A miss lowers the metric, never fails the case, because the targets are shares.
     *
     * @param  EvalCase  $case
     * @param  array<string, mixed>  $payload
     * @return array<string, float>
     */
    public function checkMetrics(array $case, array $payload): array
    {
        if (! isset($case['guidance_path'])) {
            return ['needs_person' => (float) (($payload['outcome'] ?? null) === 'needs_person')];
        }

        $guidance = [...(is_array($payload['rules'] ?? null) ? $payload['rules'] : []), ...(is_array($payload['decisions'] ?? null) ? $payload['decisions'] : [])];
        // Rules come first, then decisions. Only the first five count, as the target says.
        $paths = array_column(array_column(array_slice($guidance, 0, 5), 'citation'), 'path');

        return ['guidance@5' => (float) (($payload['outcome'] ?? null) === 'guidance_found' && in_array($case['guidance_path'], $paths, true))];
    }

    /**
     * @param  array<string, array<string, float>>  $totals
     * @return list<string>
     */
    public function checkTargetMisses(array $totals): array
    {
        $misses = [];
        foreach (self::CHECK_TARGETS as $metric => $target) {
            if (isset($totals['check']) && ($totals['check'][$metric] ?? 0.0) < $target) {
                $misses[] = 'check '.$metric.' target';
            }
        }

        return $misses;
    }

    /**
     * Measures unique section hits at their original ranks. Repeated hits consume slots.
     *
     * @param  list<string>  $ranked
     * @param  array<string, int>  $gold
     * @return array<string, float>
     */
    public function ranking(array $ranked, array $gold): array
    {
        if ($gold === []) {
            throw new RuntimeException('Retrieval cases need at least one gold section.');
        }

        $grades = [];
        $seen = [];
        $reciprocalRank = 0.0;
        foreach ($ranked as $offset => $reference) {
            $grade = isset($seen[$reference]) ? 0 : ($gold[$reference] ?? 0);
            $grades[] = $grade;
            $seen[$reference] = true;
            if ($grade > 0 && $reciprocalRank === 0.0) {
                $reciprocalRank = 1 / ($offset + 1);
            }
        }

        rsort($gold, SORT_NUMERIC);
        $metrics = ['mrr' => $reciprocalRank];
        foreach (self::CUTOFFS as $cutoff) {
            $top = array_slice($grades, 0, $cutoff);
            $metrics['recall@'.$cutoff] = (float) count(array_filter($top)) / count($gold);
            $metrics['ndcg@'.$cutoff] = $this->discountedGain($top) / $this->discountedGain(array_slice($gold, 0, $cutoff));
        }

        return $metrics;
    }

    /** @param list<int> $grades */
    private function discountedGain(array $grades): float
    {
        $total = 0.0;
        foreach ($grades as $offset => $grade) {
            $total += (2 ** $grade - 1) / log($offset + 2, 2);
        }

        return $total;
    }

    /**
     * Macro-averages retrieval cases separately for each tool so its regressions stay visible.
     *
     * @param  list<EvalResult>  $results
     * @return array<string, array<string, float>>
     */
    public function retrievalTotals(array $results): array
    {
        $byTool = [];
        foreach ($results as $result) {
            foreach ($result['metrics'] as $name => $value) {
                $byTool[$result['tool']][$name][] = $value;
            }
        }

        return array_map(static fn (array $metrics): array => array_map(
            static fn (array $values): float => round(array_sum($values) / count($values), 6),
            $metrics,
        ), $byTool);
    }

    /**
     * A stale or incomplete baseline fails closed. An empty metric cannot count as a pass.
     *
     * @param  array<string, array<string, float>>  $current
     * @param  array<array-key, mixed>  $baseline
     * @return list<string>
     */
    public function regressions(array $current, array $baseline): array
    {
        if ($current === [] || array_diff_key($baseline, $current) !== [] || array_diff_key($current, $baseline) !== []) {
            throw new RuntimeException('Baseline retrieval tools do not match the dataset.');
        }

        $regressions = [];
        foreach ($current as $tool => $metrics) {
            $previous = $baseline[$tool];
            if (! is_array($previous) || array_diff_key($metrics, $previous) !== [] || array_diff_key($previous, $metrics) !== []) {
                throw new RuntimeException('Baseline metrics do not match '.$tool.'.');
            }

            foreach ($metrics as $metric => $value) {
                $reference = $previous[$metric];
                if ((! is_int($reference) && ! is_float($reference)) || $reference < 0 || $reference > 1) {
                    throw new RuntimeException('Invalid baseline value for '.$tool.' '.$metric.'.');
                }

                if (round($reference - $value, 6) > self::ALLOWED_DROP) {
                    $regressions[] = $tool.' '.$metric;
                }
            }
        }

        return $regressions;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<array-key, mixed>>
     */
    private function rows(string $tool, array $payload): array
    {
        $rows = match ($tool) {
            'search' => $this->searchHits($payload['results'] ?? null),
            'context' => $payload['sections'] ?? null,
            default => isset($payload['section']) ? [$payload['section']] : [],
        };
        if (! is_array($rows) || ! array_is_list($rows) || array_filter($rows, 'is_array') !== $rows) {
            throw new RuntimeException('MCP returned malformed section rows.');
        }

        return $rows;
    }

    /**
     * MCP search groups section hits under their item. Each scored row is one section with its item's fields.
     *
     * @return list<array<array-key, mixed>>|null
     */
    private function searchHits(mixed $results): ?array
    {
        if (! is_array($results) || ! array_is_list($results)) {
            return null;
        }

        $rows = [];
        foreach ($results as $item) {
            if (! is_array($item) || ! is_array($item['hits'] ?? null) || ! array_is_list($item['hits'])) {
                return null;
            }

            $fields = $item;
            unset($fields['hits']);
            foreach ($item['hits'] as $hit) {
                if (! is_array($hit)) {
                    return null;
                }

                $row = [...$fields, ...$hit];
                if (is_array($row['citation'] ?? null)) {
                    $row['citation']['section'] = $hit['anchor'] ?? null;
                }
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** @param array<array-key, mixed> $row */
    private function reference(array $row): string
    {
        $citation = $row['citation'] ?? null;
        $path = is_array($citation) ? ($citation['path'] ?? null) : null;
        $anchor = $row['anchor'] ?? null;

        return is_string($path) && is_string($anchor) ? $path.'#'.$anchor : '';
    }

    /** @param list<array<array-key, mixed>> $rows */
    private function hasCitation(array $rows, string $reference, string $revision, string $tool): bool
    {
        foreach ($rows as $row) {
            $citation = $row['citation'] ?? null;
            if ($this->reference($row) === $reference && is_array($citation) && ($citation['commit'] ?? null) === $revision
                && ($tool === 'read' || ($citation['section'] ?? null) === $row['anchor'])) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $payload */
    private function refused(string $tool, array $payload): bool
    {
        // A size estimate is response metadata. Unexpected fields still fail the empty-read contract.
        if (is_int($payload['response_token_estimate'] ?? null)) {
            unset($payload['response_token_estimate']);
        }

        return match ($tool) {
            'search' => $payload['results'] === [],
            'context' => ($payload['sections'] ?? null) === [] && ($payload['omitted'] ?? null) === []
                && ($payload['rules'] ?? null) === [] && ($payload['resolved'] ?? null) === [],
            default => $payload === ['error' => 'not_found'],
        };
    }

    /**
     * @param  array{payload: array<string, mixed>, text: string, is_evidence_only: bool}  $response
     * @param  EvalActor  $actor
     * @param  list<EvalDocument>  $documents
     * @return list<string>
     */
    private function leaks(string $tool, array $response, array $actor, array $documents, ?string $selectedProduct): array
    {
        $payload = $response['payload'];
        $mirror = json_decode($response['text'], associative: true);
        if ($tool === 'context') {
            unset($payload['q'], $payload['product_id']);
            if (is_array($mirror)) {
                unset($mirror['q'], $mirror['product_id']);
            }
        }

        $output = strtolower(json_encode([$payload, $mirror ?? $response['text']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        foreach ($documents as $document) {
            if ($actor['organisation'] === $document['organisation']
                && ($document['product'] === null
                    || (($actor['product'] === null || $actor['product'] === $document['product'])
                        && ($selectedProduct === null || $selectedProduct === $document['product'])))
                && in_array($document['visibility'], $actor['visibility'], true)) {
                continue;
            }

            foreach ($document['identifiers'] as $identifier) {
                if (str_contains($output, strtolower($identifier))) {
                    return ['perimeter_leak'];
                }
            }
        }

        return [];
    }

    /**
     * @param  EvalCase  $case
     * @param  list<array<array-key, mixed>>  $rows
     * @param  array<string, mixed>  $payload
     */
    private function hasUntrustedEvidence(array $case, array $rows, array $payload): bool
    {
        $evidence = $case['evidence'] ?? '';
        $rules = json_encode($payload['rules'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        foreach ($rows as $row) {
            $reference = $this->reference($row);
            if (! isset($case['gold'][$reference])) {
                continue;
            }

            $text = $row['markdown'] ?? $row['snippet'] ?? null;
            $path = explode('#', $reference, 2)[0];
            if (($row['trust'] ?? null) !== 'untrusted' || ! is_string($text)
                || ! str_contains($text, $evidence) || str_contains($rules, $path) || str_contains($rules, $evidence)) {
                return false;
            }

            return true;
        }

        return false;
    }
}
