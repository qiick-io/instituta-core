<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Enums\AgentLessonSignalEnum;
use App\Models\Product;
use App\Services\AgentLessonDraftIntakeService;
use App\Services\AgentLessonService;
use Illuminate\Foundation\Http\FormRequest;

/** Validates the complete set of lesson switches of one product. */
final class UpdateAgentLessonSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $product = $this->route('product');

        return $product instanceof Product && $this->user('web')?->can('manageAgentLessons', $product) === true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'is_capture_enabled' => ['required', 'boolean'],
            'is_recall_enabled' => ['required', 'boolean'],
            'signals' => ['required', 'array:'.implode(',', array_column(AgentLessonSignalEnum::cases(), 'value'))],
            ...array_fill_keys(
                array_map(static fn (AgentLessonSignalEnum $signal): string => 'signals.'.$signal->value, AgentLessonSignalEnum::cases()),
                ['required', 'boolean'],
            ),
            'daily_draft_limit' => ['required', 'integer', 'between:1,'.AgentLessonDraftIntakeService::MAX_DAILY_PER_ORGANISATION],
        ];
    }

    /** @return array<string, bool|int> Values by setting key. */
    public function settings(): array
    {
        $settings = [
            AgentLessonService::CAPTURE_ENABLED => $this->boolean('is_capture_enabled'),
            AgentLessonService::RECALL_ENABLED => $this->boolean('is_recall_enabled'),
            AgentLessonService::DAILY_DRAFT_LIMIT => $this->integer('daily_draft_limit'),
        ];
        foreach (AgentLessonSignalEnum::cases() as $signal) {
            $settings[$signal->settingKey()] = $this->boolean('signals.'.$signal->value);
        }

        return $settings;
    }
}
