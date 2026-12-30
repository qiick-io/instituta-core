<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\NativePublishingModeEnum;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\NativePublishingPolicyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Qiick\Access\AccessAuthorityLockService;

/** Changes the exact scope's rule and overrides under the same lock as publication. */
final readonly class UpdateNativePublishingRuleAction
{
    public function __construct(private NativePublishingPolicyService $policy, private ActivityEventLoggerService $audit) {}

    /** @param list<string> $areas */
    public function execute(PerimeterData $perimeter, User $actor, string $scopeId, ?NativePublishingModeEnum $mode, bool $fourEyes, array $areas, bool $sourceOverride, bool $hasConfirmedIdentity = false): void
    {
        abort_unless($scopeId === $perimeter->scopeId && auth('web')->id() === $actor->id && request()->bearerToken() === null, 403);
        $connection = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);

        $connection->transaction(function () use ($connection, $perimeter, $actor, $mode, $fourEyes, $areas, $sourceOverride, $hasConfirmedIdentity): void {
            AccessAuthorityLockService::acquire($connection);
            $source = $this->policy->sourceForSettings($perimeter);
            abort_if($source === null, 403);
            Organisation::query()->lockForUpdate()->findOrFail($source->organisation_id);
            $source = Source::query()->lockForUpdate()->findOrFail($source->id);
            $settings = $this->policy->settings($perimeter);
            abort_if($settings === null, 403);

            // A parent may have turned the second reviewer on after this request was let through without a proof.
            if (! $hasConfirmedIdentity && $this->policy->removesFourEyes($perimeter, $mode?->value, $fourEyes)) {
                throw ValidationException::withMessages(['mode' => __('The publishing rule changed while you were editing. Review it and save again.')]);
            }

            if ($settings['canSetRule']) {
                $table = match ($perimeter->scopeType) {
                    ScopeTypeEnum::Organisation => 'organisations',
                    ScopeTypeEnum::Company => 'companies',
                    ScopeTypeEnum::Product => 'products',
                };
                DB::table($table)->where('id', $perimeter->scopeId)->update([
                    'native_publish_mode' => $mode?->value,
                    'native_four_eyes' => $mode === NativePublishingModeEnum::AlwaysReview && $fourEyes,
                ]);
            }

            if ($settings['canSetOverrides']) {
                $source->forceFill(['native_always_review' => $sourceOverride])->save();
                $scope = ['organisation_id' => $source->organisation_id, 'company_id' => $source->company_id, 'product_id' => $source->product_id];
                DB::table('native_review_areas')->where($scope)->delete();
                DB::table('native_review_areas')->insert(array_map(static fn (string $area): array => [
                    ...$scope, 'id' => Str::uuid7()->toString(), 'area' => $area, 'created_at' => now(), 'updated_at' => now(),
                ], $areas));
            }

            $this->audit->log('brain', 'native.publishing_rule_updated', 'native.publishing_rule_updated', $source, $actor, [
                'organisation_id' => $source->organisation_id, 'scope_id' => $perimeter->scopeId,
                'changed_rule' => $settings['canSetRule'], 'changed_overrides' => $settings['canSetOverrides'],
            ]);
        });
    }
}
