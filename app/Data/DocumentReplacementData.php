<?php

declare(strict_types=1);

namespace App\Data;

/** The native item an uploaded file replaces, pinned to the version the person was reading. */
final readonly class DocumentReplacementData
{
    public function __construct(
        public string $stableKey,
        public string $sourceId,
        public string $path,
        public string $title,
        public string $baseContentHash,
        public string $baseRevisionId,
    ) {}

    /** @param array<string, mixed> $validated */
    public static function fromValidated(array $validated): ?self
    {
        if (! isset($validated['stable_key']) || ! is_string($validated['stable_key'])) {
            return null;
        }

        return new self(
            stableKey: $validated['stable_key'],
            sourceId: (string) $validated['source_id'],
            path: (string) $validated['path'],
            title: (string) $validated['title'],
            baseContentHash: (string) $validated['base_content_hash'],
            baseRevisionId: (string) $validated['base_revision_id'],
        );
    }
}
