<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\ScopeTypeEnum;
use App\Data\IdempotencyKeyData;
use App\Data\McpReviewActorData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ThemePresetEnum;
use App\Exceptions\ContractException;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Setting;
use App\Services\ActivityEventLoggerService;
use App\Services\ActivityRetentionService;
use App\Services\AgentLessonService;
use App\Services\AgentLessonSettingsService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Mcp\McpAdminWriteService;
use App\Services\Mcp\McpReviewAccessService;
use App\Services\SettingsRepositoryService;
use Closure;
use Illuminate\Support\Facades\Gate;

/**
 * Changes settings for an owner's agent (#796). Only the keys listed here can change, and activity log
 * retention can only grow: a person confirms a shorter one, because the next purge deletes entries for good.
 *
 * @phpstan-type SettingChange array{key: string, value: mixed, expected_value: mixed, product_id?: string|null, client_id?: string|null, organisation_id?: string|null, apply_below?: bool|int|string|null}
 * @phpstan-type RemovedOverride array{client_id: string|null, product_id: string|null, previous_value: mixed}
 * @phpstan-type SettingResult array{key: string, product_id: string|null, client_id: string|null, organisation_id: string|null, previous_value: mixed, was_inherited: bool, value: mixed, is_inherited: bool, removed_overrides: list<RemovedOverride>}
 */
final readonly class ApplyMcpSettingsChangeAction
{
    public const string TOOL = 'instituta_settings_update';

    private const array INSTANCE_KEYS = [...ActivityRetentionService::KEYS, 'default_language', 'default_appearance', 'theme_preset'];

    public function __construct(
        private McpAdminWriteService $writes,
        private McpReviewAccessService $people,
        private BrainPerimeterQueryService $perimeters,
        private EffectivePermissionResolverService $permissions,
        private SettingsRepositoryService $settings,
        private AgentLessonSettingsService $lessons,
        private UpdateAgentLessonSettingsAction $updateLessons,
        private ActivityEventLoggerService $activity,
    ) {}

    /**
     * Every key an agent can change. A new setting stays out until someone adds it here.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return [...self::INSTANCE_KEYS, ...AgentLessonSettingsService::keys(), ...AgentLessonSettingsService::ORGANISATION_KEYS];
    }

    /**
     * All changes apply together or none does.
     *
     * @param  non-empty-list<SettingChange>  $changes
     * @param  Closure(array{settings: list<SettingResult>}): void  $audit
     * @return array{settings: list<SettingResult>}
     *
     * @throws ContractException
     */
    public function execute(McpReviewActorData $actor, array $changes, ?IdempotencyKeyData $idempotency, Closure $audit): array
    {
        $this->assertAllowed($changes);

        return $this->writes->run(self::TOOL, $actor, $idempotency,
            fn (McpReviewActorData $current): array => [$this->apply($current, $changes, isReplay: false), null],
            fn (McpReviewActorData $current): array => $this->apply($current, $changes, isReplay: true),
            $audit);
    }

    /**
     * Every current value is read and compared before anything is written, so a default changed in the
     * same call never looks like a change that someone else made.
     *
     * @param  non-empty-list<SettingChange>  $changes
     * @return array{settings: list<SettingResult>}
     */
    private function apply(McpReviewActorData $actor, array $changes, bool $isReplay): array
    {
        $instance = null;
        $scopes = [];
        $before = [];
        $removed = [];
        $wantedInstance = [];
        // The widest scope is written first: a value for one product in the same call outlives apply_below.
        $wantedLessons = ['organisation_id' => [], 'client_id' => [], 'product_id' => []];

        foreach ($changes as $change) {
            [$field, $target] = self::target($change);
            if ($field === null) {
                $instance ??= $this->instanceValues($actor);
                if ($instance[$change['key']] !== $change['value']) {
                    $wantedInstance[$change['key']] = $change['value'];
                }
            } else {
                $wantedLessons[$field][$target][(int) ($change['apply_below'] ?? false)][$change['key']] = $change['value'];
                $scopes[$target] ??= $this->scope($actor, $field, (string) $change[$field]);
                $before[$target] ??= $this->lessons->resolve($scopes[$target]);
            }

            $current = $field === null ? $instance[$change['key']] : $before[$target][$change['key']]['value'];
            if (! $isReplay && $current !== $change['expected_value'] && ! ($field === null ? $current === $change['value'] : $this->isInPlace($change, $before[$target][$change['key']], $scopes[$target]))) {
                throw new ContractException(ContractErrorCodeEnum::StaleBase, 'A setting changed since it was read. Read the settings again with instituta_admin.');
            }
        }

        if (! $isReplay) {
            if ($wantedInstance !== []) {
                $this->saveInstance($actor, $instance ?? [], $wantedInstance);
            }

            foreach ($wantedLessons as $valuesByScope) {
                foreach ($valuesByScope as $target => $valuesByReach) {
                    foreach ($valuesByReach as $shouldApplyBelow => $values) {
                        foreach ($this->updateLessons->execute($scopes[$target], $values, $actor->person, (bool) $shouldApplyBelow) as $setting) {
                            $removed[] = [$target, $setting];
                        }
                    }
                }
            }
        }

        return ['settings' => array_map(function (array $change) use ($scopes, $before, $instance, $removed, $isReplay): array {
            [$field, $target] = self::target($change);
            $now = $field === null ? null : $this->lessons->resolve($scopes[$target])[$change['key']];
            $previous = $field === null ? $instance[$change['key']] ?? null : $before[$target][$change['key']]['value'];

            return [
                'key' => $change['key'],
                'product_id' => $change['product_id'] ?? null,
                'client_id' => $change['client_id'] ?? null,
                'organisation_id' => $change['organisation_id'] ?? null,
                'previous_value' => $isReplay ? $change['expected_value'] : $previous,
                'was_inherited' => ! $isReplay && $field !== null && $before[$target][$change['key']]['is_inherited'],
                'value' => $now === null ? ($isReplay ? $previous : $change['value']) : $now['value'],
                'is_inherited' => $now !== null && $now['is_inherited'],
                'removed_overrides' => array_values(array_map(static fn (array $row): array => [
                    'client_id' => $row[1]->scope === ScopeTypeEnum::Company->value ? $row[1]->scope_id : null,
                    'product_id' => $row[1]->scope === ScopeTypeEnum::Product->value ? $row[1]->scope_id : null,
                    'previous_value' => $row[1]->value,
                ], array_filter($removed, static fn (array $row): bool => $row[0] === $target && $row[1]->key === $change['key']))),
            ];
        }, $changes)];
    }

    /**
     * The scope a change names: its field, and that field with the ID. Instance settings name none.
     *
     * @param  SettingChange  $change
     * @return array{0: string|null, 1: string}
     */
    private static function target(array $change): array
    {
        foreach (['product_id', 'client_id', 'organisation_id'] as $field) {
            if (($change[$field] ?? null) !== null) {
                return [$field, $field.':'.$change[$field]];
            }
        }

        return [null, ''];
    }

    /**
     * A repeated change finds nothing to write, whatever value the agent expected. Storing a value that
     * was only inherited, or removing values below, is a write and needs the current value.
     *
     * @param  SettingChange  $change
     * @param  array{key: string, value: bool|int, is_inherited: bool}  $before
     */
    private function isInPlace(array $change, array $before, Organisation|Company|Product $scope): bool
    {
        $isStored = $change['value'] === null ? $before['is_inherited'] : ! $before['is_inherited'] && $before['value'] === $change['value'];

        return $isStored && (! ($change['apply_below'] ?? false) || $this->lessons->overridesBelow($scope)->where('key', $change['key'])->isEmpty());
    }

    /** @return array<string, bool|int|string|null> */
    private function instanceValues(McpReviewActorData $actor): array
    {
        // A named check for these keys. The super-admin bypass itself stays withheld from credentials.
        if (! $this->permissions->isOwnerSuperAdmin($actor->person)) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Instance settings need a super-admin. Send product_id, client_id or organisation_id to change lesson settings.');
        }

        $this->settings->reloadForUpdate();

        return [
            ...$this->settings->activityRetention(),
            'default_language' => $this->settings->defaultLanguage(),
            'default_appearance' => $this->settings->defaultAppearance(),
            'theme_preset' => $this->settings->themePreset(),
        ];
    }

    private function scope(McpReviewActorData $actor, string $field, string $scopeId): Organisation|Company|Product
    {
        return $this->people->asPerson($actor, function () use ($actor, $field, $scopeId): Organisation|Company|Product {
            $perimeter = $actor->personPerimeter;
            $scope = match ($field) {
                'product_id' => $this->perimeters->restrict(Product::query(), $perimeter)->whereKey($scopeId)->first(),
                'client_id' => $this->perimeters->restrict(Company::query(), $perimeter)->whereKey($scopeId)->first(),
                // The credential covers one organisation, and only that one can be named.
                default => Organisation::query()->whereKey($perimeter->scopeId)->whereKey($scopeId)->first(),
            };
            $scope ??= throw new ContractException(ContractErrorCodeEnum::NotFound, 'No record with this '.$field.'. List clients and products with instituta_admin, view structure.');
            Gate::forUser($actor->person)->authorize('manageAgentLessons', $scope);

            return $scope;
        });
    }

    /**
     * @param  array<string, bool|int|string|null>  $current
     * @param  array<string, mixed>  $changed
     */
    private function saveInstance(McpReviewActorData $actor, array $current, array $changed): void
    {
        // Stored together, as the settings page does, so a default never fills a value that nobody chose.
        $retention = array_intersect_key($current, array_flip(ActivityRetentionService::KEYS));
        $values = array_intersect_key($changed, $retention) === [] ? $changed : [...$retention, ...$changed];

        foreach (ActivityRetentionService::KEYS as $key) {
            if (array_key_exists($key, $changed) && ActivityRetentionService::isShorter($current[$key], $changed[$key])) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Activity log retention can only be extended here: a longer age, more latest entries or a higher entry limit. Shorter retention deletes entries for good, so prepare it with instituta_admin_prepare for the person to confirm, or give them the page: '.route('instance.edit'));
            }
        }

        $this->settings->save($values);
        $this->activity->logDurably('settings', 'settings_updated', 'Instance settings updated', $actor->person, [
            'section' => 'mcp',
            'keys' => array_keys($changed),
            'changes' => array_map(static fn (string $key): array => ['from' => $current[$key], 'to' => $changed[$key]], array_combine(array_keys($changed), array_keys($changed))),
            'api_key_id' => $actor->key->id,
            'channel' => 'mcp',
        ]);
    }

    /**
     * @param  non-empty-list<SettingChange>  $changes
     *
     * @throws ContractException
     */
    private function assertAllowed(array $changes): void
    {
        $seen = [];

        foreach ($changes as $change) {
            $isOrganisationLimit = in_array($change['key'], AgentLessonSettingsService::ORGANISATION_KEYS, true);
            $isLessonSetting = $isOrganisationLimit || in_array($change['key'], AgentLessonSettingsService::keys(), true);
            $targets = array_filter([$change['product_id'] ?? null, $change['client_id'] ?? null, $change['organisation_id'] ?? null], static fn (?string $id): bool => $id !== null);

            if (! $isLessonSetting && ! in_array($change['key'], self::INSTANCE_KEYS, true)) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'One of these settings cannot be changed over MCP. A person changes it in Instituta: '.route('instance.edit'));
            }

            if (count($targets) !== ($isLessonSetting ? 1 : 0)) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Send exactly one of product_id, client_id or organisation_id with a lesson setting, and only there.');
            }

            if ($isOrganisationLimit && ! isset($change['organisation_id'])) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Send '.$change['key'].' with organisation_id. All products share it.');
            }

            if ((bool) ($change['apply_below'] ?? false) && (! $isLessonSetting || isset($change['product_id']))) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Send apply_below only with client_id or organisation_id.');
            }

            // Null makes a lesson setting follow the scope above again.
            if (! ($isLessonSetting && $change['value'] === null) && ! $this->isValid($change['key'], $change['value'])) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Invalid value for '.$change['key'].'.');
            }

            $identity = strtolower(implode('', $targets)).':'.$change['key'];
            if (isset($seen[$identity])) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Send each setting once.');
            }
            $seen[$identity] = true;
        }
    }

    /** The same ranges and lists as the settings pages, without converting between types. */
    private function isValid(string $key, mixed $value): bool
    {
        return match ($key) {
            SettingsRepositoryService::ACTIVITY_RETENTION_DAYS, SettingsRepositoryService::ACTIVITY_KEEP_LATEST, SettingsRepositoryService::ACTIVITY_MAX_ROWS => ActivityRetentionService::isValid($key, $value),
            'default_language' => is_string($value) && array_key_exists($value, config()->array('i18n.available_locales')),
            'default_appearance' => in_array($value, SettingsRepositoryService::APPEARANCES, true),
            'theme_preset' => in_array($value, ThemePresetEnum::values(), true),
            AgentLessonService::DAILY_DRAFT_LIMIT => is_int($value) && $value >= 1 && $value <= AgentLessonService::MAX_DAILY_DRAFT_LIMIT,
            AgentLessonService::PERSON_DRAFT_LIMIT => is_int($value) && $value >= 1 && $value <= AgentLessonService::MAX_PERSON_DRAFT_LIMIT,
            AgentLessonService::ORGANISATION_DRAFT_LIMIT => is_int($value) && $value >= 1 && $value <= AgentLessonService::MAX_ORGANISATION_DRAFT_LIMIT,
            default => is_bool($value),
        };
    }
}
