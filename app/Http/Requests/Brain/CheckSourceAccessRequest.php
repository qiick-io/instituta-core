<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Enums\SourceProviderEnum;
use App\Models\GitCredential;
use App\Models\Source;
use App\Services\SessionPerimeterService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Only an authorised source owner can probe a source or offer an organisation connection. */
final class CheckSourceAccessRequest extends FormRequest
{
    public function authorize(SessionPerimeterService $sessions): bool
    {
        return Gate::allows('create', [Source::class, $sessions->optionalPerimeter($this)])
            && ($this->input('provider') !== SourceProviderEnum::Local->value || Gate::allows('registerLocal', Source::class))
            && (! $this->filled('secret') || Gate::allows('create', GitCredential::class));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'provider' => ['required', Rule::enum(SourceProviderEnum::class)->only(SourceProviderEnum::SYNCABLE)],
            'remote_url' => ['nullable', 'required_unless:provider,local', 'string', 'max:2048'],
            'local_path' => ['nullable', 'required_if:provider,local', 'string', 'max:2048'],
            'secret' => ['nullable', 'prohibited_if:provider,local', 'string', 'min:8', 'max:2048'],
            'username' => ['nullable', 'string', 'max:255'],
            'expires_at' => ['nullable', 'date_format:Y-m-d', 'after:today'],
        ];
    }
}
