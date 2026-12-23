<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\IdempotencyKeyData;
use App\Data\McpReviewActorData;
use App\Enums\AgentLessonSignalEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ThemePresetEnum;
use App\Exceptions\ContractException;
use App\Models\Product;
use App\Services\ActivityEventLoggerService;
use App\Services\ActivityRetentionService;
use App\Services\AgentLessonDraftIntakeService;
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
 * retention can only grow: a person shortens it in the web UI, because the next purge deletes entries for good.
 *
 * @phpstan-type SettingChange array{key: string, value: mixed, expected_value: mixed, product_id?: string|null}
 * @phpstan-type SettingResult array{key: string, product_id: string|null, previous_value: mixed, value: mixed}
 */
final readonly class ApplyMcpSettingsChangeAction
{
    public const string TOOL = 'instituta_settings_update';

    /** Stored together, as the settings page does, so a default never fills a value that nobody chose. */
    private const array RETENTION_KEYS = [
        SettingsRepositoryService::ACTIVITY_RETENTION_DAYS, SettingsRepositoryService::ACTIVITY_KEEP_LATEST, SettingsRepositoryService::ACTIVITY_MAX_ROWS,
    ];

    private const array INSTANCE_KEYS = [...self::RETENTION_KEYS, 'default_language', 'default_appearance', 'theme_preset'];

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
        return [...self::INSTANCE_KEYS, ...self::productKeys()];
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
     * @param  non-empty-list<SettingChange>  $changes
     * @return array{settings: list<SettingResult>}
     */
    private function apply(McpReviewActorData $actor, array $changes, bool $isReplay): array
    {
        $byProduct = [];
        foreach ($changes as $change) {
            $byProduct[$change['product_id'] ?? ''][$change['key']] = $change;
        }
        // One lock order for every call that changes several products.
        ksort($byProduct);
        $results = [];

        foreach ($byProduct as $productId => $wanted) {
            $productId = (string) $productId;
            $current = $productId === '' ? $this->instanceValues($actor) : $this->productValues($product = $this->product($actor, $productId), $actor);
            $changed = [];

            foreach ($wanted as $key => $change) {
                if (! $isReplay && $current[$key] !== $change['value']) {
                    if ($current[$key] !== $change['expected_value']) {
                        throw new ContractException(ContractErrorCodeEnum::StaleBase, 'A setting changed since it was read. Read the settings again with instituta_admin.');
                    }
                    $changed[$key] = $change['value'];
                }

                $results[] = [
                    'key' => $key,
                    'product_id' => $productId === '' ? null : $productId,
                    'previous_value' => $isReplay ? $change['expected_value'] : $current[$key],
                    'value' => $isReplay ? $current[$key] : $change['value'],
                ];
            }

            if ($changed !== []) {
                isset($product) && $productId !== '' ? $this->updateLessons->execute($product, $changed, $actor->person) : $this->saveInstance($actor, $current, $changed);
            }
        }

        return ['settings' => $results];
    }

    /** @return array<string, bool|int|string|null> */
    private function instanceValues(McpReviewActorData $actor): array
    {
        // A named check for these keys. The super-admin bypass itself stays withheld from credentials.
        if (! $this->permissions->isOwnerSuperAdmin($actor->person)) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Instance settings need a super-admin. Send product_id to change the lesson settings of a product.');
        }

        $this->settings->reloadForUpdate();

        return [
            ...$this->settings->activityRetention(),
            'default_language' => $this->settings->defaultLanguage(),
            'default_appearance' => $this->settings->defaultAppearance(),
            'theme_preset' => $this->settings->themePreset(),
        ];
    }

    private function product(McpReviewActorData $actor, string $productId): Product
    {
        return $this->people->asPerson($actor, function () use ($actor, $productId): Product {
            $product = $this->perimeters->restrict(Product::query(), $actor->personPerimeter)->whereKey($productId)->first()
                ?? throw new ContractException(ContractErrorCodeEnum::NotFound, 'No product with this product_id. List them with instituta_admin, view structure.');
            Gate::forUser($actor->person)->authorize('manageAgentLessons', $product);

            return $product;
        });
    }

    /** @return array<string, bool|int> */
    private function productValues(Product $product, McpReviewActorData $actor): array
    {
        Product::query()->lockForUpdate()->findOrFail($product->id);
        $stored = $this->lessons->values($actor->keyPerimeter->scopeId, $product->id, shouldLock: true);
        $limit = $stored[AgentLessonService::DAILY_DRAFT_LIMIT] ?? null;

        return [
            ...array_map(static fn (mixed $value): bool => $value === true, [...array_fill_keys(self::productKeys(), false), ...$stored]),
            AgentLessonService::DAILY_DRAFT_LIMIT => is_int($limit) ? $limit : AgentLessonService::DEFAULT_DAILY_DRAFT_LIMIT,
        ];
    }

    /**
     * @param  array<string, bool|int|string|null>  $current
     * @param  array<string, mixed>  $changed
     */
    private function saveInstance(McpReviewActorData $actor, array $current, array $changed): void
    {
        $retention = array_intersect_key($current, array_flip(self::RETENTION_KEYS));
        $values = array_intersect_key($changed, $retention) === [] ? $changed : [...$retention, ...$changed];

        foreach (self::RETENTION_KEYS as $key) {
            if (array_key_exists($key, $changed) && $this->isShorter($current[$key], $changed[$key])) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Activity log retention can only be extended here: a longer age, more latest entries or a higher entry limit. Shorter retention deletes entries for good, so a person changes it in Instituta: '.route('instance.edit'));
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

    /** No entry limit (null) keeps more than any limit. */
    private function isShorter(mixed $current, mixed $wanted): bool
    {
        return $wanted !== null && ($current === null || $wanted < $current);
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
            $isProductSetting = in_array($change['key'], self::productKeys(), true);

            if (! $isProductSetting && ! in_array($change['key'], self::INSTANCE_KEYS, true)) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'One of these settings cannot be changed over MCP. A person changes it in Instituta: '.route('instance.edit'));
            }

            if ($isProductSetting !== (($change['product_id'] ?? null) !== null)) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Send product_id with a lesson setting, and only there.');
            }

            if (! $this->isValid($change['key'], $change['value'])) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Invalid value for '.$change['key'].'.');
            }

            $identity = strtolower($change['product_id'] ?? '').':'.$change['key'];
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
            SettingsRepositoryService::ACTIVITY_RETENTION_DAYS => is_int($value) && $value >= SettingsRepositoryService::MIN_ACTIVITY_RETENTION_DAYS && $value <= ActivityRetentionService::MAXIMUM_AGE_DAYS,
            SettingsRepositoryService::ACTIVITY_KEEP_LATEST => is_int($value) && $value >= 0,
            SettingsRepositoryService::ACTIVITY_MAX_ROWS => $value === null || (is_int($value) && $value >= 1),
            'default_language' => is_string($value) && array_key_exists($value, config()->array('i18n.available_locales')),
            'default_appearance' => in_array($value, SettingsRepositoryService::APPEARANCES, true),
            'theme_preset' => in_array($value, ThemePresetEnum::values(), true),
            AgentLessonService::DAILY_DRAFT_LIMIT => is_int($value) && $value >= 1 && $value <= AgentLessonDraftIntakeService::MAX_DAILY_PER_ORGANISATION,
            default => is_bool($value),
        };
    }

    /** @return list<string> */
    private static function productKeys(): array
    {
        return [
            AgentLessonService::CAPTURE_ENABLED, AgentLessonService::RECALL_ENABLED, AgentLessonService::DAILY_DRAFT_LIMIT,
            ...array_map(static fn (AgentLessonSignalEnum $signal): string => $signal->settingKey(), AgentLessonSignalEnum::cases()),
        ];
    }
}
