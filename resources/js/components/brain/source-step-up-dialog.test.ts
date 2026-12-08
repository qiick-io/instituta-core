import { describe, expect, it } from 'vite-plus/test';
import { withoutStepUpSecrets } from './source-step-up-dialog';

type Data = {
    name: string;
    password: string;
    source_name_confirmation: string;
};

/** Replays the order Inertia's useForm follows around a successful visit. */
function submitSuccessfully(data: Data, onSuccess: (current: Data) => Data) {
    const afterSuccess = onSuccess(data);
    // Inertia snapshots the data as the new defaults after onSuccess returns.
    const defaults = structuredClone(afterSuccess);
    // onFinish then clears the active password for every outcome.
    const active = { ...afterSuccess, password: '' };

    return { active, defaults };
}

describe('withoutStepUpSecrets', () => {
    const submitted: Data = {
        name: 'Team Handbook',
        password: 'secret',
        source_name_confirmation: 'Team Handbook',
    };

    it('leaves no password in the form after success', () => {
        const { active } = submitSuccessfully(submitted, withoutStepUpSecrets);

        expect(active.password).toBe('');
        expect(active.source_name_confirmation).toBe('');
    });

    it('leaves no password in the defaults a later reset restores', () => {
        const { defaults } = submitSuccessfully(
            submitted,
            withoutStepUpSecrets,
        );
        const afterReset = { ...defaults };

        expect(afterReset.password).toBe('');
        expect(afterReset.source_name_confirmation).toBe('');
        expect(afterReset.name).toBe('Team Handbook');
    });

    it('would leak the password into the defaults if only the name were cleared', () => {
        const { defaults } = submitSuccessfully(submitted, (data) => ({
            ...data,
            source_name_confirmation: '',
        }));

        expect(defaults.password).toBe('secret');
    });
});
