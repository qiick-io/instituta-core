<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\StatsPeriodData;
use App\Enums\BrainActivityMeasureEnum;
use Illuminate\Foundation\Http\FormRequest;

/** Filters of the Value and Activity tabs. An unknown period or measure falls back to the default. */
final class BrainStatsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'period' => ['nullable', 'integer'],
            'product' => ['nullable', 'uuid'],
            'measure' => ['nullable', 'string', 'max:16'],
        ];
    }

    public function period(): StatsPeriodData
    {
        $length = $this->integer('period');

        return new StatsPeriodData(in_array($length, StatsPeriodData::LENGTHS, true) ? $length : StatsPeriodData::DEFAULT_LENGTH);
    }

    public function productId(): ?string
    {
        return $this->filled('product') ? $this->string('product')->lower()->toString() : null;
    }

    public function measure(): BrainActivityMeasureEnum
    {
        return BrainActivityMeasureEnum::tryFrom($this->string('measure')->toString()) ?? BrainActivityMeasureEnum::Served;
    }
}
