<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Data\InitialSourcePolicyData;
use App\Models\Source;
use App\Models\User;
use App\Services\SessionPerimeterService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Enforces the same permissions and confirmations used when editing existing source policy. */
final class OnboardSourceRequest extends StoreSourceRequest
{
    public function authorize(): bool
    {
        $perimeter = app(SessionPerimeterService::class)->optionalPerimeter($this);

        return parent::authorize() && $perimeter !== null
            && (! $this->isRaisingTrust() || Gate::allows('manageTrustInPerimeter', [Source::class, $perimeter]))
            && (! $this->boolean('allows_personal_data') || Gate::allows('managePersonalDataInPerimeter', [Source::class, $perimeter]));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'return_to' => ['nullable', Rule::in(['explorer', 'graph', 'dashboard'])],
            'access_receipt' => ['required', 'string', 'max:8192'],
            'scope_type' => ['required', Rule::enum(ScopeTypeEnum::class)],
            'scope_id' => ['required', 'uuid'],
            'trust_level' => ['required', Rule::enum(TrustLevelEnum::class)],
            'allows_personal_data' => ['required', 'boolean'],
            'source_name_confirmation' => ['nullable', 'required_if:trust_level,authoritative', 'string', 'max:255'],
            'password' => $this->isRaisingTrust() || $this->boolean('allows_personal_data')
                ? ['bail', 'required', 'string', 'max:1024', 'current_password:web']
                : ['prohibited'],
        ];
    }

    public function policy(): InitialSourcePolicyData
    {
        $actor = $this->user();
        abort_unless($actor instanceof User, 403);

        return new InitialSourcePolicyData(
            $actor,
            TrustLevelEnum::from((string) $this->validated('trust_level')),
            $this->boolean('allows_personal_data'),
            $this->filled('password'),
            $this->validated('source_name_confirmation'),
        );
    }

    private function isRaisingTrust(): bool
    {
        return in_array($this->input('trust_level'), [TrustLevelEnum::Reference->value, TrustLevelEnum::Authoritative->value], true);
    }
}
