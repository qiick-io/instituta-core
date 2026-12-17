import { describe, expect, it, vi } from 'vite-plus/test';
import {
    activateLinkedTabOnSpace,
    connectedAppsTabFromUrl,
} from './connected-apps-tab';

describe('connectedAppsTabFromUrl', () => {
    it('defaults to apps without a clients query', () => {
        expect(connectedAppsTabFromUrl('/settings/connected-apps')).toBe(
            'apps',
        );
        expect(
            connectedAppsTabFromUrl(
                '/settings/connected-apps?include_revoked=1',
            ),
        ).toBe('apps');
    });

    it('selects clients only for the exact tab query value', () => {
        expect(
            connectedAppsTabFromUrl('/settings/connected-apps?tab=clients'),
        ).toBe('clients');
        expect(
            connectedAppsTabFromUrl(
                '/settings/connected-apps?include_revoked=1&tab=clients',
            ),
        ).toBe('clients');
        expect(
            connectedAppsTabFromUrl('/settings/connected-apps?tab=clients-old'),
        ).toBe('apps');
        expect(
            connectedAppsTabFromUrl(
                '/settings/connected-apps?other_tab=clients',
            ),
        ).toBe('apps');
        expect(
            connectedAppsTabFromUrl(
                '/settings/connected-apps?return=tab%3Dclients',
            ),
        ).toBe('apps');
    });
});

describe('activateLinkedTabOnSpace', () => {
    it('clicks the focused link on Space and ignores other keys', () => {
        const click = vi.fn();
        const preventDefault = vi.fn();

        activateLinkedTabOnSpace({
            key: ' ',
            preventDefault,
            currentTarget: { click },
        } as never);

        expect(preventDefault).toHaveBeenCalledOnce();
        expect(click).toHaveBeenCalledOnce();

        activateLinkedTabOnSpace({
            key: 'Enter',
            preventDefault,
            currentTarget: { click },
        } as never);

        expect(preventDefault).toHaveBeenCalledOnce();
        expect(click).toHaveBeenCalledOnce();
    });
});
