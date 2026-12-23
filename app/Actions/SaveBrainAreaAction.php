<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\BrainArea;
use App\Models\Organisation;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Creates an area before it has content, or changes its display name. The key, items and limits never change. */
final readonly class SaveBrainAreaAction
{
    public function __construct(private ActivityEventLoggerService $activity) {}

    /**
     * @param  list<string>  $visibleAreas  The standard areas and those of the items the caller can read.
     *
     * @throws ContractException When a new key exists, or a renamed one does not.
     */
    public function execute(User $user, string $organisationId, string $key, string $name, bool $isNew, array $visibleAreas): BrainArea
    {
        Gate::forUser($user)->authorize('manage', [BrainArea::class, $organisationId]);

        return DB::transaction(function () use ($user, $organisationId, $key, $name, $isNew, $visibleAreas): BrainArea {
            Organisation::query()->lockForUpdate()->findOrFail($organisationId);
            $area = BrainArea::query()->where('organisation_id', $organisationId)->where('key', $key)->lockForUpdate()->first();
            $doesExist = $area !== null || in_array($key, $visibleAreas, true);

            if ($isNew && $doesExist) {
                throw new ContractException(ContractErrorCodeEnum::ItemExists, 'An area with this key already exists.');
            }

            if (! $isNew && ! $doesExist) {
                throw new ContractException(ContractErrorCodeEnum::NotFound, 'No area with this key.');
            }

            $area ??= (new BrainArea)->forceFill(['organisation_id' => $organisationId, 'key' => $key]);

            if ($area->exists && $area->name === $name) {
                return $area;
            }

            $area->forceFill(['name' => $name])->save();
            $this->activity->areaSaved($area, $user, $isNew);

            return $area;
        });
    }
}
