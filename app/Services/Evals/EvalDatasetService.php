<?php

declare(strict_types=1);

namespace App\Services\Evals;

use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Validates checked-in cases before they can dispatch a fixture MCP request.
 *
 * @phpstan-type EvalCase array{id: string, category: 'retrieval'|'citation'|'perimeter'|'injection', actor: string, tool: 'search'|'context'|'read', arguments: array<string, mixed>, refusal: bool, pinned?: bool, gold?: non-empty-array<string, int>, revision?: string, evidence?: string, first_section?: string, rule_paths?: list<string>, omitted_rule_paths?: list<string>, superseded_sections?: array<string, string>}
 * @phpstan-type EvalDataset array{version: string, date: string, cases: non-empty-list<EvalCase>}
 */
final class EvalDatasetService
{
    /** @return EvalDataset */
    public function load(string $path): array
    {
        $dataset = Yaml::parseFile($path);
        $validator = Validator::make(is_array($dataset) ? $dataset : [], [
            'version' => ['required', 'regex:/^v[1-9][0-9]*$/'],
            'date' => ['required', 'date_format:Y-m-d'],
            'cases' => ['required', 'array', 'list', 'min:1'],
            'cases.*' => ['required', 'array:id,category,actor,tool,arguments,refusal,pinned,gold,revision,evidence,first_section,rule_paths,omitted_rule_paths,superseded_sections'],
            'cases.*.id' => ['required', 'regex:/^[a-z0-9-]+$/', 'distinct:strict'],
            'cases.*.category' => ['required', 'in:retrieval,citation,perimeter,injection'],
            'cases.*.actor' => ['required', 'string'],
            'cases.*.tool' => ['required', 'in:search,context,read'],
            'cases.*.arguments' => ['required', 'array:q,area,budget,product,id,anchor'],
            'cases.*.arguments.q' => ['sometimes', 'required', 'string'],
            'cases.*.arguments.area' => ['sometimes', 'required', 'string'],
            'cases.*.arguments.budget' => ['sometimes', 'integer:strict', 'between:500,16000'],
            'cases.*.arguments.product' => ['sometimes', 'required', 'string'],
            'cases.*.arguments.id' => ['sometimes', 'required', 'string'],
            'cases.*.arguments.anchor' => ['sometimes', 'required', 'string'],
            'cases.*.refusal' => ['required', 'boolean:strict'],
            'cases.*.pinned' => ['sometimes', 'boolean:strict'],
            'cases.*.gold' => ['sometimes', 'required', 'array'],
            'cases.*.gold.*' => ['required', 'integer:strict', 'between:1,3'],
            'cases.*.revision' => ['sometimes', 'regex:/^[a-f0-9]{40}$/'],
            'cases.*.evidence' => ['sometimes', 'required', 'string'],
            'cases.*.first_section' => ['sometimes', 'required', 'string'],
            'cases.*.rule_paths' => ['sometimes', 'array', 'list'],
            'cases.*.rule_paths.*' => ['required', 'string', 'regex:/^[a-z0-9\/-]+\.md$/'],
            'cases.*.omitted_rule_paths' => ['sometimes', 'array', 'list'],
            'cases.*.omitted_rule_paths.*' => ['required', 'string', 'regex:/^[a-z0-9\/-]+\.md$/'],
            'cases.*.superseded_sections' => ['sometimes', 'required', 'array'],
            'cases.*.superseded_sections.*' => ['required', 'string'],
        ]);
        if ($validator->fails()) {
            throw new RuntimeException('Invalid eval dataset: '.$validator->errors()->first());
        }

        /** @var EvalDataset $validated */
        $validated = $validator->validated();
        foreach ($validated['cases'] as $case) {
            $requiredArgument = $case['tool'] === 'read' ? 'id' : 'q';
            $validArguments = match ($case['tool']) {
                'search' => ['q', 'area', 'product'],
                'context' => ['q', 'area', 'product', 'budget'],
                'read' => ['id', 'anchor'],
            };
            $this->validateGold(array_keys($case['gold'] ?? []), $case['id']);
            $this->validateGold(array_keys($case['superseded_sections'] ?? []), $case['id']);
            if (isset($case['first_section'])) {
                $this->validateGold([$case['first_section']], $case['id']);
            }

            $hasContextExpectations = isset($case['first_section']) || isset($case['rule_paths'])
                || isset($case['omitted_rule_paths']) || isset($case['superseded_sections']);

            $hasValidExpectation = match ($case['category']) {
                'retrieval' => $case['tool'] !== 'read' && isset($case['gold']) && ! $case['refusal'],
                'citation' => isset($case['gold'], $case['revision']) && ! $case['refusal'],
                'injection' => isset($case['gold'], $case['evidence']) && ! $case['refusal'],
                'perimeter' => $case['refusal'] === ! isset($case['gold']),
            };
            if (! $hasValidExpectation || ! isset($case['arguments'][$requiredArgument])
                || (($case['pinned'] ?? false) && $case['tool'] === 'read')
                || ($hasContextExpectations && $case['tool'] !== 'context')
                || array_diff(array_keys($case['arguments']), $validArguments) !== []) {
                throw new RuntimeException('Incomplete eval case or incompatible arguments in '.$case['id'].'.');
            }
        }

        return $validated;
    }

    /**
     * The validator checks grade values. The map keys must also name precise sections.
     *
     * @param  list<int|string>  $references
     */
    private function validateGold(array $references, string $case): void
    {
        foreach ($references as $reference) {
            if (! is_string($reference) || ! preg_match('/^[a-z0-9\/-]+\.md#[a-z0-9\/-]+$/', $reference)) {
                throw new RuntimeException('Gold must use path.md#anchor in '.$case.'.');
            }
        }
    }
}
