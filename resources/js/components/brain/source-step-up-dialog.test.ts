import { describe, expect, it } from 'vite-plus/test';
import { withoutStepUpSecrets } from './source-step-up-dialog';

describe('withoutStepUpSecrets', () => {
    it('leaves no typed source name in the defaults a later reset restores', () => {
        const submitted = { name: 'Rules', source_name_confirmation: 'Rules' };

        expect(withoutStepUpSecrets(submitted)).toEqual({
            name: 'Rules',
            source_name_confirmation: '',
        });
    });
});
