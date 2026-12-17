<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Brain\Enums\TrustLevelEnum;
use App\Data\SourceTrustConfirmationData;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\Source;
use App\Models\User;
use App\Services\SessionPerimeterService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Validates session-only source trust changes before the action checks the locked ceiling. */
final class UpdateSourceTrustRequest extends FormRequest
{
    public function authorize(SessionPerimeterService $sessions): bool
    {
        $source = $this->route('source');
        $perimeter = $sessions->optionalPerimeter($this);

        return $source instanceof Source && $perimeter !== null
            && Gate::allows('manageTrust', [$source, $perimeter]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'trust_level' => ['required', Rule::enum(TrustLevelEnum::class)],
            'trust_configuration' => ['required', 'string', 'size:64'],
            'confirmed' => ['sometimes', 'boolean'],
            'source_name_confirmation' => ['nullable', 'string', 'max:255'],
            'policy_request_id' => ['nullable', 'uuid'],
        ];
    }

    public function trustLevel(): TrustLevelEnum
    {
        return TrustLevelEnum::from((string) $this->validated('trust_level'));
    }

    public function confirmation(): SourceTrustConfirmationData
    {
        $actor = $this->user();
        abort_unless($actor instanceof User, 403);

        return new SourceTrustConfirmationData(
            actor: $actor,
            fingerprint: (string) $this->validated('trust_configuration'),
            isConfirmed: $this->boolean('confirmed'),
            hasConfirmedIdentity: $this->attributes->get(RequireIdentityConfirmationMiddleware::APPROVED_ACTION) === $this->route()?->getName(),
            sourceName: $this->validated('source_name_confirmation'),
            policyRequestId: $this->validated('policy_request_id'),
        );
    }
}
