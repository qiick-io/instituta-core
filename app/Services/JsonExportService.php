<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Throwable;
use Traversable;

/** Writes JSON exports to a stream while DB-backed lists are still being read. */
final class JsonExportService
{
    /** Publish the named file only once its last JSON value is written. */
    public function writeFile(string $path, mixed $value): void
    {
        $staging = tempnam(dirname($path), '.json-');
        if ($staging === false) {
            throw new RuntimeException('Could not stage the export.');
        }

        try {
            $output = fopen($staging, 'wb');
            if ($output === false) {
                throw new RuntimeException('Could not open the staged export.');
            }

            try {
                $this->write($output, $value);
                $this->append($output, "\n");
            } finally {
                fclose($output);
            }

            if (! rename($staging, $path)) {
                throw new RuntimeException('Could not publish the export file.');
            }
        } catch (Throwable $exception) {
            unlink($staging);

            throw $exception;
        }
    }

    /** @param resource $output */
    public function write($output, mixed $value, int $depth = 0): void
    {
        if (! is_array($value) && ! $value instanceof Traversable) {
            $this->append($output, $this->encode($value));

            return;
        }

        $isList = is_array($value) && array_is_list($value);
        $separator = null;
        $indent = str_repeat('    ', $depth);
        foreach ($value as $key => $child) {
            if ($separator === null) {
                $isList = $value instanceof Traversable ? $key === 0 : $isList;
                $separator = $isList ? '[' : '{';
            }

            $this->append($output, $separator."\n".$indent.'    ');
            if (! $isList) {
                $this->append($output, $this->encode((string) $key).': ');
            }

            $this->write($output, $child, $depth + 1);
            $separator = ',';
        }

        $this->append($output, $separator === null
            ? ($isList || $value instanceof Traversable ? '[]' : '{}')
            : "\n".$indent.($isList ? ']' : '}'));
    }

    private function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @param resource $output */
    private function append($output, string $text): void
    {
        if ($text !== '' && fwrite($output, $text) !== strlen($text)) {
            throw new RuntimeException('Failed to write the export.');
        }
    }
}
