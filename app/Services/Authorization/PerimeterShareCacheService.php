<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Principal;
use App\Models\UserGroup;
use Illuminate\Support\Facades\Cache;

/**
 * Short-lived Inertia share caches for review badges and the scope switcher.
 *
 * Keys never span users or organisations: review counts include principal, scope and role;
 * visible scopes are per principal. Mutations bump a scope generation or forget the principal
 * key so the next read recomputes authorization instead of serving another actor's counts.
 */
final class PerimeterShareCacheService
{
    /** Seconds a review badge may lag after an open proposal arrives (mutations invalidate sooner). */
    public const int REVIEW_SECONDS = 15;

    /** Seconds the scope switcher may lag after a grant change (mutations invalidate sooner). */
    public const int SCOPES_SECONDS = 30;

    /**
     * @template TCacheValue
     *
     * @param  \Closure(): TCacheValue  $callback
     * @return TCacheValue
     */
    public function rememberReviewCounts(PerimeterData $perimeter, \Closure $callback): mixed
    {
        return Cache::remember(
            $this->reviewCountsKey($perimeter),
            self::REVIEW_SECONDS,
            $callback,
        );
    }

    /**
     * @template TCacheValue
     *
     * @param  \Closure(): TCacheValue  $callback
     * @return TCacheValue
     */
    public function rememberVisibleScopes(string $principalId, \Closure $callback): mixed
    {
        return Cache::remember(
            $this->visibleScopesKey($principalId),
            self::SCOPES_SECONDS,
            $callback,
        );
    }

    public function forgetVisibleScopesForPrincipal(string $principalId): void
    {
        Cache::forget($this->visibleScopesKey($principalId));
    }

    /**
     * Drop scope caches for every person principal that sits in the group (grant changes).
     */
    public function forgetVisibleScopesForGroup(UserGroup $group): void
    {
        $organisationId = $group->organisation_id;

        if ($organisationId === null) {
            return;
        }

        $userIds = $group->users()->pluck('users.id');

        if ($userIds->isEmpty()) {
            return;
        }

        foreach (Principal::query()
            ->where('organisation_id', $organisationId)
            ->where('type', Principal::HUMAN_TYPE)
            ->whereIn('user_id', $userIds)
            ->pluck('id') as $principalId) {
            $this->forgetVisibleScopesForPrincipal((string) $principalId);
        }
    }

    /**
     * Invalidate review badges for every principal that can see this scope.
     */
    public function bumpReviewGeneration(ScopeTypeEnum $scopeType, string $scopeId): void
    {
        Cache::forever($this->reviewGenerationKey($scopeType, $scopeId), $this->reviewGeneration($scopeType, $scopeId) + 1);
    }

    public function reviewCountsKey(PerimeterData $perimeter): string
    {
        return implode(':', [
            'instituta.review-counts',
            $this->reviewGeneration($perimeter->scopeType, $perimeter->scopeId),
            $perimeter->principalId,
            $perimeter->scopeType->value,
            $perimeter->scopeId,
            $perimeter->role->value,
        ]);
    }

    public function visibleScopesKey(string $principalId): string
    {
        return 'instituta.visible-scopes:'.$principalId;
    }

    private function reviewGeneration(ScopeTypeEnum $scopeType, string $scopeId): int
    {
        return (int) Cache::get($this->reviewGenerationKey($scopeType, $scopeId), 0);
    }

    private function reviewGenerationKey(ScopeTypeEnum $scopeType, string $scopeId): string
    {
        return 'instituta.review-generation:'.$scopeType->value.':'.$scopeId;
    }
}
