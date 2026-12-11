import type { PasswordPolicy } from '@/types';

export type PasswordStrength = {
    progress: number;
    level: PasswordPolicy;
    meetsPolicy: boolean;
};

/** Minimum lengths of the password policies, as in SettingsRepositoryService. */
const POLICY_MIN_LENGTHS = {
    weak: 8,
    medium: 12,
    strong: 15,
} satisfies Record<PasswordPolicy, number>;

/**
 * Advisory meter for a new password. NIST SP 800-63B-4 counts length only, so the meter
 * does too: no character classes are rewarded. Length is in code points, like the server.
 */
export function evaluatePasswordStrength(
    value: string,
    minLength: number,
): PasswordStrength {
    const length = Array.from(value).length;
    const level: PasswordPolicy =
        length >= POLICY_MIN_LENGTHS.strong
            ? 'strong'
            : length >= POLICY_MIN_LENGTHS.medium
              ? 'medium'
              : 'weak';
    const progress = Math.min(
        100,
        Math.round((length / POLICY_MIN_LENGTHS.strong) * 100),
    );

    return { progress, level, meetsPolicy: length >= minLength };
}
