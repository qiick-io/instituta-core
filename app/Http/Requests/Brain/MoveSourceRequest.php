<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Source;
use App\Services\SessionPerimeterService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** A move changes who can use the entire source, so reconfirm the human session. */
final class MoveSourceRequest extends FormRequest
{
    public function authorize(SessionPerimeterService $sessions): bool
    {
        $source = $this->route('source');
        $perimeter = $sessions->optionalPerimeter($this);

        return $source instanceof Source && $perimeter !== null && Gate::allows('move', [$source, $perimeter]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'scope_type' => ['required', Rule::enum(ScopeTypeEnum::class)->only([ScopeTypeEnum::Company, ScopeTypeEnum::Product])],
            'scope_id' => ['required', 'uuid'],
            'from_scope_id' => ['required', 'uuid'],
            'confirmed' => ['required', 'accepted'],
            'keep_sharing' => ['sometimes', 'boolean'],
            'password' => ['bail', 'required', 'string', 'max:1024', 'current_password:web'],
        ];
    }
}
