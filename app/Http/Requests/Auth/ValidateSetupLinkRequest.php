<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Services\SetupTokenService;
use Illuminate\Foundation\Http\FormRequest;

/** Verifies the URL fragment via a CSRF-protected POST before the browser shows the form. */
class ValidateSetupLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(SetupTokenService::class)->isValid($this->input('setup_token'));
    }
}
