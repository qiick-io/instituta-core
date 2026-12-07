<?php

declare(strict_types=1);

namespace App\Brain\Scanners;

use App\Brain\Data\SensitiveContentData;

/** Screens embedded image text without decoding or interpreting the image pixels. */
final readonly class AssetMetadataScanner
{
    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    private const int PNG_CHUNK_HEADER_BYTES = 8;

    private const int PNG_CHUNK_CHECKSUM_BYTES = 4;

    private const int MAX_METADATA_BYTES = 500_000;

    public function __construct(private SecretPiiScanner $scanner = new SecretPiiScanner) {}

    public function classify(string $contents, string $extension): SensitiveContentData
    {
        if ($extension !== 'png') {
            $printable = preg_replace('/[^\x20-\x7e]+/', "\n", $contents) ?? '';

            return $this->scanner->classify($printable);
        }

        $text = $this->pngText($contents);

        return $text === null ? new SensitiveContentData(['scan_failed'], []) : $this->scanner->classify($text);
    }

    private function pngText(string $contents): ?string
    {
        if (! str_starts_with($contents, self::PNG_SIGNATURE)) {
            return null;
        }

        $offset = strlen(self::PNG_SIGNATURE);
        $size = strlen($contents);
        $text = '';

        while ($offset + self::PNG_CHUNK_HEADER_BYTES + self::PNG_CHUNK_CHECKSUM_BYTES <= $size) {
            $chunk = unpack('Nlength/a4type', substr($contents, $offset, self::PNG_CHUNK_HEADER_BYTES));
            $length = $chunk['length'] ?? null;
            $type = $chunk['type'] ?? null;
            $offset += self::PNG_CHUNK_HEADER_BYTES;

            if (! is_int($length) || $offset + $length + self::PNG_CHUNK_CHECKSUM_BYTES > $size) {
                return null;
            }

            if (in_array($type, ['tEXt', 'zTXt', 'iTXt'], true)) {
                $remaining = self::MAX_METADATA_BYTES - strlen($text);
                $part = $remaining > 0 ? $this->pngTextChunk(substr($contents, $offset, $length), $type, $remaining) : null;

                if ($part === null || strlen($part) >= $remaining) {
                    return null;
                }

                $text .= $part."\n";
            }

            $offset += $length + self::PNG_CHUNK_CHECKSUM_BYTES;

            if ($type === 'IEND') {
                return $offset === $size ? $text : null;
            }
        }

        return null;
    }

    private function pngTextChunk(string $chunk, string $type, int $remaining): ?string
    {
        $fields = explode("\0", $chunk, 2);
        if (count($fields) !== 2) {
            return null;
        }

        [$keyword, $value] = $fields;

        if ($type === 'iTXt') {
            $isCompressed = str_starts_with($value, "\x01\x00");

            if (! $isCompressed && ! str_starts_with($value, "\x00\x00")) {
                return null;
            }

            $international = explode("\0", substr($value, 2), 3);
            if (count($international) !== 3) {
                return null;
            }

            [, $translatedKeyword, $text] = $international;
            $text = $isCompressed ? @zlib_decode($text, $remaining) : $text;

            return is_string($text) ? mb_convert_encoding($keyword, 'UTF-8', 'ISO-8859-1')."\n".$translatedKeyword."\n".$text : null;
        }

        if ($type === 'zTXt') {
            $value = str_starts_with($value, "\0") ? @zlib_decode(substr($value, 1), $remaining) : false;
        }

        return is_string($value) ? mb_convert_encoding($keyword."\n".$value, 'UTF-8', 'ISO-8859-1') : null;
    }
}
