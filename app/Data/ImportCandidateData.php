<?php

declare(strict_types=1);

namespace App\Data;

/**
 * One rule or decision an agent read from a person's files for the first-day import. Every field is
 * untrusted text written by the agent from those files, including the origin and the conflict notes.
 */
final readonly class ImportCandidateData
{
    public const array TYPES = ['rule', 'decision'];

    public const array SEVERITIES = ['must', 'should', 'may'];

    public const int MAX_CANDIDATES = 50;

    public const int MAX_QUOTE_CHARACTERS = 300;

    public const int MAX_CONFLICTS = 10;

    /**
     * @param  array{file?: string, heading?: string, commit?: string, quote?: string}  $origin
     * @param  list<array{item_id: string, note?: string}>  $conflictsWith
     */
    public function __construct(
        public string $type,
        public string $title,
        public string $statement,
        public ?string $body,
        public ?string $severity,
        public ?string $area,
        public array $origin,
        public array $conflictsWith,
    ) {}

    /** @param array{type: string, title: string, statement: string, body?: string, severity?: string, area?: string, origin?: array{file?: string, heading?: string, commit?: string, quote?: string}, conflicts_with?: list<array{item_id: string, note?: string}>} $candidate Validated by the tool. */
    public static function fromArray(array $candidate): self
    {
        return new self(
            $candidate['type'],
            $candidate['title'],
            $candidate['statement'],
            $candidate['body'] ?? null,
            $candidate['severity'] ?? null,
            $candidate['area'] ?? null,
            $candidate['origin'] ?? [],
            array_map(static fn (array $conflict): array => [...$conflict, 'item_id' => strtolower($conflict['item_id'])], $candidate['conflicts_with'] ?? []),
        );
    }

    /** @return list<string> Every submitted text, for screening. */
    public function texts(): array
    {
        return array_values(array_filter([
            $this->title, $this->statement, $this->body, $this->area,
            ...array_values($this->origin),
            ...array_map(static fn (array $conflict): ?string => $conflict['note'] ?? null, $this->conflictsWith),
        ], static fn (?string $text): bool => $text !== null));
    }
}
