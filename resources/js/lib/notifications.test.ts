import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { formatDateTime } from '@/lib/format';
import { initI18n } from '@/lib/i18n';
import {
    localisedProposalStatus,
    localisedSyncFailureReason,
    toNotificationItem,
} from '@/lib/notifications';
import type { DatabaseNotificationRow } from '@/lib/notifications-api';

function row(
    data: Record<string, unknown>,
    overrides: Partial<DatabaseNotificationRow> = {},
): DatabaseNotificationRow {
    return {
        id: '11111111-1111-4111-8111-111111111111',
        type: 'App\\Notifications\\TestNotification',
        data,
        read_at: null,
        created_at: '2026-06-15T12:00:00Z',
        ...overrides,
    };
}

describe('notification copy mapping', () => {
    beforeEach(() => {
        initI18n('en');
        vi.stubGlobal('window', {
            history: {
                state: {
                    page: {
                        props: {
                            auth: { user: { timezone: 'America/New_York' } },
                        },
                    },
                },
            },
        });
    });

    it('maps proposal_resolved status enums to localised labels', () => {
        expect(localisedProposalStatus('accepted')).toBe('Accepted');
        expect(localisedProposalStatus('rejected')).toBe('Rejected');
        expect(localisedProposalStatus('open')).toBe('Open');
        expect(localisedProposalStatus('weird_status')).toBe('resolved');

        const item = toNotificationItem(
            row({
                type: 'proposal_resolved',
                title: 'Rename brand.md',
                status: 'accepted',
            }),
        );

        expect(item.title).toBe('Proposal Accepted');
        expect(item.title).not.toContain('accepted');
        expect(item.body).toBe('Rename brand.md');
    });

    it('maps sync_failed reason codes and keeps free-text reasons', () => {
        expect(localisedSyncFailureReason('sync_failed')).toBe(
            'Instituta could not finish syncing this source.',
        );
        expect(localisedSyncFailureReason('auth_required')).toContain(
            'Git host refused access',
        );
        expect(localisedSyncFailureReason('unknown_snake_code')).toBe(
            'Instituta could not finish syncing this source.',
        );
        expect(
            localisedSyncFailureReason('Operator paused during incident'),
        ).toBe('Operator paused during incident');

        const coded = toNotificationItem(
            row({
                type: 'sync_failed',
                source_name: 'Docs',
                reason: 'sync_failed',
            }),
        );
        expect(coded.body).not.toContain('sync_failed');
        expect(coded.body).toContain(
            'Instituta could not finish syncing this source.',
        );

        const freeText = toNotificationItem(
            row({
                type: 'sync_failed',
                source_name: 'Docs',
                reason: 'Operator paused during incident',
            }),
        );
        expect(freeText.body).toContain('Operator paused during incident');
    });

    it('formats api_key_expiring expiry in the account time zone', () => {
        const expiresAt = '2026-06-15T16:00:00.000Z';
        const expected = formatDateTime(
            expiresAt,
            { dateStyle: 'medium', timeStyle: 'short' },
            'en',
            'America/New_York',
        );

        const item = toNotificationItem(
            row({
                type: 'api_key_expiring',
                key_name: 'CI key',
                expires_at: expiresAt,
            }),
        );

        expect(item.body).toContain(expected);
        expect(item.body).not.toContain(expiresAt);
        expect(expected).not.toBe(
            formatDateTime(
                expiresAt,
                { dateStyle: 'medium', timeStyle: 'short' },
                'en',
                'UTC',
            ),
        );
    });
});
