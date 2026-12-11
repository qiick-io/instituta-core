<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Rejects a password found in the local blocklist of common and breached passwords
 * (NIST SP 800-63B-4 §3.1.1.2). The list ships with the app, so the check makes no network
 * call; the opt-in Have I Been Pwned check covers the long tail. Matching is exact and
 * case-insensitive, because a blocklisted word stays guessable in any case.
 */
final class CommonPasswordRule implements ValidationRule
{
    public const string LIST_PATH = 'data/common-passwords.txt';

    /** @var array<string, int>|null Loaded once per process: the list is read on every password change. */
    private static ?array $blocklist = null;

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && isset(self::blocklist()[mb_strtolower($value, 'UTF-8')])) {
            $fail(__('This password is too common. Choose a longer phrase that is unique to you.'));
        }
    }

    /**
     * @return array<string, int>
     */
    private static function blocklist(): array
    {
        if (self::$blocklist === null) {
            $lines = file(resource_path(self::LIST_PATH), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            self::$blocklist = array_flip($lines === false ? [] : $lines);
        }

        return self::$blocklist;
    }
}
