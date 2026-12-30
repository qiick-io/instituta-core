<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Exceptions\DenylistHitException;
use App\Brain\Scanners\DenylistScanner;
use App\Brain\Scanners\SecretPiiScanner;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use Generator;
use Normalizer;
use SensitiveParameter;

/** Refuses sensitive proposal text before it reaches storage or a review repository. */
final readonly class ProposalContentScreeningService
{
    private const int MAX_PERCENT_DECODES = 3;

    public function __construct(
        private SecretPiiScanner $scanner = new SecretPiiScanner,
        private DenylistGuardService $denylist = new DenylistGuardService,
        private DenylistScanner $denylistScanner = new DenylistScanner,
        private ProposalTextScanService $textScan = new ProposalTextScanService,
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

        $tokens = $this->denylistTokens();
        foreach ($fields as $text) {
            if ($text !== null) {
                $this->assertAllowedText($text, $tokens);
            }
        }
    }

    /**
     * Screen a batch of short text with one read of the denylist.
     *
     * @param  array<string, list<string>>  $textById
     * @return array<string, ContractException>
     */
    public function shortTextRefusals(#[SensitiveParameter] array $textById): array
    {
        $tokens = $textById === [] ? [] : $this->denylistTokens();
        $refused = [];
        foreach ($textById as $recordId => $fields) {
            try {
                foreach ($fields as $text) {
                    $this->assertAllowedText($text, $tokens);
                }
                $this->assertNoInlineCredentials($fields);
            } catch (ContractException $exception) {
                $refused[$recordId] = $exception;
            }
        }

        return $refused;
    }

    /** @return list<string> */
    private function denylistTokens(): array
    {
        $tokens = [];
        foreach ($this->denylist->tokens() as $token) {
            $tokens[] = mb_strtolower($token, 'UTF-8');
            $tokens[] = mb_strtolower($this->normalise($token), 'UTF-8');
        }

        return $tokens;
    }

    /** @param list<string> $tokens */
    private function assertAllowedText(#[SensitiveParameter] string $text, array $tokens): void
    {
        try {
            foreach ($this->spellings($text) as $spelling) {
                if ($this->scanner->skipReasonForContent($spelling) !== null) {
                    throw $this->unsafeContent();
                }

                $this->denylistScanner->assertAllowed($tokens, [mb_strtolower($spelling, 'UTF-8')]);
            }
        } catch (DenylistHitException) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The proposal contains content blocked by the ingest denylist.');
        }
    }

    /**
     * Refuse a credential quoted inside short prose, such as a pasted error. Whole documents keep
     * the line-based rules, because they also describe credentials.
     *
     * @param  list<string>  $fields
     */
    public function assertNoInlineCredentials(#[SensitiveParameter] array $fields): void
    {
        foreach ($fields as $text) {
            foreach ($this->spellings($text) as $spelling) {
                if ($this->scanner->hasInlineCredential($spelling)
                    || $this->scanner->hasInlineCredential(html_entity_decode($spelling, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) {
                    throw $this->unsafeContent();
                }
            }
        }
    }

    /** @param list<string> $fields */
    public function assertTaskRecord(#[SensitiveParameter] array $fields, bool $isCredential): void
    {
        $this->assertNoInlineCredentials($fields);
        $text = implode("\n", $fields);
        if ($isCredential && ($this->textScan->hasHiddenMarkup($text) || $this->textScan->newLinks('', $text) !== [])) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Submit a plain-text task record without links, comments or hidden characters.');
        }
    }

    /**
     * Check both the original spelling and decoded, normalised spellings without altering stored Markdown.
     *
     * @return Generator<int, string>
     */
    private function spellings(#[SensitiveParameter] string $text): Generator
    {
        for ($round = 0; $round <= self::MAX_PERCENT_DECODES; $round++) {
            $normalised = $this->normalise($text);
            yield $text;
            if ($normalised !== $text) {
                yield $normalised;
            }

            // Repeat normalisation after decoding to handle mixed Unicode and percent escapes.
            $decoded = rawurldecode($normalised);
            if ($decoded === $normalised) {
                return;
            }

            $text = $decoded;
        }

        throw $this->unsafeContent();
    }

    private function normalise(#[SensitiveParameter] string $text): string
    {
        // Keep ordinary Markdown line breaks and tabs while removing invisible modifiers.
        $visible = preg_replace('/(?![\t\r\n])[\p{Cc}\p{Cf}\p{Default_Ignorable_Code_Point}]/u', '', $text);
        $normalised = $visible === null || str_contains($text, "\0") ? false : Normalizer::normalize($visible, Normalizer::FORM_KC);

        if ($normalised === false) {
            throw $this->unsafeContent();
        }

        return $normalised;
    }

    private function unsafeContent(): ContractException
    {
        return new ContractException(ContractErrorCodeEnum::InvalidChange, 'Remove secrets or personal data and submit valid UTF-8 text.');
    }
}
