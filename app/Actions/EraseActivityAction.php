<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Activity;
use App\Models\HeldActivityErasure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Qiick\Audit\Erasure\AuditEraser;
use Qiick\Audit\Export\AuditExporter;
use Throwable;

/**
 * Removes a person from the activity log. Rows under legal hold stay as they are, and the erasure
 * is kept, encrypted, until the last of those holds has ended.
 *
 * @phpstan-type Subject array{user_id: string, user_public_id: string, public_ids: list<string>, identifiers: list<string>}
 */
final class EraseActivityAction
{
    public function __construct(
        private readonly AuditEraser $eraser,
        private readonly AuditExporter $exporter,
    ) {}

    /**
     * @param  list<string>  $publicIds  principals and API keys of the person and their agents
     * @param  list<string>  $identifiers  names and addresses to remove from free text
     */
    public function execute(string $userId, string $userPublicId, array $publicIds, array $identifiers): void
    {
        $subject = ['user_id' => $userId, 'user_public_id' => $userPublicId, 'public_ids' => $publicIds, 'identifiers' => $identifiers];

        if ($this->eraseFreeRows($subject)) {
            HeldActivityErasure::query()->create(['subject' => $subject]);
        }
    }

    /** Continues the kept erasures. One that fails is reported and does not stop the others. */
    public function resume(): void
    {
        foreach (HeldActivityErasure::query()->pluck('id') as $id) {
            try {
                DB::transaction(function () use ($id): void {
                    $erasure = HeldActivityErasure::query()->whereKey($id)->lockForUpdate()->first();

                    if ($erasure !== null && ! $this->eraseFreeRows($erasure->subject)) {
                        $erasure->delete();
                    }
                });
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * @param  Subject  $subject
     * @return bool whether rows of the person remain under legal hold
     */
    private function eraseFreeRows(array $subject): bool
    {
        // Looked up before and after, so a hold that ends or starts in between is not forgotten.
        $hadHeldRows = $this->hasHeldRows($subject);
        $this->eraser->erase($subject['user_id'], $subject['user_public_id'], AuditEraser::ANONYMISE, $subject['public_ids'], $subject['identifiers']);

        return $hadHeldRows || $this->hasHeldRows($subject);
    }

    /** @param  Subject  $subject */
    private function hasHeldRows(array $subject): bool
    {
        $held = Activity::query()->useWritePdo()->where('retain_until', '>', now('UTC'))->where('is_erasure_record', false);

        // The export selects the rows with the ownership rule of the eraser, but reads far more.
        if (! (clone $held)->exists()) {
            return false;
        }

        $rows = $this->exporter->export($subject['user_id'], $subject['user_public_id'], $subject['public_ids'])['activity_log']['rows'];

        return collect($rows)->pluck('public_id')->chunk(1000)
            ->contains(static fn ($publicIds): bool => (clone $held)->where(static fn (Builder $query) => $query->whereIn('public_id', $publicIds))->exists());
    }
}
