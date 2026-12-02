<?php

declare(strict_types=1);

namespace App\Brain\Data;

use App\Brain\Enums\RuleSeverityEnum;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Validates rule conditions at ingest so malformed constraints cannot become global rules. */
final readonly class RuleApplicabilityData
{
    /** @param array<string, list<string>> $conditions */
    private function __construct(public ?RuleSeverityEnum $severity, public array $conditions) {}

    /** @param array<string, mixed> $frontmatter */
    public static function fromFrontmatter(array $frontmatter): self
    {
        $rawSeverity = $frontmatter['severity'] ?? null;
        $severity = is_string($rawSeverity) ? RuleSeverityEnum::tryFrom($rawSeverity) : null;

        if (array_key_exists('severity', $frontmatter) && $severity === null) {
            throw new InvalidArgumentException('severity must be must, should, or may.');
        }

        $rawConditions = array_key_exists('applies_to', $frontmatter) ? $frontmatter['applies_to'] : [];

        if (! is_array($rawConditions) || array_diff(array_keys($rawConditions), ['products', 'paths', 'languages', 'tasks']) !== []) {
            throw new InvalidArgumentException('applies_to accepts products, paths, languages, and tasks.');
        }

        $conditions = [];

        foreach ($rawConditions as $axis => $values) {
            if (! is_array($values) || ! array_is_list($values) || count($values) > 50) {
                throw new InvalidArgumentException('Each applies_to entry must be a list of at most 50 strings.');
            }

            foreach ($values as $value) {
                if (! is_string($value) || trim($value) === '' || strlen($value) > 255 || str_contains($value, "\0")) {
                    throw new InvalidArgumentException('Each applies_to value must be a non-empty string of at most 255 bytes.');
                }

                $value = trim($value);

                if ($axis === 'products' && ! Str::isUuid($value)) {
                    throw new InvalidArgumentException('applies_to.products must contain product UUIDs.');
                }

                $conditions[$axis][] = $value;
            }
        }

        return new self($severity, $conditions);
    }
}
