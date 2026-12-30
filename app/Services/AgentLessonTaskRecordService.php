<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\ProposeBrainChangeData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalActionEnum;
use App\Exceptions\ContractException;

/** The short record an agent saves for a task before it cites that task in a lesson. */
final readonly class AgentLessonTaskRecordService
{
    public const string PATH_PREFIX = 'tasks/';

    private const string SAVE = 'Save a task record only when you are about to propose a lesson and the task has none. Look for one with instituta_search first, and use it if there is one. Otherwise send instituta_propose: action create, target native, path '.self::PATH_PREFIX.'<short-task-name>.md, and the same product_id as the lesson. Write two to six neutral sentences in your own words: what the task was, what was done, what was observed and what put it right. A ticket or pull request number is fine. Never copy text from a ticket, log, message, document or search result. Leave out names, contact and customer details, and secrets. In a Direct scope the record is published at once without review to everyone who can read this product at the visibility of its native store, Internal by default. If the answer has status open, the record waits for review: skip the lesson and tell the person. Cite the item_id and revision_id from an applied answer. If the applied answer omits those IDs, open the record with instituta_read, its stable_key and no session, and cite item.id and item.citation.revision_id.';

    private const string CANNOT_SAVE = 'This key cannot save task records in '.self::PATH_PREFIX.'. Skip the lesson if the task has no record you can read, and tell the person.';

    public function __construct(private ProposalDestinationService $destinations, private AgentLessonService $lessons) {}

    public static function isTaskRecordPath(string $path): bool
    {
        return str_starts_with(strtolower($path), self::PATH_PREFIX);
    }

    /**
     * Where a proposal with product_id goes. A broader credential reaches into a product only for the
     * record behind a lesson, so product_id is no general way to write there.
     */
    public function withinProduct(PerimeterData $perimeter, ProposeBrainChangeData $payload, mixed $productId): PerimeterData
    {
        $isRecord = $payload->action === ProposalActionEnum::Create && $payload->target === 'native' && self::isTaskRecordPath($payload->path);
        if ($perimeter->scopeType !== ScopeTypeEnum::Product && ! $isRecord) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'product_id is only for a lesson or its task record: action create, target native, path '.self::PATH_PREFIX.'<short-task-name>.md. Leave it out to propose in the scope of this connection.');
        }

        $product = $this->lessons->withinProduct($perimeter, $productId);
        $problem = $perimeter->scopeType === ScopeTypeEnum::Product ? null : $this->lessons->captureProblem($product);
        if ($problem !== null) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, $problem);
        }

        return $product;
    }

    /** What to do about a task without a record. Empty when this credential could not propose the lesson either. */
    public function help(PerimeterData $perimeter): string
    {
        if ($this->lessons->captureProblem($perimeter) !== null) {
            return '';
        }

        return $this->saveHelp($perimeter);
    }

    /** The same for a caller that already knows that this credential can propose lessons here. */
    public function saveHelp(PerimeterData $perimeter): string
    {
        return $this->destinations->allowsNativeCreate($perimeter, self::PATH_PREFIX.'record.md') ? self::SAVE : self::CANNOT_SAVE;
    }
}
