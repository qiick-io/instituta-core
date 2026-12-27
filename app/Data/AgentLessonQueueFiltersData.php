<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\AgentLessonSignalEnum;

/** Shared agent and browser filters, applied before a review page is selected. */
final readonly class AgentLessonQueueFiltersData
{
    public const int MAX_AGE_DAYS = 3650;

    public function __construct(
        public ?string $productId,
        public ?string $activityType,
        public ?string $signal,
        public ?int $maxAgeDays,
        public string $search = '',
    ) {}

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'product_id' => ['nullable', 'uuid'],
            'activity_type' => ['nullable', 'in:'.implode(',', AgentLessonData::ACTIVITIES)],
            'signal' => ['nullable', 'in:'.implode(',', array_column(AgentLessonSignalEnum::cases(), 'value'))],
            'max_age_days' => ['nullable', 'integer', 'between:1,'.self::MAX_AGE_DAYS],
        ];
    }

    /** @param array{product_id?: string|null, activity_type?: string|null, signal?: string|null, max_age_days?: string|int|null, search?: string|null} $input */
    public static function fromInput(array $input): self
    {
        return new self(
            isset($input['product_id']) ? strtolower($input['product_id']) : null,
            $input['activity_type'] ?? null,
            $input['signal'] ?? null,
            isset($input['max_age_days']) ? (int) $input['max_age_days'] : null,
            trim(mb_substr($input['search'] ?? '', 0, 200)),
        );
    }

    /** @return array{product_id: string|null, activity_type: string|null, signal: string|null, max_age_days: int|null, search: string} */
    public function values(): array
    {
        return [
            'product_id' => $this->productId, 'activity_type' => $this->activityType,
            'signal' => $this->signal, 'max_age_days' => $this->maxAgeDays, 'search' => $this->search,
        ];
    }
}
