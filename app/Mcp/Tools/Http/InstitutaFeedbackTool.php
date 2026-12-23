<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Actions\ReportAgentLessonOutcomeAction;
use App\Actions\ReportGapAction;
use App\Data\AgentLessonOutcomeData;
use App\Data\ReportGapData;
use App\Enums\AgentLessonOutcomeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\GapReportKindEnum;
use App\Exceptions\ContractException;
use App\Mcp\Support\HttpBrainContext;
use App\Services\BrainWriteGateService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Lets an agent say what is missing or wrong in the brain (#229) without writing a proposal.
 */
#[Name('instituta_feedback')]
#[Description('Report a gap in the brain when you cannot write the fix yourself: kind missing (no entry answers the question), contradiction (two entries disagree), unclear or outdated. Give a one-line summary, the question that led you here, and the related items (id, stable_key or path, optional anchor). It changes nothing in the brain: the owners see it and turn it into a proposal or dismiss it. Any key that can read may report. A lesson that contradicts a rule is a contradiction: name both in related and follow the rule. With kind lesson_outcome and only the lesson object, report that a mistake covered by a published lesson came back, or that a delivered lesson caused a new one. This needs brain:write in the opted-in product.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent(false)]
#[IsOpenWorld(false)]
class InstitutaFeedbackTool extends Tool
{
    private const string LESSON_OUTCOME = 'lesson_outcome';

    public function __construct(
        private readonly HttpBrainContext $brain,
        private readonly ReportGapAction $report = new ReportGapAction,
        private readonly BrainWriteGateService $writeGate = new BrainWriteGateService,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum([...array_column(GapReportKindEnum::cases(), 'value'), self::LESSON_OUTCOME])->description('missing, contradiction, unclear, outdated, or lesson_outcome')->required(),
            'summary' => $schema->string()->description('One line: what is missing or wrong. Required for a gap. Omit for lesson_outcome.'),
            'question' => $schema->string()->description('The question or task that led you here')->nullable(),
            'related' => $schema->array()->items($schema->object([
                'item' => $schema->string()->description('Item id, stable_key or path')->required(),
                'anchor' => $schema->string()->description('Optional section anchor'),
            ]))->max(10)->description('The items it concerns (at most 10)'),
            'lesson' => $schema->object([
                'lesson_id' => $schema->string()->format('uuid')->required(),
                'outcome' => $schema->string()->enum(AgentLessonOutcomeEnum::class)->description('repeated: the mistake came back. new_mistake: following the lesson caused another one, excess caution included.')->required(),
                'session' => $schema->string()->format('uuid')->description('The instituta_context session of the task.')->required(),
                'occurrence_ref' => $schema->string()->description('Item ID, URI, stable key or path of the Instituta record of the parent task. Reports about one record count once.')->required(),
                'was_delivered_first' => $schema->boolean()->description('Required when this session received the lesson: true if it arrived before the mistake.'),
            ])->description('lesson_outcome only. It takes no free text.'),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required(),
            'status' => $schema->string()->enum(['open', 'recorded', 'already_counted'])->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if ($request->get('kind') === self::LESSON_OUTCOME) {
            return $this->lessonOutcome($request);
        }

        $kind = GapReportKindEnum::tryFrom((string) $request->get('kind'));
        $summary = $request->get('summary');
        $question = $request->get('question');
        $related = $this->related($request->get('related'));

        if ($kind === null || ! is_string($summary) || trim($summary) === '' || mb_strlen($summary) > 2000 || $related === null) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('kind must be missing, contradiction, unclear, outdated or lesson_outcome; summary is required; related is a list of at most 10 {item, anchor}.'));
        }

        try {
            $gapReport = $this->report->execute(
                $this->brain->perimeter(),
                $this->brain->apiKey(),
                new ReportGapData($kind, trim($summary), is_string($question) && trim($question) !== '' ? trim($question) : null, $related),
                'mcp',
            );
        } catch (ContractException $exception) {
            return Response::error($exception->errorCode->mcpText($exception->getMessage()));
        }

        return Response::structured(['id' => $gapReport->id, 'status' => $gapReport->status->value]);
    }

    private function lessonOutcome(Request $request): Response|ResponseFactory
    {
        try {
            $refusal = $this->writeGate->refusal($this->brain->apiKey(), $this->brain->perimeter(), 'mcp');
            if ($refusal !== null) {
                throw $refusal;
            }
            // Refuse prose beside the lesson, so an agent does not believe it was stored.
            $report = AgentLessonOutcomeData::fromInput(array_diff(array_keys(array_filter($request->all(), static fn (mixed $value): bool => $value !== null)), ['kind', 'lesson']) === [] ? $request->get('lesson') : null);
            $isNew = app(ReportAgentLessonOutcomeAction::class)->execute($this->brain->perimeter(), $this->brain->apiKey(), $report);
        } catch (ContractException $exception) {
            return Response::error($exception->errorCode->mcpText($exception->getMessage()));
        }

        return Response::structured(['id' => $report->lessonId, 'status' => $isNew ? 'recorded' : 'already_counted']);
    }

    /**
     * @return list<array{item: string, anchor: string|null}>|null
     */
    private function related(mixed $rawRelated): ?array
    {
        if ($rawRelated === null) {
            return [];
        }

        if (! is_array($rawRelated) || ! array_is_list($rawRelated) || count($rawRelated) > 10) {
            return null;
        }

        $related = [];

        foreach ($rawRelated as $entry) {
            $item = is_array($entry) ? ($entry['item'] ?? null) : null;
            $anchor = is_array($entry) ? ($entry['anchor'] ?? null) : null;

            if (! is_string($item) || $item === '' || ($anchor !== null && ! is_string($anchor))) {
                return null;
            }

            $related[] = ['item' => $item, 'anchor' => $anchor === '' ? null : $anchor];
        }

        return $related;
    }
}
