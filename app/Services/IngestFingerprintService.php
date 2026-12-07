<?php

declare(strict_types=1);

namespace App\Services;

use Composer\InstalledVersions;
use Illuminate\Support\Facades\File;
use RuntimeException;
use ZipArchive;

/** Invalidates cached ingest results when the code or runtime that screened them changes. */
class IngestFingerprintService
{
    private const array PARSER_LIBRARIES = [
        'laravel/framework',
        'league/commonmark',
        'smalot/pdfparser',
        'symfony/yaml',
        'voku/portable-ascii',
    ];

    private const array EXTENSIONS = [
        'dom', 'exif', 'fileinfo', 'gd', 'iconv', 'intl', 'libxml', 'mbstring', 'xml', 'zip', 'zlib',
    ];

    public function fingerprint(): string
    {
        $code = [];
        foreach (File::allFiles(app_path('Brain')) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $digest = hash_file('sha256', $file->getPathname());
            if ($digest === false) {
                throw new RuntimeException('Unable to fingerprint the ingest source code.');
            }

            $code[$file->getRelativePathname()] = $digest;
        }

        ksort($code, SORT_STRING);

        $parsers = array_map($this->parserVersion(...), self::PARSER_LIBRARIES);

        return hash('sha256', serialize([$code, $parsers, $this->platformVersions()]));
    }

    /**
     * Composer records the locked source references and versions when installing dependencies.
     *
     * @return array{string|null, string|null}
     */
    protected function parserVersion(string $package): array
    {
        return [
            InstalledVersions::getVersion($package),
            InstalledVersions::getReference($package),
        ];
    }

    /** @return array{php: string, pcre: string, libxml: string|null, libzip: string|null, extensions: array<string, array{bool, string|false}>} */
    private function platformVersions(): array
    {
        $extensions = [];
        foreach (self::EXTENSIONS as $extension) {
            $extensions[$extension] = $this->extensionVersion($extension);
        }

        return [
            'php' => PHP_VERSION,
            'pcre' => PCRE_VERSION,
            'libxml' => defined('LIBXML_DOTTED_VERSION') ? LIBXML_DOTTED_VERSION : null,
            'libzip' => defined(ZipArchive::class.'::LIBZIP_VERSION') ? ZipArchive::LIBZIP_VERSION : null,
            'extensions' => $extensions,
        ];
    }

    /** @return array{bool, string|false} Availability is separate because some loaded modules have no version. */
    protected function extensionVersion(string $extension): array
    {
        return [extension_loaded($extension), phpversion($extension)];
    }
}
