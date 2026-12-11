<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ThemePresetEnum;
use App\Models\Setting;
use App\Rules\CommonPasswordRule;
use App\Rules\PasswordByteLengthRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;

/**
 * Instance settings stored in the `settings` table, merged over defaults, with typed getters
 * for the code that uses them (login throttle, password rule, required 2FA,
 * UI language, appearance and branding colours).
 *
 * Storage is scoped (fleet / externa-core shape): every setting lives at scope=`instance`,
 * scope_id=`''` (empty string, never NULL — PostgreSQL/MySQL unique indexes treat NULLs as
 * distinct; signaculum-core #205), group=`app`. Public method signatures stay flat-keyed.
 *
 * Setting keys keep the externa-core / Excubia names (`project_color`, `project_logo`, …) so the
 * apps read the same way; in Instituta "project" means this instance.
 *
 * Registered as a singleton; values are read once per instance and reloaded after a write.
 */
final class SettingsRepositoryService
{
    public const string SCOPE_INSTANCE = 'instance';

    /** Empty string sentinel for instance scope (NOT NULL; see signaculum-core #205). */
    public const string SCOPE_ID_INSTANCE = '';

    public const string GROUP_APP = 'app';

    public const string MCP_OAUTH_ALLOWED = 'is_mcp_oauth_allowed';

    public const array PASSWORD_POLICIES = ['weak', 'medium', 'strong'];

    /**
     * Minimum length of each password policy, in characters (Unicode code points). The same
     * values as Excubia. `strong` is the NIST SP 800-63B-4 §3.1.1.2 minimum for a password used
     * as the only factor; the shorter ones are an explicit admin choice.
     *
     * @var array<string, int>
     */
    public const array PASSWORD_MIN_LENGTHS = ['weak' => 8, 'medium' => 12, 'strong' => 15];

    public const array APPEARANCES = ['system', 'light', 'dark'];

    /**
     * Uploaded branding files: the public asset name → the setting holding its path on the
     * local disk (`branding/`).
     *
     * @var array<string, string>
     */
    public const array BRANDING_ASSETS = [
        'logo' => 'project_logo',
        'logo-dark' => 'project_logo_dark',
        'favicon' => 'public_favicon',
    ];

    /**
     * Main sidebar modules in their default order: the single source for the sidebar settings
     * page, its validation and the shared nav filter. Locked modules are always enabled.
     *
     * @var list<array{id: string, locked: bool}>
     */
    public const SIDEBAR_MODULES = [
        ['id' => 'dashboard', 'locked' => true],
        ['id' => 'explorer', 'locked' => false],
        ['id' => 'graph', 'locked' => false],
        ['id' => 'review', 'locked' => false],
        ['id' => 'clients', 'locked' => false],
        ['id' => 'activity', 'locked' => false],
        ['id' => 'users', 'locked' => false],
        ['id' => 'groups', 'locked' => false],
        ['id' => 'settings', 'locked' => true],
    ];

    /** @var array<string, mixed>|null */
    private ?array $values = null;

    /**
     * Defaults for every key.
     *
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return [
            'app_name' => null,
            'description' => null,
            'report_bug_url' => null,
            'default_language' => $this->configLanguage(),
            'default_appearance' => 'system',
            'theme_preset' => ThemePresetEnum::default()->value,
            'project_color' => null,
            'project_color_dark' => null,
            'project_logo' => null,
            'project_logo_dark' => null,
            'public_favicon' => null,
            'sidebar_modules' => null,
            'email_templates' => [],
            'password_policy' => app()->isProduction() ? 'strong' : 'weak',
            'login_max_attempts' => 5,
            'login_lockout_threshold' => 5,
            'login_lockout_minutes' => 15,
            // Off by default: when on, Laravel's uncompromised() sends the first five characters
            // of the password's SHA-1 hash to Have I Been Pwned (k-anonymity range API).
            'password_reject_compromised' => false,
            'two_factor_required' => false,
            self::MCP_OAUTH_ALLOWED => true,
            'activity_retention_days' => (int) config('activitylog.clean_after_days', 365),
        ];
    }

    /**
     * Every setting, stored values over defaults.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->values ??= array_merge(
            $this->defaults(),
            $this->instanceAppQuery()->pluck('value', 'key')->all(),
        );
    }

    /**
     * Only the given keys, for one settings page.
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public function forEditOnly(array $keys): array
    {
        return array_intersect_key($this->all(), array_flip($keys));
    }

    /**
     * Saves the given keys in one transaction.
     *
     * @param  array<string, mixed>  $values
     */
    public function save(array $values): void
    {
        $this->setMany($values);
    }

    /** Read the primary on every OAuth request so another replica's change takes effect immediately. */
    public function isMcpOAuthAllowed(): bool
    {
        try {
            $setting = $this->instanceAppQuery()->useWritePdo()->where('key', self::MCP_OAUTH_ALLOWED)->first(['value']);
        } catch (QueryException) {
            return false;
        }

        return $setting === null || $setting->value === true;
    }

    /**
     * Saves the given keys in one transaction under the instance/app scope.
     *
     * @param  array<string, mixed>  $values
     */
    public function setMany(array $values): void
    {
        DB::transaction(function () use ($values): void {
            foreach ($values as $key => $value) {
                Setting::query()->updateOrCreate(
                    [
                        'scope' => self::SCOPE_INSTANCE,
                        'scope_id' => self::SCOPE_ID_INSTANCE,
                        'group' => self::GROUP_APP,
                        'key' => $key,
                    ],
                    ['value' => $value],
                );
            }
        });

        $this->values = null;
    }

    /**
     * The instance name shown in the UI and the browser title; `APP_NAME` until one is saved.
     */
    public function appName(): string
    {
        return $this->string('app_name') ?? (string) config('app.name');
    }

    public function reportBugUrl(): ?string
    {
        return $this->string('report_bug_url');
    }

    /**
     * Default UI locale for people without a personal or cookie choice.
     */
    public function defaultLanguage(): string
    {
        $language = $this->all()['default_language'];

        return is_string($language) && in_array($language, $this->availableLanguages(), true)
            ? $language
            : $this->configLanguage();
    }

    /**
     * Light/dark/system default for visitors without an `appearance` cookie.
     */
    public function defaultAppearance(): string
    {
        $appearance = $this->all()['default_appearance'];

        return is_string($appearance) && in_array($appearance, self::APPEARANCES, true) ? $appearance : 'system';
    }

    public function themePreset(): string
    {
        $preset = $this->all()['theme_preset'];

        return ThemePresetEnum::tryFromNullable(is_string($preset) ? $preset : null)->value;
    }

    /**
     * Custom brand colour (`#RRGGBB`) that overrides the preset primary, or null.
     */
    public function projectColor(): ?string
    {
        return $this->hexColor('project_color');
    }

    /**
     * Custom dark-mode brand colour, or null (the light one is used then).
     */
    public function projectColorDark(): ?string
    {
        return $this->hexColor('project_color_dark');
    }

    /**
     * Public URLs of the uploaded logo, dark logo and favicon (null when not uploaded).
     *
     * @return array{logoUrl: string|null, logoDarkUrl: string|null, faviconUrl: string|null}
     */
    public function brandingUrls(): array
    {
        $url = function (string $asset): ?string {
            $path = $this->string(self::BRANDING_ASSETS[$asset]);

            return $path === null
                ? null
                : route('branding.show', ['asset' => $asset, 'v' => pathinfo($path, PATHINFO_FILENAME)]);
        };

        return [
            'logoUrl' => $url('logo'),
            'logoDarkUrl' => $url('logo-dark'),
            'faviconUrl' => $url('favicon'),
        ];
    }

    /**
     * Instance-admin overrides for transactional email templates (see EmailTemplateService).
     *
     * @return array<string, mixed>
     */
    public function emailTemplates(): array
    {
        $templates = $this->all()['email_templates'] ?? [];

        return is_array($templates) ? $templates : [];
    }

    /**
     * @return list<string>
     */
    public function sidebarModuleIds(): array
    {
        return array_column(self::SIDEBAR_MODULES, 'id');
    }

    /**
     * Sidebar modules in the saved order with their visibility. Unknown stored ids are dropped,
     * locked modules are forced on, and modules missing from the stored list (new ones) are
     * inserted after their default neighbour.
     *
     * @return list<array{id: string, enabled: bool, locked: bool}>
     */
    public function sidebarModules(): array
    {
        $locked = array_column(self::SIDEBAR_MODULES, 'locked', 'id');
        $stored = $this->all()['sidebar_modules'];
        $modules = [];

        if (is_array($stored)) {
            foreach ($stored as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                $id = $entry['id'] ?? null;

                if (! is_string($id) || ! array_key_exists($id, $locked) || array_key_exists($id, $modules)) {
                    continue;
                }

                $modules[$id] = [
                    'id' => $id,
                    'enabled' => $locked[$id] || (bool) ($entry['enabled'] ?? true),
                    'locked' => $locked[$id],
                ];
            }
        }

        $previousId = null;

        foreach (self::SIDEBAR_MODULES as $default) {
            if (! array_key_exists($default['id'], $modules)) {
                $module = [
                    'id' => $default['id'],
                    'enabled' => true,
                    'locked' => $default['locked'],
                ];
                $position = $previousId === null ? 0 : (int) array_search($previousId, array_keys($modules), true) + 1;
                $modules = array_slice($modules, 0, $position, true)
                    + [$default['id'] => $module]
                    + array_slice($modules, $position, null, true);
            }

            $previousId = $default['id'];
        }

        return array_values($modules);
    }

    public function passwordPolicy(): string
    {
        $policy = $this->all()['password_policy'];

        return in_array($policy, self::PASSWORD_POLICIES, true) ? $policy : 'strong';
    }

    public function passwordMinLength(): int
    {
        return self::PASSWORD_MIN_LENGTHS[$this->passwordPolicy()];
    }

    public function isPasswordRejectCompromised(): bool
    {
        return (bool) $this->all()['password_reject_compromised'];
    }

    /**
     * The password rule of the saved policy, used as `Password::defaults()` wherever a password
     * is set. NIST SP 800-63B-4 §3.1.1.2: a minimum length, no composition rules, a blocklist
     * check, and a maximum above 64 characters (bcrypt's 72 bytes, see PasswordByteLengthRule).
     */
    public function passwordRule(): Password
    {
        $rule = Password::min($this->passwordMinLength())
            ->rules([new PasswordByteLengthRule, new CommonPasswordRule]);

        return $this->isPasswordRejectCompromised() ? $rule->uncompromised() : $rule;
    }

    /**
     * Login attempts per minute for one email and IP (Fortify `login` rate limiter).
     */
    public function loginMaxAttempts(): int
    {
        return $this->integer('login_max_attempts', 1, 100);
    }

    /**
     * Failed password logins before the account is locked (per user, not per IP).
     * Stored for parity with Signaculum; lockout enforcement is a later wiring.
     */
    public function loginLockoutThreshold(): int
    {
        return $this->integer('login_lockout_threshold', 1, 100);
    }

    /**
     * How long a lockout lasts after the failure threshold is reached.
     */
    public function loginLockoutMinutes(): int
    {
        return $this->integer('login_lockout_minutes', 1, 1440);
    }

    public function isTwoFactorRequired(): bool
    {
        return (bool) $this->all()['two_factor_required'];
    }

    /**
     * Days to keep activity log rows before `activitylog:clean` deletes them.
     */
    public function activityRetentionDays(): int
    {
        return $this->integer('activity_retention_days', 1, 3650);
    }

    /**
     * @return Builder<Setting>
     */
    private function instanceAppQuery(): Builder
    {
        return Setting::query()
            ->where('scope', self::SCOPE_INSTANCE)
            ->where('scope_id', self::SCOPE_ID_INSTANCE)
            ->where('group', self::GROUP_APP);
    }

    /**
     * @return list<string>
     */
    private function availableLanguages(): array
    {
        return array_keys((array) config('i18n.available_locales', ['en' => 'English']));
    }

    private function configLanguage(): string
    {
        $locale = (string) config('app.locale', 'en');

        return in_array($locale, $this->availableLanguages(), true) ? $locale : 'en';
    }

    private function hexColor(string $key): ?string
    {
        $value = $this->string($key);

        return $value !== null && preg_match('/^#[0-9A-Fa-f]{6}$/', $value) === 1 ? $value : null;
    }

    private function string(string $key): ?string
    {
        $value = $this->all()[$key];

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function integer(string $key, int $min, int $max): int
    {
        $value = $this->all()[$key];

        return max($min, min($max, is_numeric($value) ? (int) $value : (int) $this->defaults()[$key]));
    }
}
