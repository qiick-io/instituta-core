<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\Setting;

/**
 * Shared authorization for settings forms that require instance super-admin authority.
 */
trait AuthorizesInstanceSettingsTrait
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('update', Setting::class);
    }
}
