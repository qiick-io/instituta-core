<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Data\SourcePersonalDataConfirmationData;
use App\Models\Source;
use App\Models\User;
use App\Services\SessionPerimeterService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Verifies the session and requests a fresh password for every enable operation. */
final class UpdateSourcePersonalDataRequest extends FormRequest
{
    public function authorize(SessionPerimeterService $sessions): bool
    {
        $source = $this->route('source');
        $perimeter = $sessions->optionalPerimeter($this);

        return $source instanceof Source && $perimeter !== null
            && Gate::allows('managePersonalData', [$source, $perimeter]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $isEnabling = $this->boolean('allows_personal_data');

        return [
            'allows_personal_data' => ['required', 'boolean'],
            'personal_data_configuration' => ['required', 'string', 'size:64'],
            'confirmed' => $isEnabling ? ['required', 'accepted'] : ['prohibited'],
            'password' => $isEnabling ? ['bail', 'required', 'string', 'max:1024', 'current_password:web'] : ['prohibited'],
            'policy_request_id' => ['nullable', 'uuid'],
        ];
    }

    public function confirmation(): SourcePersonalDataConfirmationData
    {
        $actor = $this->user();
        abort_unless($actor instanceof User, 403);

        return new SourcePersonalDataConfirmationData(
            actor: $actor,
            allowsPersonalData: $this->boolean('allows_personal_data'),
            fingerprint: (string) $this->validated('personal_data_configuration'),
            policyRequestId: $this->validated('policy_request_id'),
        );
    }
}
