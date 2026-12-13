<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\TrustLevelEnum;
use App\Models\Source;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\LocalSourceSnapshotService;
use App\Services\SourceTrustService;
use Illuminate\Support\Arr;

/** Saves a locked source after it leaves the repository location or company its approvals covered. */
final class ResetSourceApprovalsAction
{
    public function execute(Source $source, ?User $actor): void
    {
        $previousTrust = $source->maximum_trust_level;
        $hadPersonalDataConsent = $source->personal_data_consent_id !== null;
        app(LocalSourceSnapshotService::class)->forget($source->id);

        $report = $source->last_sync_report;
        $source->forceFill([
            'maximum_trust_level' => TrustLevelEnum::Untrusted,
            'trust_level' => TrustLevelEnum::Untrusted,
            'personal_data_consent_id' => null,
            'last_sync_report' => $report === null ? null : Arr::except($report, [Source::DECLARED_TRUST_REPORT_KEY]),
            'last_synced_commit' => null,
        ])->save();

        if ($previousTrust !== TrustLevelEnum::Untrusted) {
            app(SourceTrustService::class)->recordCeilingChange($source, $previousTrust, $actor);
        }

        if ($hadPersonalDataConsent) {
            app(ActivityEventLoggerService::class)->sourcePersonalDataChanged($source, true, $actor);
        }
    }
}
