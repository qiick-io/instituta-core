<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Rejects a password longer than bcrypt reads. bcrypt silently ignores every byte after the
 * 72nd, so a longer password would be stored as its first 72 bytes and a different password
 * sharing that prefix would sign in. Rejecting keeps existing hashes valid; pre-hashing would
 * need a rehash of every stored password. The limit is in UTF-8 bytes: 72 ASCII characters,
 * which is above the 64 characters NIST SP 800-63B-4 §3.1.1.2 asks verifiers to allow.
 */
final class PasswordByteLengthRule implements ValidationRule
{
    public const int MAX_BYTES = 72;

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && strlen($value) > self::MAX_BYTES) {
            $fail(__('The password can be at most :max bytes: about :max characters, fewer with accented letters or emoji.', [
                'max' => self::MAX_BYTES,
            ]));
        }
    }
}
