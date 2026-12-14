<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Exceptions\DenylistHitException;
use App\Brain\Scanners\SecretPiiScanner;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use SensitiveParameter;

/** Refuses sensitive proposal text before it reaches storage or a review repository. */
final readonly class ProposalContentScreeningService
{
    public function __construct(
        private SecretPiiScanner $scanner = new SecretPiiScanner,
        private DenylistGuardService $denylist = new DenylistGuardService,
    ) {}

    /**
     * @param  list<string|null>  $fields
     * @param  array<string, mixed>|null  $frontmatter
     */
    public function assertSafe(#[SensitiveParameter] array $fields, #[SensitiveParameter] ?array $frontmatter = null): void
    {
        if ($frontmatter !== null) {
            // Scan keys with their values so the assignment rules also see structured metadata.
            $encoded = json_encode($frontmatter, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                throw $this->unsafeContent();
            }

            $fields[] = $encoded;
            // JSON escapes line breaks and control bytes that the scanner must also see raw.
            array_walk_recursive($frontmatter, static function (mixed $value, string|int $key) use (&$fields): void {
                $fields[] = (string) $key;
                if (is_string($value)) {
                    $fields[] = $value;
                }
            });
        }

        $textFields = array_values(array_filter($fields, static fn (?string $value): bool => $value !== null));
        foreach ($textFields as $text) {
            if (str_contains($text, "\0") || preg_match('//u', $text) !== 1 || $this->scanner->skipReasonForContent($text) !== null) {
                throw $this->unsafeContent();
            }
        }

        try {
            $this->denylist->assertTextAllowed($textFields);
        } catch (DenylistHitException) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The proposal contains content blocked by the ingest denylist.');
        }
    }

    private function unsafeContent(): ContractException
    {
        return new ContractException(ContractErrorCodeEnum::InvalidChange, 'Remove secrets or personal data and submit valid UTF-8 text.');
    }
}
