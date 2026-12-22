<?php

declare(strict_types=1);

namespace App\Data;

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use DateTimeImmutable;
use Qiick\Access\Enums\GrantSubjectEnum;

/** A brain grant's display and issuance fields. The package evaluates the stored predicate. */
final readonly class BrainGrantData
{
    /** @param list<string> $areas
     * @param  list<string>  $pathPrefixes
     */
    public function __construct(
        public string $scopeId,
        public ScopeTypeEnum $scopeType,
        public RoleEnum $role,
        public VisibilityEnum $visibility,
        public array $areas = [],
        public array $pathPrefixes = [],
        public ?DateTimeImmutable $expiresAt = null,
        public ?string $publicId = null,
        public ?GrantSubjectEnum $subjectKind = null,
        public int|string|null $subjectId = null,
    ) {}

    /** Whether every visibility, area and folder allowed by another grant fits inside this grant. */
    public function coversLimitsOf(self $other): bool
    {
        $narrowed = $this->narrowForCredential($other);

        return $narrowed !== null
            && ($other->areas !== [] || $narrowed->areas === [])
            && ($other->pathPrefixes !== [] || $narrowed->pathPrefixes === [])
            && array_diff($other->areas, $narrowed->areas) === []
            && array_diff($other->pathPrefixes, $narrowed->pathPrefixes) === [];
    }

    /** Whether the area, folder and visibility limits let this location be read. The scope is checked apart. */
    public function admits(string $area, string $path, VisibilityEnum $visibility): bool
    {
        return ($visibility === $this->visibility || in_array($visibility, $this->visibility->widerLevels(), true))
            && ($this->areas === [] || in_array($area, $this->areas, true))
            && ($this->pathPrefixes === [] || array_any($this->pathPrefixes,
                static fn (string $folder): bool => $path === $folder || str_starts_with($path, $folder.'/')));
    }

    /** A credential can adopt a narrower role, visibility, set of areas and folders. */
    public function narrowForCredential(self $requested): ?self
    {
        $roles = RoleEnum::cases();
        $visibilities = VisibilityEnum::cases();

        if (array_search($requested->role, $roles, true) < array_search($this->role, $roles, true)
            || array_search($requested->visibility, $visibilities, true) > array_search($this->visibility, $visibilities, true)) {
            return null;
        }

        $areas = self::narrowAreas($this->areas, $requested->areas);
        $paths = self::narrowPathPrefixes($this->pathPrefixes, $requested->pathPrefixes);

        return $areas === null || $paths === null ? null : new self(
            $requested->scopeId, $requested->scopeType, $requested->role, $requested->visibility, $areas, $paths, $requested->expiresAt,
        );
    }

    /**
     * The areas both lists allow, where an empty list allows every area. Null when nothing is
     * left: the narrowing asked only for areas the grant does not reach.
     *
     * @param  list<string>  $grantedAreas
     * @param  list<string>  $requestedAreas
     * @return list<string>|null
     */
    public static function narrowAreas(array $grantedAreas, array $requestedAreas): ?array
    {
        if ($requestedAreas === []) {
            return $grantedAreas;
        }

        if ($grantedAreas === []) {
            return $requestedAreas;
        }

        $areas = array_values(array_intersect($requestedAreas, $grantedAreas));

        return $areas === [] ? null : $areas;
    }

    /**
     * The folders both lists allow, where an empty list allows every path: a requested folder
     * inside a granted one stays, a granted folder inside a requested one stays. Null when nothing
     * is left.
     *
     * @param  list<string>  $grantedPathPrefixes
     * @param  list<string>  $requestedPathPrefixes
     * @return list<string>|null
     */
    public static function narrowPathPrefixes(array $grantedPathPrefixes, array $requestedPathPrefixes): ?array
    {
        if ($requestedPathPrefixes === []) {
            return $grantedPathPrefixes;
        }

        if ($grantedPathPrefixes === []) {
            return $requestedPathPrefixes;
        }

        $isInside = static fn (string $path, string $folder): bool => $path === $folder || str_starts_with($path, $folder.'/');
        $pathPrefixes = [];

        foreach ($requestedPathPrefixes as $requested) {
            foreach ($grantedPathPrefixes as $granted) {
                if ($isInside($requested, $granted)) {
                    $pathPrefixes[] = $requested;
                } elseif ($isInside($granted, $requested)) {
                    $pathPrefixes[] = $granted;
                }
            }
        }

        $pathPrefixes = array_values(array_unique($pathPrefixes));

        return $pathPrefixes === [] ? null : $pathPrefixes;
    }
}
