<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Ai\Agents\ProposalExplainer;
use App\Brain\Data\PerimeterData;
use App\Enums\ProposalStatusEnum;
use App\Models\User;
use App\Services\AgentLessonService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\ProposalQueryService;
use App\Services\ProposalSummaryService;
use App\Services\ProposalTextScanService;

/**
 * Explains one open proposal with the configured provider, on request (#784). The text is not
 * stored and changes neither the risk nor what a person confirms.
 *
 * @side-effect Calls the AI provider; logs an `ai_prompt` (surface `explanation`) with its token usage.
 */
final readonly class ProposalExplanationService
{
    private const int MAX_TOKENS = 500;

    private const int MAX_DIFF_CHARACTERS = 20000;

    private const int MAX_ANSWER_CHARACTERS = 2000;

    public function __construct(
        private ProposalQueryService $proposals,
        private ProposalSummaryService $summaries,
        private ProposalTextScanService $scan,
        private AiActivityLoggerService $activity,
        private PerimeterScopeColumnsService $scopeColumns,
    ) {}

    /** Null when the person cannot read an open proposal with this ID, or it needs its own full review. */
    public function explain(User $user, PerimeterData $perimeter, string $proposalId): ?string
    {
        $proposal = $this->proposals->findInPerimeter($perimeter, $proposalId);
        $described = $proposal?->status !== ProposalStatusEnum::Open || AgentLessonService::isReservedPath($proposal->path) ? null
            : $this->summaries->withLines($perimeter, collect([$proposal]))[$proposal->id] ?? null;
        if ($described === null) {
            return null;
        }

        $changes = '';
        foreach ($described['files'] as $file) {
            $changes .= '### '.$file['path']."\n";
            foreach ($file['lines'] as $line) {
                $changes .= $line['type'] === 'same' ? '' : ($line['type'] === 'added' ? '+ ' : '- ').$line['text']."\n";
            }
        }
        $isCut = mb_strlen($changes) > self::MAX_DIFF_CHARACTERS;
        $documents = $described['summary']['documents'] ?: [[
            'path' => $described['summary']['path'],
            'fields' => $described['summary']['what_changes']['fields'],
        ]];
        $statements = [];
        foreach ($documents as $document) {
            foreach ($document['fields'] as $field) {
                if (in_array($field['field'], ['summary', 'summary_kept', 'summary_restored'], true)) {
                    $statements[] = ['path' => $document['path'], 'statement' => $field['value']];
                }
            }
        }

        $response = (new ProposalExplainer(self::MAX_TOKENS))->prompt(implode("\n\n", [
            'Answer in the language with the code '.app()->getLocale().'.',
            'Summary by the server: '.$described['summary']['sentence'],
            'Statements agents receive, as JSON: '.json_encode($statements, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'Changed lines, as JSON'.($isCut ? ' (cut, the change is longer)' : '').': '.json_encode(mb_substr($changes, 0, self::MAX_DIFF_CHARACTERS), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        ]));

        [$organisationId] = $this->scopeColumns->columnsFor($perimeter);
        $this->activity->prompt($user, $organisationId, null, [
            'surface' => AiDailyBudgetService::SURFACE_EXPLANATION,
            'usage' => $response->usage->toArray(),
        ]);

        return $this->scan->visible(trim($response->text), self::MAX_ANSWER_CHARACTERS);
    }
}
