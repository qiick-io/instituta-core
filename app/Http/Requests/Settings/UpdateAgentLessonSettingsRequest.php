<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Enums\AgentLessonSignalEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Services\AgentLessonService;
use App\Services\AgentLessonSettingsService;
use Illuminate\Foundation\Http\FormRequest;

/** Validates the complete set of lesson switches of a product, or of the defaults of a client or organisation. */
final class UpdateAgentLessonSettingsRequest extends FormRequest
{
    private Organisation|Company|Product|null $scope = null;

    public function authorize(): bool
    {
        return $this->user('web')?->can('manageAgentLessons', $this->scope()) === true;
    }

    public function scope(): Organisation|Company|Product
    {
        return $this->scope ??= app(AgentLessonSettingsService::class)->scopeInOwnOrganisation($this->user('web'), (string) $this->route('scopeId')) ?? abort(404);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            // Nothing is above the organisation, and nothing is below a product.
            'is_inheriting' => ['required', 'boolean', ...($this->scope() instanceof Organisation ? ['declined'] : [])],
            'should_apply_below' => ['sometimes', 'boolean', ...($this->scope() instanceof Product ? ['declined'] : [])],
            'is_capture_enabled' => ['required', 'boolean'],
            'is_recall_enabled' => ['required', 'boolean'],
            'signals' => ['required', 'array:'.implode(',', array_column(AgentLessonSignalEnum::cases(), 'value'))],
            ...array_fill_keys(
                array_map(static fn (AgentLessonSignalEnum $signal): string => 'signals.'.$signal->value, AgentLessonSignalEnum::cases()),
                ['required', 'boolean'],
            ),
            'daily_draft_limit' => ['required', 'integer', 'between:1,'.AgentLessonService::MAX_DAILY_DRAFT_LIMIT],
            // Absent leaves them as they are.
            'person_draft_limit' => $this->scope() instanceof Organisation ? ['sometimes', 'required', 'integer', 'between:1,'.AgentLessonService::MAX_PERSON_DRAFT_LIMIT] : ['prohibited'],
            'organisation_draft_limit' => $this->scope() instanceof Organisation ? ['sometimes', 'required', 'integer', 'between:1,'.AgentLessonService::MAX_ORGANISATION_DRAFT_LIMIT] : ['prohibited'],
            'open_draft_limit' => $this->scope() instanceof Organisation ? ['sometimes', 'required', 'integer', 'between:1,'.AgentLessonService::MAX_OPEN_DRAFT_LIMIT] : ['prohibited'],
        ];
    }

    /** @return array<string, bool|int|null> Values by setting key. Null follows the scope above. */
    public function settings(): array
    {
        if ($this->boolean('is_inheriting')) {
            return array_fill_keys(AgentLessonSettingsService::keys(), null);
        }

        $settings = [
            AgentLessonService::CAPTURE_ENABLED => $this->boolean('is_capture_enabled'),
            AgentLessonService::RECALL_ENABLED => $this->boolean('is_recall_enabled'),
            AgentLessonService::DAILY_DRAFT_LIMIT => $this->integer('daily_draft_limit'),
        ];
        foreach ([
            'person_draft_limit' => AgentLessonService::PERSON_DRAFT_LIMIT,
            'organisation_draft_limit' => AgentLessonService::ORGANISATION_DRAFT_LIMIT,
            'open_draft_limit' => AgentLessonService::OPEN_DRAFT_LIMIT,
        ] as $field => $key) {
            if ($this->has($field)) {
                $settings[$key] = $this->integer($field);
            }
        }
        foreach (AgentLessonSignalEnum::cases() as $signal) {
            $settings[$signal->settingKey()] = $this->boolean('signals.'.$signal->value);
        }

        return $settings;
    }
}
