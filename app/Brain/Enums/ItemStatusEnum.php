<?php

declare(strict_types=1);

namespace App\Brain\Enums;

/**
 * Whether a brain entry is still valid (#218), from its frontmatter `status`. Agents prefer
 * `active` entries; the others stay readable but are marked, ranked lower and never win a
 * resolution over an active entry.
 */
enum ItemStatusEnum: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Deprecated = 'deprecated';
    case Superseded = 'superseded';

    /**
     * A declared successor makes an entry historical even if its status still says active.
     *
     * @param  array<string, mixed>  $frontmatter
     */
    public static function fromFrontmatter(array $frontmatter): self
    {
        $supersededBy = $frontmatter['superseded_by'] ?? null;
        if (is_string($supersededBy) && trim($supersededBy) !== '') {
            return self::Superseded;
        }

        $declared = $frontmatter['status'] ?? null;

        return is_string($declared) ? self::tryFrom(strtolower(trim($declared))) ?? self::Active : self::Active;
    }

    public function isCurrent(): bool
    {
        return $this === self::Active;
    }
}
