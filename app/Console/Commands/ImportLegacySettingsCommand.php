<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use InvalidArgumentException;
use JsonException;
use SensitiveParameter;

/** Adapts the old first-owner payload before the package validates and restores the archive. */
final class ImportLegacySettingsCommand extends Command
{
    private const int MAX_ARCHIVE_BYTES = 4 * 1024 * 1024;

    private const int ARCHIVE_JSON_DEPTH = 520;

    private const int NORMAL_VALUE_VERSION = 1;

    private const int RETIRED_VALUE_VERSION = 2;

    private const string OWNER_ROW_PREFIX = '{"scope":"instance","scope_id":"","organisation_id":null,"group":"setup","key":"first_owner","value":';

    protected $signature = 'instituta:settings-import {file : Path to a pre-upgrade settings archive} {--dry-run : Validate without writing settings}';

    protected $description = 'Restore a pre-upgrade Instituta settings archive into an empty settings store';

    public function handle(): int
    {
        $file = $this->argument('file');
        // shortcut: the compatibility command reads one small export in memory. Restore larger exports with the exporting build.
        $archive = is_file($file)
            ? @file_get_contents($file, false, null, 0, self::MAX_ARCHIVE_BYTES + 1)
            : false;

        if ($archive === false || strlen($archive) > self::MAX_ARCHIVE_BYTES) {
            $this->error('Provide a readable settings archive of at most 4 MiB. For larger archives, follow the upgrade guide.');

            return self::FAILURE;
        }

        try {
            $archive = $this->normalizeFirstOwner($archive);
        } catch (InvalidArgumentException|JsonException) {
            $this->error('This settings archive could not be converted. Use the original export or follow the upgrade guide.');

            return self::FAILURE;
        }

        $temporaryArchive = tmpfile();
        if ($temporaryArchive === false) {
            $this->error('Could not create a private temporary settings archive.');

            return self::FAILURE;
        }

        try {
            $temporaryPath = stream_get_meta_data($temporaryArchive)['uri'] ?? null;
            if ($temporaryPath === null || fwrite($temporaryArchive, $archive) !== strlen($archive) || ! fflush($temporaryArchive)) {
                $this->error('Could not write the temporary settings archive.');

                return self::FAILURE;
            }

            return $this->call('settings:import', [
                'file' => $temporaryPath,
                '--dry-run' => $this->option('dry-run') === true,
            ]);
        } finally {
            fclose($temporaryArchive);
        }
    }

    private function normalizeFirstOwner(#[SensitiveParameter] string $archive): string
    {
        $owner = $this->firstOwner($archive);
        $value = $owner['value'] ?? null;
        $version = $owner['value_version'] ?? null;

        $isLegacyClosure = $value === true && in_array($version, [self::NORMAL_VALUE_VERSION, self::RETIRED_VALUE_VERSION], true);
        if (! $isLegacyClosure && ! (is_array($value) && $version === self::RETIRED_VALUE_VERSION)) {
            return $archive;
        }

        // Replace only the stored value and its format version in the original export's byte sequence.
        // Decoding and re-encoding the archive would change unrelated numbers and empty JSON objects.
        $rowOffset = strpos($archive, self::OWNER_ROW_PREFIX);
        if ($rowOffset === false) {
            throw new InvalidArgumentException;
        }

        $valueOffset = $rowOffset + strlen(self::OWNER_ROW_PREFIX);
        $suffix = ',"encryption":null,"value_version":'.$version.',';
        $suffixOffset = strpos($archive, $suffix, $valueOffset);
        if ($suffixOffset === false) {
            throw new InvalidArgumentException;
        }

        $rawValue = substr($archive, $valueOffset, $suffixOffset - $valueOffset);
        if (json_decode($rawValue, true, depth: self::ARCHIVE_JSON_DEPTH, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING) !== $value) {
            throw new InvalidArgumentException;
        }

        $normalized = substr_replace(
            $archive,
            ($isLegacyClosure ? '{"is_closed":true}' : $rawValue).',"encryption":null,"value_version":'.self::NORMAL_VALUE_VERSION.',',
            $valueOffset,
            $suffixOffset + strlen($suffix) - $valueOffset,
        );

        // A nested object can look like the export row in the raw bytes. Verify the actual row changed.
        $owner['value_version'] = self::NORMAL_VALUE_VERSION;
        $owner['value'] = $isLegacyClosure ? ['is_closed' => true] : $value;
        if ($this->firstOwner($normalized) !== $owner) {
            throw new InvalidArgumentException;
        }

        return $normalized;
    }

    /** @return array<array-key, mixed>|null */
    private function firstOwner(#[SensitiveParameter] string $archive): ?array
    {
        $document = json_decode($archive, true, depth: self::ARCHIVE_JSON_DEPTH, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (! is_array($document) || ($document['version'] ?? null) !== 2 || ! is_array($document['settings'] ?? null)) {
            throw new InvalidArgumentException;
        }

        $owner = null;
        foreach ($document['settings'] as $row) {
            if (is_array($row) && ($row['scope'] ?? null) === 'instance' && ($row['scope_id'] ?? null) === ''
                && ($row['group'] ?? null) === 'setup' && ($row['key'] ?? null) === 'first_owner') {
                if ($owner !== null || ! array_key_exists('organisation_id', $row) || $row['organisation_id'] !== null
                    || ! array_key_exists('encryption', $row) || $row['encryption'] !== null) {
                    throw new InvalidArgumentException;
                }

                $owner = $row;
            }
        }

        return $owner;
    }
}
