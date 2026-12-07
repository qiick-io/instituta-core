<?php

declare(strict_types=1);

namespace App\Brain\Scanners;

use App\Brain\Data\SensitiveContentData;
use App\Brain\Support\PathHelper;
use ZipArchive;

/** Checks bounded archive entries in memory, including document text outside the display parts. */
final readonly class AssetArchiveScanner
{
    private const int MAX_ENTRIES = 512;

    private const int MAX_EXPANDED_BYTES = 20 * 1024 * 1024;

    private const array PACKAGE_IMAGES = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif'];

    public function __construct(
        private SecretPiiScanner $scanner = new SecretPiiScanner,
        private AssetMetadataScanner $metadata = new AssetMetadataScanner,
    ) {}

    public function classify(string $path, bool $isDocument): SensitiveContentData
    {
        $archive = new ZipArchive;

        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            return new SensitiveContentData(['scan_failed'], []);
        }

        try {
            if ($archive->numFiles > self::MAX_ENTRIES) {
                return new SensitiveContentData(['scan_failed'], []);
            }

            $hits = new SensitiveContentData([], []);
            $remaining = self::MAX_EXPANDED_BYTES;

            for ($index = 0; $index < $archive->numFiles; $index++) {
                $entry = $archive->statIndex($index);

                if ($entry === false || $entry['size'] > $remaining || $entry['encryption_method'] !== 0) {
                    return $hits->including(new SensitiveContentData(['scan_failed'], []));
                }

                $name = $entry['name'];
                if (str_ends_with($name, '/')) {
                    continue;
                }

                $contents = $archive->getFromIndex($index, $entry['size']);
                if ($contents === false || strlen($contents) !== $entry['size']
                    || $this->scanner->skipReasonForPath($name) !== null) {
                    return $hits->including(new SensitiveContentData(['scan_failed'], []));
                }

                $remaining -= $entry['size'];
                $hits = $hits->including($this->classifyEntry($name, $contents, $isDocument));
            }

            return $hits;
        } finally {
            $archive->close();
        }
    }

    private function classifyEntry(string $name, string $contents, bool $isDocument): SensitiveContentData
    {
        $extension = PathHelper::extension($name);
        $pathHits = $this->scanner->classify(rawurldecode($name));

        if ($isDocument && in_array($extension, self::PACKAGE_IMAGES, true)) {
            return $pathHits->including($this->metadata->classify($contents, $extension));
        }

        // Unsupported binary entries (including nested archives) cannot be published unscanned.
        if (str_contains($contents, "\0") || ! mb_check_encoding($contents, 'UTF-8')) {
            return $pathHits->including(new SensitiveContentData(['scan_failed'], []));
        }

        $raw = $this->scanner->classify($contents);
        $decoded = html_entity_decode($contents, ENT_QUOTES | ENT_XML1, 'UTF-8');

        if (in_array($extension, ['xml', 'rels', 'svg'], true)) {
            // Text within an Office run may span several tags. Keep paragraph and cell boundaries.
            $withBreaks = preg_replace('~</(?:[\w.-]+:)?(?:p|h|t[drh]|c|si|row)>~i', "\n", $contents) ?? $contents;
            $decoded .= "\n".html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_XML1, 'UTF-8');
        }

        return $pathHits->including($raw)->including($this->scanner->classify($decoded));
    }
}
