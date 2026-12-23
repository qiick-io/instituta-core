<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Known activity event names exposed as UI filters.
 */
final class FilterableActivityEventsService
{
    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            'created',
            'updated',
            'deleted',
            'login',
            'logout',
            'failed',
            'rotated',
            'revoked',
            'principal.deactivated',
            'principal.expired',
            'source.added',
            'source.moved',
            'source.synced',
            'source.sync_failed',
            'source.scanner_skip',
            'source.personal_data_changed',
            'source.disclosure_changed',
            'freeze.created',
            'freeze.lifted',
            'export.completed',
            'client.created',
            'client.updated',
            'product.created',
            'product.updated',
            'area.created',
            'area.updated',
            'offboarding.exported',
            'offboarding.erased',
            'personal_data.exported',
            'erasure.completed',
            'proposal.opened',
            'proposal.published_directly',
            'proposal.accepted',
            'proposal.rejected',
            'proposal.materialisation_failed',
            'proposal.materialisation_retried',
            'lesson.settings_updated',
            'lesson.recall_suspended',
            'lesson.recall_resumed',
            'lesson.promoted_to_rule',
            'lesson.fixed_at_source',
            'settings.updated',
            'two_factor.enabled',
            'two_factor.disabled',
        ];
    }

    public static function isValid(string $event): bool
    {
        return $event !== '' && in_array($event, self::all(), true);
    }
}
