<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Brain\Data\RejectedOptionData;
use App\Brain\Enums\RuleSeverityEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Data\ProposeBrainChangeData;
use App\Enums\ProposalActionEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Trust-boundary validation for opening a brain write proposal over REST.
 */
class ProposeBrainChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', Rule::enum(ProposalActionEnum::class)],
            'stable_key' => ['required_unless:action,create', 'nullable', 'string', 'max:255'],
            'title' => ['required', 'string', 'max:255'],
            'path' => ['required', 'string', 'max:512'],
            'area' => ['nullable', 'string', 'max:64'],
            'body' => ['nullable', 'string'],
            'source_id' => ['nullable', 'string', 'uuid', 'prohibits:target'],
            'target' => ['nullable', 'string', Rule::in(['native']), 'prohibited_unless:action,create'],
            'base_revision_id' => ['nullable', 'string', 'uuid'],
            'restore_revision_id' => ['nullable', 'string', 'uuid', 'required_if:action,restore', 'prohibited_unless:action,restore'],
            'base_content_hash' => ['nullable', 'string', 'size:64'],
            'section_anchor' => ['nullable', 'string', 'max:255'],
            'base_section_hash' => ['nullable', 'string', 'size:64'],
            'type' => ['nullable', 'string', 'prohibited_unless:action,create', Rule::in(['rule', 'decision', 'reference'])],
            'trust' => ['nullable', 'string', 'prohibited_unless:action,create', Rule::enum(TrustLevelEnum::class)],
            'severity' => ['nullable', 'string', 'prohibited_unless:type,rule', Rule::enum(RuleSeverityEnum::class)],
            'summary' => ['sometimes', 'filled', 'string', 'prohibited_unless:action,create', 'prohibited_unless:type,rule,decision', 'max:'.ProposeBrainChangeData::MAX_SUMMARY_CHARACTERS],
            'rejected_options' => ['nullable', 'array', 'list', 'max:'.RejectedOptionData::MAX_OPTIONS, 'prohibited_unless:action,create,update'],
            'frontmatter' => ['nullable', 'array'],
        ];
    }
}
