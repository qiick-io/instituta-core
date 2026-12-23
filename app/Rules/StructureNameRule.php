<?php

declare(strict_types=1);

namespace App\Rules;

use App\Exceptions\ContractException;
use App\Services\ProposalContentScreeningService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** One visible line without control or direction-changing characters, and nothing that looks like a secret or personal data. */
final class StructureNameRule implements ValidationRule
{
    private const string ONE_LINE = '/\A[^\p{C}\p{Zl}\p{Zp}]+\z/u';

    public function validate(string $attribute, #[\SensitiveParameter] mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '' || preg_match(self::ONE_LINE, $value) !== 1) {
            $fail('validation.regex')->translate();

            return;
        }

        try {
            $screening = app(ProposalContentScreeningService::class);
            $screening->assertSafe([$value]);
            $screening->assertNoInlineCredentials([$value]);
        } catch (ContractException) {
            $fail('validation.regex')->translate();
        }
    }
}
