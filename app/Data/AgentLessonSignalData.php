<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\AgentLessonSignalEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use Illuminate\Support\Str;

/** The declared source of a lesson draft and the caller's reference to its task record. */
final readonly class AgentLessonSignalData
{
    private const int MAX_REFERENCE_CHARACTERS = 1000;

    private function __construct(public AgentLessonSignalEnum $signal, public string $taskReference, public ?string $session) {}

    public static function fromInput(mixed $signal, mixed $reference, mixed $session = null): self
    {
        $source = is_string($signal) ? AgentLessonSignalEnum::tryFrom($signal) : null;
        $task = self::taskReference($reference);
        if ($source === null || $task === null || ($session !== null && (! is_string($session) || ! Str::isUuid($session)))) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Send signal and occurrence_ref together: a supported signal and the item ID, URI, stable key or path of the task record. session is the optional context session of that task.');
        }

        return new self($source, $task, $session === null ? null : strtolower($session));
    }

    public static function taskReference(mixed $reference): ?string
    {
        return ! is_string($reference) || trim($reference) === '' || ! mb_check_encoding($reference, 'UTF-8')
            || str_contains($reference, "\0") || mb_strlen($reference) > self::MAX_REFERENCE_CHARACTERS ? null : trim($reference);
    }
}
