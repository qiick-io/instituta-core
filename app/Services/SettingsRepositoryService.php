<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\ReindexNativeSectionAnchorsAction;
use App\Actions\ResetLegacySourceSharingAction;
use App\Enums\ThemePresetEnum;
use App\Models\Setting;
use App\Rules\BrandingImageRule;
use App\Services\WebPush\VapidKeyService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Validation\Rules\Password;
use Qiick\Access\Enums\PasswordPolicyEnum;
use Qiick\Access\Passwords\PasswordPolicyService;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\StaleSettingException;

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
 * Registered as scoped: a request or a queued job reads the values once, reloads them after a write and
 * never keeps them for the next one.
 */
final class SettingsRepositoryService implements SettingsSchemaContract
{
    public const string SCOPE_INSTANCE = 'instance';

    /** Empty string sentinel for instance scope (NOT NULL; see signaculum-core #205). */
    public const string SCOPE_ID_INSTANCE = '';

    public const string GROUP_APP = 'app';

    public const string OUTBOUND_ENCRYPTION_UPGRADED = 'outbound_encryption_upgraded';

    public const string MCP_OAUTH_ALLOWED = 'is_mcp_oauth_allowed';

    public const string MCP_CIMD_ALLOWED = 'is_mcp_cimd_allowed';

    /** The in-app assistant: off until an administrator turns it on, so no provider is called before. */
    public const string AI_ASSISTANT_ENABLED = 'is_ai_assistant_enabled';

    /** Notifications to registered phones. Nothing is sent until a person registers one. */
    public const string PUSH_ENABLED = 'is_push_enabled';

    public const string ACTIVITY_RETENTION_DAYS = 'activity_retention_days';

    /** Newest activity entries kept in each log, even past the maximum age. */
    public const string ACTIVITY_KEEP_LATEST = 'activity_keep_latest';

    /** Entry limit for the whole activity log, or null for none. */
    public const string ACTIVITY_MAX_ROWS = 'activity_max_rows';

    /** Never-ingest tokens (lowercased list), refused on source name, remote URL and path. */
    public const string INGEST_DENYLIST = 'ingest_denylist';

    /**
     * Always strong: NIST SP 800-63B-4 allows a shorter password only when every password
     * sign-in challenges a second factor, and here a user with a passkey but no TOTP signs in
     * with the password alone, so the package's medium and weak policies are not offered.
     */
    public const PasswordPolicyEnum PASSWORD_POLICY = PasswordPolicyEnum::Strong;

    public const array APPEARANCES = ['system', 'light', 'dark'];

    /**
     * Retired daily lesson draft limits, with the scopes and defaults they had. Nothing reads them. They stay
     * declared so settings:verify accepts their stored rows and a rollback to the previous release keeps the
     * values it still reads.
     * shortcut: declared until the release before the hourly lesson limits leaves the rollback window, then remove them with a cleanup migration.
     */
    public const array DEPRECATED_LESSON_DRAFT_LIMITS = [
        'agent_lesson_daily_draft_limit' => ['scopes' => ['organisation', 'company', 'product'], 'default' => 3],
        'agent_lesson_person_draft_limit' => ['scopes' => ['organisation'], 'default' => 10],
        'agent_lesson_organisation_draft_limit' => ['scopes' => ['organisation'], 'default' => 20],
    ];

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
            'login_max_attempts' => 5,
            'login_lockout_threshold' => 5,
            'login_lockout_minutes' => 15,
            // Off by default: when on, the package's breach check sends the first five characters
            // of the password's SHA-1 hash to Have I Been Pwned (k-anonymity range API).
            'password_reject_compromised' => false,
            'two_factor_required' => false,
            self::MCP_OAUTH_ALLOWED => true,
            self::MCP_CIMD_ALLOWED => true,
            self::AI_ASSISTANT_ENABLED => false,
            self::PUSH_ENABLED => true,
            // Empty by default: installs that must refuse named organisations add them in the UI.
            self::INGEST_DENYLIST => [],
            'activity_retention_days' => max(self::MIN_ACTIVITY_RETENTION_DAYS, (int) config('instituta.activity_retention.max_age_days')),
            self::ACTIVITY_KEEP_LATEST => (int) config('instituta.activity_retention.keep_latest'),
            self::ACTIVITY_MAX_ROWS => (int) config('instituta.activity_retention.max_rows'),
        ];
    }

    /** @return list<Definition> */
    public function definitions(): array
    {
        $definitions = [];

        foreach ($this->defaults() as $key => $default) {
            $definition = match (true) {
                is_bool($default) => Definition::bool($key),
                is_int($default) => Definition::int($key),
                is_array($default), $key === 'sidebar_modules' => Definition::json($key),
                default => Definition::string($key),
            };
            $definitions[] = $definition->default($default);
        }

        // The private setup row also stores a pending link. Keep the legacy closed marker.
        $definitions[] = Definition::json(SetupTokenService::SETTING_KEY)->in('setup')
            ->version(2, static fn (mixed $value): mixed => $value === true ? ['is_closed' => true] : $value);
        $definitions[] = Definition::bool(ResetLegacySourceSharingAction::MARKER_KEY)->in('upgrades');
        $definitions[] = Definition::bool(ReindexNativeSectionAnchorsAction::MARKER_KEY)->in('upgrades');
        $definitions[] = Definition::bool(self::OUTBOUND_ENCRYPTION_UPGRADED)->in('upgrades');
        // The public and private key together, so the two halves can never come from different pairs.
        $definitions[] = Definition::string(VapidKeyService::SETTING_KEY)->in(VapidKeyService::GROUP)->secret();
        // A product follows its client, and a client its organisation: AgentLessonSettingsService resolves that.
        foreach (AgentLessonSettingsService::keys() as $key) {
            $definitions[] = Definition::bool($key)->in(AgentLessonService::GROUP)->scopes('organisation', 'company', 'product')
                ->default(AgentLessonSettingsService::defaultValue($key));
        }
        foreach (AgentLessonSettingsService::ORGANISATION_KEYS as $key) {
            $definitions[] = Definition::int($key)->in(AgentLessonService::GROUP)->scopes('organisation')
                ->default(AgentLessonSettingsService::defaultValue($key));
        }
        foreach (self::DEPRECATED_LESSON_DRAFT_LIMITS as $key => $definition) {
            $definitions[] = Definition::int($key)->in(AgentLessonService::GROUP)->scopes(...$definition['scopes'])->default($definition['default']);
        }

        return $definitions;
    }

    /**
     * Every setting, stored values over defaults.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        if ($this->values !== null) {
            return $this->values;
        }

        return $this->values = $this->withDefaults($this->instanceAppQuery()->pluck('value', 'key')->all());
    }

    /** Reads the values again under lock, so a change can depend on them until its transaction ends. */
    public function reloadForUpdate(): void
    {
        $this->values = $this->withDefaults($this->instanceAppQuery()->useWritePdo()->lockForUpdate()->pluck('value', 'key')->all());
    }

    /**
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    private function withDefaults(array $stored): array
    {
        $values = array_merge($this->defaults(), $stored);

        // An instance that already chose a longer history must not lose it to the default entry limit.
        if (! array_key_exists(self::ACTIVITY_MAX_ROWS, $stored) && $values['activity_retention_days'] > self::MIN_ACTIVITY_RETENTION_DAYS) {
            $values[self::ACTIVITY_MAX_ROWS] = null;
        }

        return $values;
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
     * The revision of the instance settings, for a settings form. Read it before the values, so a change
     * in between makes the form stale instead of going unnoticed.
     */
    public function revision(): int
    {
        $this->values = null;

        return app(SettingsContract::class)->revision(self::GROUP_APP);
    }

    /**
     * Saves the given keys in one transaction, only at the expected revision when one is given.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws StaleSettingException when the settings are no longer at the expected revision
     */
    public function save(array $values, ?int $expectedRevision = null): void
    {
        $this->setMany($values, $expectedRevision);
    }

    /** Read the primary on every OAuth request so another replica's change takes effect immediately. */
    public function isMcpOAuthAllowed(): bool
    {
        return $this->isSwitchOn(self::MCP_OAUTH_ALLOWED);
    }

    /** Read from the primary: a running job keeps the values it read, and turning it off must stop the next call. */
    public function isAiAssistantEnabled(): bool
    {
        return $this->isSwitchOn(self::AI_ASSISTANT_ENABLED, false);
    }

    /** Read from the primary: turning it off must stop messages that are already queued. */
    public function isPushEnabled(): bool
    {
        return $this->isSwitchOn(self::PUSH_ENABLED);
    }

    /** CIMD decisions use the primary even if the request has loaded settings earlier. */
    public function isMcpCimdAllowed(): bool
    {
        return $this->isSwitchOn(self::MCP_CIMD_ALLOWED);
    }

    /** A boolean switch, read from the primary; a database error reads as off. */
    private function isSwitchOn(string $key, bool $isAllowedByDefault = true): bool
    {
        try {
            $setting = $this->instanceAppQuery()->useWritePdo()->where('key', $key)->first(['value']);
        } catch (QueryException) {
            return false;
        }

        return $setting === null ? $isAllowedByDefault : $setting->value === true;
    }

    /**
     * Never-ingest tokens, read from the primary on every call: a running sync keeps
     * the values it read, and a token an admin just added must stop the next sync.
     * A database error propagates, so ingest fails closed.
     *
     * @return list<string>
     */
    public function ingestDenylist(): array
    {
        $setting = $this->instanceAppQuery()->useWritePdo()->where('key', self::INGEST_DENYLIST)->first(['value']);
        $stored = $setting?->value;

        if (! is_array($stored)) {
            return [];
        }

        $tokens = [];

        foreach ($stored as $token) {
            if (is_string($token) && trim($token) !== '') {
                $tokens[] = mb_strtolower(trim($token));
            }
        }

        return $tokens;
    }

    /**
     * Saves the given keys in one transaction under the instance/app scope.
     *
     * @param  array<string, mixed>  $values
     */
    public function setMany(array $values, ?int $expectedRevision = null): void
    {
        app(SettingsContract::class)->set($values, expectedRevision: $expectedRevision);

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

            return $path === null || BrandingImageRule::contentTypeForPath($path) === null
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
     * Absolute HTTPS URL of a PNG or JPEG logo that mail clients can fetch without signing in.
     *
     * WebP and SVG stay in the UI. When no usable logo is stored, including after a settings
     * reset or when the file is missing, the shipped `apple-touch-icon.png` is used.
     */
    public function mailLogoUrl(): string
    {
        $path = $this->string(self::BRANDING_ASSETS['logo']);

        if (is_string($path)) {
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

            if (in_array($extension, ['png', 'jpg', 'jpeg'], true) && app(PrivateFileStorageService::class)->diskWithLegacyBranding($path)->exists($path)) {
                return $this->publicHttpsUrl(route('branding.show', [
                    'asset' => 'logo',
                    'v' => pathinfo($path, PATHINFO_FILENAME),
                ], false));
            }
        }

        return $this->publicHttpsUrl('/apple-touch-icon.png');
    }

    /**
     * Root a path in the configured public HTTPS origin. Mail clients fetch this URL
     * with no cookies, so the host must be APP_URL, never the current request host.
     */
    private function publicHttpsUrl(string $path): string
    {
        $origin = rtrim((string) config('app.url'), '/');

        if (str_starts_with($origin, 'http://')) {
            $origin = 'https://'.substr($origin, 7);
        } elseif (! str_starts_with($origin, 'https://')) {
            $origin = 'https://'.$origin;
        }

        return $origin.'/'.ltrim($path, '/');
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

    public function isPasswordRejectCompromised(): bool
    {
        return (bool) $this->all()['password_reject_compromised'];
    }

    /**
     * The fleet password rule with this instance's breach-check setting, used as
     * `Password::defaults()` wherever a password is set. The Application Name is a context word
     * because admins can change it at runtime.
     */
    public function passwordRule(): Password
    {
        return app(PasswordPolicyService::class)->rule(self::PASSWORD_POLICY, $this->isPasswordRejectCompromised(), false, [$this->appName()]);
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

    public const int MIN_ACTIVITY_RETENTION_DAYS = 365;

    /**
     * Days to keep general activity before the scheduled purge.
     */
    public function activityRetentionDays(): int
    {
        return $this->integer('activity_retention_days', self::MIN_ACTIVITY_RETENTION_DAYS, ActivityRetentionService::MAXIMUM_AGE_DAYS);
    }

    public function activityKeepLatest(): int
    {
        return $this->integer(self::ACTIVITY_KEEP_LATEST, 0, PHP_INT_MAX);
    }

    public function activityMaxRows(): ?int
    {
        return $this->all()[self::ACTIVITY_MAX_ROWS] === null ? null : $this->integer(self::ACTIVITY_MAX_ROWS, 1, PHP_INT_MAX);
    }

    /**
     * The activity policy as the settings form edits it.
     *
     * @return array{activity_retention_days: int, activity_keep_latest: int, activity_max_rows: int|null}
     */
    public function activityRetention(): array
    {
        return [
            'activity_retention_days' => $this->activityRetentionDays(),
            self::ACTIVITY_KEEP_LATEST => $this->activityKeepLatest(),
            self::ACTIVITY_MAX_ROWS => $this->activityMaxRows(),
        ];
    }

    /**
     * @return Builder<Setting>
     */
    private function instanceAppQuery(): Builder
    {
        return Setting::query()
            ->where('scope', self::SCOPE_INSTANCE)
            ->where('scope_id', self::SCOPE_ID_INSTANCE)
            ->whereNull('organisation_id')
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
