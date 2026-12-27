<?php

declare(strict_types=1);

namespace App\Brain\Data;

use InvalidArgumentException;

/**
 * One option a decision considered and rejected, read from the decision's `rejected_options` frontmatter
 * or the typed native field. Instituta never guesses options from headings, because such lists also hold
 * options kept for later or chosen afterwards. A malformed list is refused as a whole, so a decision either
 * warns with every option it declares or with none.
 */
final readonly class RejectedOptionData
{
    public const string FIELD = 'rejected_options';

    public const int MAX_OPTIONS = 20;

    public const int MAX_ALIASES = 10;

    public const int MAX_KEY_CHARACTERS = 64;

    public const int MAX_OPTION_CHARACTERS = 200;

    public const int MAX_REASON_CHARACTERS = 400;

    public const int MAX_RECONSIDER_CHARACTERS = 200;

    public const int MAX_ALIAS_CHARACTERS = 200;

    public const int MAX_REFERENCE_CHARACTERS = 255;

    private const array FIELDS = ['key', 'option', 'reason', 'reconsider_when', 'aliases', 'reopened_by'];

    /** @param list<string> $aliases */
    private function __construct(
        public string $key,
        public string $option,
        public string $reason,
        public ?string $reconsiderWhen,
        public array $aliases,
        public ?string $reopenedBy,
    ) {}

    /**
     * @return list<self>
     *
     * @throws InvalidArgumentException when the list or one of its options breaks the format
     */
    public static function listFrom(mixed $rawOptions): array
    {
        if (! is_array($rawOptions) || ! array_is_list($rawOptions) || count($rawOptions) > self::MAX_OPTIONS) {
            throw new InvalidArgumentException('rejected_options must be a list of at most '.self::MAX_OPTIONS.' options.');
        }

        $options = [];
        foreach ($rawOptions as $position => $rawOption) {
            if (! is_array($rawOption) || array_is_list($rawOption) || array_diff(array_keys($rawOption), self::FIELDS) !== []) {
                throw new InvalidArgumentException("rejected_options.{$position} accepts only ".implode(', ', self::FIELDS).'.');
            }

            $key = self::text($rawOption, 'key', self::MAX_KEY_CHARACTERS, $position);
            if ($key === null || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $key) !== 1 || isset($options[$key])) {
                throw new InvalidArgumentException("rejected_options.{$position}.key must be a unique lowercase slug such as agent-approves-alone.");
            }

            $option = self::text($rawOption, 'option', self::MAX_OPTION_CHARACTERS, $position);
            $reason = self::text($rawOption, 'reason', self::MAX_REASON_CHARACTERS, $position);
            if ($option === null || $reason === null) {
                throw new InvalidArgumentException("rejected_options.{$position} needs option and reason.");
            }

            $options[$key] = new self(
                $key,
                $option,
                $reason,
                self::text($rawOption, 'reconsider_when', self::MAX_RECONSIDER_CHARACTERS, $position),
                self::aliases($rawOption['aliases'] ?? [], $position),
                self::text($rawOption, 'reopened_by', self::MAX_REFERENCE_CHARACTERS, $position),
            );
        }

        return array_values($options);
    }

    /**
     * The options of a decision's stored frontmatter. A missing or malformed list gives none, so it never
     * stops the rest of the document from being read.
     *
     * @param  array<string, mixed>|null  $frontmatter
     * @return list<self>
     */
    public static function listFromFrontmatter(?array $frontmatter): array
    {
        if (! array_key_exists(self::FIELD, $frontmatter ?? [])) {
            return [];
        }

        try {
            return self::listFrom($frontmatter[self::FIELD]);
        } catch (InvalidArgumentException) {
            return [];
        }
    }

    /** @return array{key: string, option: string, reason: string, reconsider_when?: string, aliases?: list<string>, reopened_by?: string} */
    public function toArray(): array
    {
        return array_filter([
            'key' => $this->key,
            'option' => $this->option,
            'reason' => $this->reason,
            'reconsider_when' => $this->reconsiderWhen,
            'aliases' => $this->aliases,
            'reopened_by' => $this->reopenedBy,
        ], static fn (string|array|null $value): bool => $value !== null && $value !== []);
    }

    /** @param array<array-key, mixed> $rawOption */
    private static function text(array $rawOption, string $field, int $maxCharacters, int $position): ?string
    {
        if (! array_key_exists($field, $rawOption) || $rawOption[$field] === null) {
            return null;
        }

        $value = $rawOption[$field];
        if (! is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > $maxCharacters || str_contains($value, "\0")) {
            throw new InvalidArgumentException("rejected_options.{$position}.{$field} must be text of at most {$maxCharacters} characters.");
        }

        return trim($value);
    }

    /** @return list<string> */
    private static function aliases(mixed $rawAliases, int $position): array
    {
        if (! is_array($rawAliases) || ! array_is_list($rawAliases) || count($rawAliases) > self::MAX_ALIASES) {
            throw new InvalidArgumentException("rejected_options.{$position}.aliases must be a list of at most ".self::MAX_ALIASES.' texts.');
        }

        $aliases = [];
        foreach ($rawAliases as $rawAlias) {
            $alias = self::text(['alias' => $rawAlias], 'alias', self::MAX_ALIAS_CHARACTERS, $position);
            if ($alias === null) {
                throw new InvalidArgumentException("rejected_options.{$position}.aliases must not contain empty entries.");
            }

            $aliases[] = $alias;
        }

        return array_values(array_unique($aliases));
    }
}
