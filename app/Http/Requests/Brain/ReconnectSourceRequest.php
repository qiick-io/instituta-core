<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Models\Source;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SessionPerimeterService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Allows a replacement connection only for a managed source in the selected organisation. */
final class ReconnectSourceRequest extends FormRequest
{
    public function authorize(SessionPerimeterService $sessions, PerimeterScopeColumnsService $scopeColumns): bool
    {
        $source = $this->route('source');
        $perimeter = $sessions->optionalPerimeter($this);

        return $source instanceof Source && $source->remote_url !== null && $perimeter !== null
            && $scopeColumns->columnsFor($perimeter)[0] === $source->organisation_id
            && Gate::allows('update', $source);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'access_receipt' => ['required', 'string', 'max:8192'],
            'git_credential_id' => ['nullable', 'uuid'],
        ];
    }
}
