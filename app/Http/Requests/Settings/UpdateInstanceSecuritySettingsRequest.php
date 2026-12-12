<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Services\DenylistGuardService;
use App\Services\SettingsRepositoryService;
use App\Traits\AuthorizesInstanceSettingsTrait;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates Settings → Authentication & security: the opt-in password breach check,
 * rate limit, lockout, required two-factor authentication and the never-ingest denylist.
 */
final class UpdateInstanceSecuritySettingsRequest extends FormRequest
{
    use AuthorizesInstanceSettingsTrait;

    /** Upper bound on the typed denylist so one request cannot store an unbounded setting. */
    private const int INGEST_DENYLIST_MAX_LENGTH = 10000;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'login_max_attempts' => ['required', 'integer', 'between:1,100'],
            'login_lockout_threshold' => ['required', 'integer', 'between:1,100'],
            'login_lockout_minutes' => ['required', 'integer', 'between:1,1440'],
            'two_factor_required' => ['required', 'boolean'],
            'password_reject_compromised' => ['required', 'boolean'],
            SettingsRepositoryService::INGEST_DENYLIST => ['nullable', 'string', 'max:'.self::INGEST_DENYLIST_MAX_LENGTH],
        ];
    }

    /**
     * @return array{login_max_attempts: int, login_lockout_threshold: int, login_lockout_minutes: int, two_factor_required: bool, password_reject_compromised: bool, ingest_denylist: list<string>}
     */
    public function settings(): array
    {
        return [
            'login_max_attempts' => $this->integer('login_max_attempts'),
            'login_lockout_threshold' => $this->integer('login_lockout_threshold'),
            'login_lockout_minutes' => $this->integer('login_lockout_minutes'),
            'two_factor_required' => $this->boolean('two_factor_required'),
            'password_reject_compromised' => $this->boolean('password_reject_compromised'),
            SettingsRepositoryService::INGEST_DENYLIST => DenylistGuardService::parseTokens($this->string(SettingsRepositoryService::INGEST_DENYLIST)->value()),
        ];
    }
}
