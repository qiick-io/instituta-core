<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/** Accepts action context and the response to a short-lived first-party challenge. */
final class McpOAuthStepUpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        if ($this->routeIs('mcp-oauth.step-up.verify')) {
            return [
                'attempt' => ['required', 'string', 'size:64'],
                'password' => ['nullable', 'string', 'max:1024'],
                'code' => ['nullable', 'string', 'regex:/^\d{6}$/D'],
                'assertion' => ['nullable', 'array:id,rawId,type,response,clientExtensionResults,authenticatorAttachment'],
            ];
        }

        return [
            'purpose' => ['required', 'in:mcp-oauth.approve,mcp-oauth.admin-revoke,sessions.admin-revoke'],
            'target' => ['required', 'string', 'max:200'],
            'method' => ['nullable', 'in:passkey,password_and_totp'],
            'can_use_passkey' => ['sometimes', 'boolean'],
        ];
    }
}
