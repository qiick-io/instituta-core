<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\AgentLessonSignalEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use Normalizer;
use SensitiveParameter;

/** The source of a lesson draft and the task it came from. The task reference is never kept in clear. */
final readonly class AgentLessonSignalData
{
    public const int MAX_REFERENCE_CHARACTERS = 200;

    private function __construct(public AgentLessonSignalEnum $signal, public string $occurrenceHash) {}

    public static function fromInput(string $productId, mixed $signal, #[SensitiveParameter] mixed $reference): self
    {
        $source = is_string($signal) ? AgentLessonSignalEnum::tryFrom($signal) : null;
        $normalised = is_string($reference) ? Normalizer::normalize($reference, Normalizer::FORM_KC) : false;
        $normalised = $normalised === false ? '' : trim(mb_strtolower($normalised));
        if ($source === null || $normalised === '' || mb_strlen($normalised) > self::MAX_REFERENCE_CHARACTERS) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Send signal and occurrence_ref together: a supported signal and the ID of the parent task in up to 200 characters.');
        }

        // The product is part of the hash, so one client's reference cannot be matched in another product.
        return new self($source, hash_hmac('sha256', json_encode(['lesson_occurrence', $productId, $normalised], JSON_THROW_ON_ERROR), (string) config('app.key')));
    }
}
