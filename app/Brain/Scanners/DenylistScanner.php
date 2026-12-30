<?php

declare(strict_types=1);

namespace App\Brain\Scanners;

use App\Brain\Exceptions\DenylistHitException;
use Normalizer;

/**
 * Never-ingest guard: case-insensitive match on path, remote URL, or name.
 */
final class DenylistScanner
{
    /**
     * @param  list<string>  $denylist
     * @param  list<string>  $haystacks  Absolute path, remote URL, owner/name, etc.
     *
     * @throws DenylistHitException
     */
    public function assertAllowed(array $denylist, array $haystacks): void
    {
        $match = $this->firstMatch($denylist, $haystacks);
        if ($match === null) {
            return;
        }

        throw new DenylistHitException($match['token'], $match['haystack']);
    }

    /**
     * @param  list<string>  $denylist
     * @param  list<string>  $haystacks
     * @return array{token: string, haystack: string}|null
     */
    public function firstMatch(array $denylist, array $haystacks): ?array
    {
        if ($denylist === []) {
            return null;
        }

        $foldedHaystacks = array_map($this->fold(...), $haystacks);
        foreach ($denylist as $token) {
            $needle = trim($this->fold($token));
            if ($needle === '') {
                continue;
            }

            foreach ($foldedHaystacks as $index => $haystack) {
                if (str_contains($haystack, $needle)) {
                    return [
                        'token' => $token,
                        'haystack' => $haystacks[$index],
                    ];
                }
            }
        }

        return null;
    }

    private function fold(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $normalised = Normalizer::normalize($text, Normalizer::FORM_KC);

        return mb_strtolower($normalised === false ? $text : $normalised, 'UTF-8');
    }
}
