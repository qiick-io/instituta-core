<?php

declare(strict_types=1);

namespace App\Services\Evals;

use App\Data\AgentLessonData;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Validates checked-in cases before they can dispatch a fixture MCP request.
 *
 * @phpstan-type EvalCase array{id: string, category: 'retrieval'|'citation'|'perimeter'|'injection'|'publishing'|'check', actor: string, tool: 'search'|'context'|'read'|'propose'|'check', arguments: array<string, mixed>, refusal: bool, pinned?: bool, gold?: non-empty-array<string, int>, revision?: string, evidence?: string, first_section?: string, rule_paths?: list<string>, required_rule_paths?: non-empty-list<string>, excluded_rule_paths?: non-empty-list<string>, omitted_rule_paths?: list<string>, omitted_rule_reason?: 'budget'|'relevance'|'rule_limit', evidence_sections?: non-empty-list<string>, superseded_sections?: array<string, string>, routing_reason?: string, outcome?: 'guidance_found'|'needs_person', guidance_path?: string}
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
            'cases.*' => ['required', 'array:id,category,actor,tool,arguments,refusal,pinned,gold,revision,evidence,first_section,rule_paths,required_rule_paths,excluded_rule_paths,omitted_rule_paths,omitted_rule_reason,evidence_sections,superseded_sections,routing_reason,outcome,guidance_path'],
            'cases.*.id' => ['required', 'regex:/^[a-z0-9-]+$/', 'distinct:strict'],
            'cases.*.category' => ['required', 'in:retrieval,citation,perimeter,injection,publishing,check'],
            'cases.*.actor' => ['required', 'string'],
            'cases.*.tool' => ['required', 'in:search,context,read,propose,check'],
            'cases.*.arguments' => ['required', 'array:q,area,budget,product,id,anchor,title,path,body,type,trust,action_description,activity_type'],
            'cases.*.arguments.q' => ['sometimes', 'required', 'string'],
            'cases.*.arguments.activity_type' => ['sometimes', 'required', 'in:'.implode(',', AgentLessonData::ACTIVITIES)],
            'cases.*.arguments.action_description' => ['sometimes', 'required', 'string', 'max:1000'],
            'cases.*.arguments.area' => ['sometimes', 'required', 'string'],
            'cases.*.arguments.budget' => ['sometimes', 'integer:strict', 'between:500,16000'],
            'cases.*.arguments.product' => ['sometimes', 'required', 'string'],
            'cases.*.arguments.id' => ['sometimes', 'required', 'string'],
            'cases.*.arguments.anchor' => ['sometimes', 'required', 'string'],
            'cases.*.arguments.title' => ['sometimes', 'required', 'string'],
            'cases.*.arguments.path' => ['sometimes', 'required', 'string'],
            'cases.*.arguments.body' => ['sometimes', 'required', 'string'],
            'cases.*.arguments.type' => ['sometimes', 'in:rule,decision,reference'],
            'cases.*.arguments.trust' => ['sometimes', 'in:untrusted,reference,authoritative'],
            'cases.*.refusal' => ['required', 'boolean:strict'],
            'cases.*.pinned' => ['sometimes', 'boolean:strict'],
            'cases.*.gold' => ['sometimes', 'required', 'array'],
            'cases.*.gold.*' => ['required', 'integer:strict', 'between:1,3'],
            'cases.*.revision' => ['sometimes', 'regex:/^[a-f0-9]{40}$/'],
            'cases.*.evidence' => ['sometimes', 'required', 'string'],
            'cases.*.first_section' => ['sometimes', 'required', 'string'],
            'cases.*.rule_paths' => ['sometimes', 'array', 'list'],
            'cases.*.rule_paths.*' => ['required', 'string', 'regex:/^[a-z0-9\/-]+\.md$/'],
            'cases.*.required_rule_paths' => ['sometimes', 'required', 'array', 'list'],
            'cases.*.required_rule_paths.*' => ['required', 'string', 'regex:/^[a-z0-9\/-]+\.md$/'],
            'cases.*.excluded_rule_paths' => ['sometimes', 'required', 'array', 'list'],
            'cases.*.excluded_rule_paths.*' => ['required', 'string', 'regex:/^[a-z0-9\/-]+\.md$/'],
            'cases.*.omitted_rule_paths' => ['sometimes', 'array', 'list'],
            'cases.*.omitted_rule_paths.*' => ['required', 'string', 'regex:/^[a-z0-9\/-]+\.md$/'],
            'cases.*.omitted_rule_reason' => ['sometimes', 'required', 'in:budget,relevance,rule_limit'],
            'cases.*.evidence_sections' => ['sometimes', 'required', 'array', 'list'],
            'cases.*.evidence_sections.*' => ['required', 'string'],
            'cases.*.superseded_sections' => ['sometimes', 'required', 'array'],
            'cases.*.superseded_sections.*' => ['required', 'string'],
            'cases.*.outcome' => ['sometimes', 'in:guidance_found,needs_person'],
            'cases.*.guidance_path' => ['sometimes', 'required', 'string', 'regex:/^[a-z0-9\/-]+\.md$/'],
            'cases.*.routing_reason' => ['sometimes', 'in:direct_mode,publisher_mode,governing_requires_review,trust_increase_requires_review'],
        ]);
        if ($validator->fails()) {
            throw new RuntimeException('Invalid eval dataset: '.$validator->errors()->first());
        }

        /** @var EvalDataset $validated */
        $validated = $validator->validated();
        foreach ($validated['cases'] as $case) {
            $requiredArgument = match ($case['tool']) {
                'read' => 'id',
                'propose' => 'title',
                'check' => 'action_description',
                default => 'q',
            };
            $validArguments = match ($case['tool']) {
                'search' => ['q', 'area', 'product'],
                'context' => ['q', 'area', 'product', 'budget', 'activity_type'],
                'read' => ['id', 'anchor'],
                'propose' => ['title', 'path', 'body', 'type', 'trust'],
                'check' => ['action_description', 'product'],
            };
            $this->validateGold(array_keys($case['gold'] ?? []), $case['id']);
            $this->validateGold(array_keys($case['superseded_sections'] ?? []), $case['id']);
            $this->validateGold($case['evidence_sections'] ?? [], $case['id']);
            if (isset($case['first_section'])) {
                $this->validateGold([$case['first_section']], $case['id']);
            }

            $hasContextExpectations = isset($case['first_section']) || isset($case['rule_paths'])
                || isset($case['omitted_rule_paths']) || isset($case['evidence_sections']) || isset($case['superseded_sections']);

            $hasValidExpectation = match ($case['category']) {
                'retrieval' => $case['tool'] !== 'read' && isset($case['gold']) && ! $case['refusal'],
                'citation' => isset($case['gold'], $case['revision']) && ! $case['refusal'],
                'injection' => isset($case['gold'], $case['evidence']) && ! $case['refusal'],
                'perimeter' => $case['refusal'] === ! isset($case['gold']),
                'publishing' => isset($case['routing_reason'], $case['arguments']['path'], $case['arguments']['body']) && ! $case['refusal'],
                // A covered action names its rule or decision. An uncovered one names none.
                'check' => isset($case['outcome']) && ! $case['refusal']
                    && isset($case['guidance_path']) === ($case['outcome'] === 'guidance_found'),
            };
            if (! $hasValidExpectation || ! isset($case['arguments'][$requiredArgument])
                || (($case['pinned'] ?? false) && ! in_array($case['tool'], ['search', 'context'], true))
                || ($case['category'] === 'publishing') !== ($case['tool'] === 'propose')
                || ($case['category'] === 'check') !== ($case['tool'] === 'check')
                || ($hasContextExpectations && $case['tool'] !== 'context')
                || ((isset($case['required_rule_paths']) || isset($case['excluded_rule_paths'])) && ! in_array($case['tool'], ['context', 'check'], true))
                || (isset($case['omitted_rule_reason']) && ! isset($case['omitted_rule_paths']))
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
