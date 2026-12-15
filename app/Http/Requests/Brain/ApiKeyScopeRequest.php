<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Principal;
use App\Models\User;
use App\Services\BrainRequestScopeService;
use App\Services\SessionPerimeterService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Issuance and previews resolve the explicit scope against the signed-in person's grants. */
class ApiKeyScopeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'scope_type' => ['required', Rule::enum(ScopeTypeEnum::class)],
            'scope_id' => ['bail', 'required', 'uuid', function (string $attribute, mixed $value, Closure $fail): void {
                if ($this->selectedPerimeter() === null) {
                    $fail(__('You cannot create API keys in this scope. Choose a scope you own.'));
                }
            }],
        ];
    }

    public function personPrincipal(): ?Principal
    {
        $user = $this->user();

        return $user instanceof User ? app(SessionPerimeterService::class)->personPrincipal($user) : null;
    }

    public function requireSelectedPerimeter(): PerimeterData
    {
        return $this->selectedPerimeter() ?? throw ValidationException::withMessages([
            'scope_id' => __('You cannot create API keys in this scope. Choose a scope you own.'),
        ]);
    }

    protected function selectedPerimeter(): ?PerimeterData
    {
        return once(function (): ?PerimeterData {
            $type = $this->input('scope_type');
            $id = $this->input('scope_id');
            $scopeType = is_string($type) ? ScopeTypeEnum::tryFrom($type) : null;

            if ($scopeType === null || ! is_string($id) || ! Str::isUuid($id)) {
                return null;
            }

            $principal = $this->personPrincipal();
            $perimeter = $principal === null ? null : app(BrainRequestScopeService::class)->forScope($principal, $scopeType, $id);

            return $perimeter?->role === RoleEnum::Owner ? $perimeter : null;
        });
    }
}
