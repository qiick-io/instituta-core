<?php

declare(strict_types=1);

namespace App\Brain\Support;

use App\Brain\Exceptions\DocumentScreeningException;
use Smalot\PdfParser\Parser as PdfParser;
use Throwable;
use ZipArchive;

/**
 * Reads the text out of PDFs (#321), Office and OpenDocument files (#317), locally: no file leaves
 * the app and no model is involved. OOXML (`docx`, `pptx`, `xlsx`) and ODF (`odt`, `odp`, `ods`) are zip
 * archives of XML, so the text is the XML's text nodes with paragraph and slide breaks kept.
 * Legacy binary formats (`doc`, `xls`, `ppt`) are not read.
 *
 * Safety: the XML is never parsed as a document (no entity expansion, no XXE): tags are turned into
 * breaks or dropped with patterns. An entry larger than MAX_ENTRY_BYTES uncompressed is not read,
 * so a zip bomb cannot fill memory. The reader rejects text that exceeds MAX_TEXT_CHARS.
 */
final class DocumentTextExtractor
{
    private const int MAX_ENTRY_BYTES = 50 * 1024 * 1024;

    public const int MAX_TEXT_CHARS = 500_000;

    /** The maximum number of pages that can be screened. */
    private const int MAX_PDF_PAGES = 500;

    /**
     * The archive's text as parts in reading order (slides or one part), or null when the
     * format is not read or nothing could be read.
     *
     * @return list<array{heading: string, text: string}>|null
     */
    public function extractArchive(string $absolutePath, string $extension): ?array
    {
        if (! class_exists(ZipArchive::class)) {
            return null;
        }

        $zip = new ZipArchive;

        if ($zip->open($absolutePath, ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            $parts = match ($extension) {
                'docx' => $this->single($this->wordText($this->entry($zip, 'word/document.xml'))),
                'pptx' => $this->slides($zip),
                'xlsx' => $this->single($this->sharedStrings($this->entry($zip, 'xl/sharedStrings.xml'))),
                'odt', 'odp', 'ods' => $this->single($this->odfText($this->entry($zip, 'content.xml'))),
                default => null,
            };
        } finally {
            $zip->close();
        }

        return $parts === null ? null : $this->withinTextLimit($parts);
    }

    /**
     * Whether the extension is a format this class reads.
     */
    public static function supports(string $extension): bool
    {
        return in_array($extension, ['pdf', 'docx', 'pptx', 'xlsx', 'odt', 'odp', 'ods'], true);
    }

    /**
     * Only page text becomes sections. Document properties are read for screening, and an
     * unreadable PDF or one containing embedded files cannot be offered for download.
     *
     * @return array{parts: list<array{heading: string, text: string}>, metadata: string}
     */
    public function extractPdf(string $contents): array
    {
        try {
            $document = (new PdfParser)->parseContent($contents);
            $pages = $document->getPages();

            if ($pages === [] || count($pages) > self::MAX_PDF_PAGES || $document->hasObjectsByType('EmbeddedFile')) {
                throw new DocumentScreeningException('The PDF contains pages or attachments that cannot be screened.');
            }

            $parts = [];
            foreach ($pages as $index => $page) {
                $text = $this->clean($page->getText());

                if ($text !== '') {
                    $parts[] = ['heading' => 'Page '.($index + 1), 'text' => $text];
                }
            }

            return ['parts' => $this->withinTextLimit($parts), 'metadata' => $this->pdfMetadata($document->getDetails())];
        } catch (DocumentScreeningException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new DocumentScreeningException('The PDF could not be read for screening.', previous: $exception);
        }
    }

    /** @param array<mixed> $details */
    private function pdfMetadata(array $details): string
    {
        $metadata = '';
        array_walk_recursive($details, static function (mixed $value, int|string $key) use (&$metadata): void {
            if (is_string($value)) {
                // Check both property names and complete values, including multiline declarations.
                $metadata .= $key.': '.$value."\n".$value."\n";

                if (strlen($metadata) >= self::MAX_TEXT_CHARS) {
                    throw new DocumentScreeningException('PDF metadata exceeds the screening limit.');
                }
            }
        });

        return $metadata;
    }

    private function entry(ZipArchive $zip, string $name): ?string
    {
        $stat = $zip->statName($name);

        if ($stat === false || $stat['size'] > self::MAX_ENTRY_BYTES) {
            return null;
        }

        $contents = $zip->getFromName($name);

        return $contents === false ? null : $contents;
    }

    /**
     * @return list<array{heading: string, text: string}>|null
     */
    private function single(?string $text): ?array
    {
        return $text === null || trim($text) === '' ? null : [['heading' => 'Text', 'text' => $text]];
    }

    /**
     * One part per slide, in slide order.
     *
     * @return list<array{heading: string, text: string}>|null
     */
    private function slides(ZipArchive $zip): ?array
    {
        $slides = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);

            if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $name, $match) === 1) {
                $slides[(int) $match[1]] = $name;
            }
        }

        ksort($slides);
        $parts = [];

        foreach ($slides as $number => $name) {
            $text = $this->drawingText($this->entry($zip, $name));

            if ($text !== null && trim($text) !== '') {
                $parts[] = ['heading' => 'Slide '.$number, 'text' => $text];
            }
        }

        return $parts === [] ? null : $parts;
    }

    private function wordText(?string $xml): ?string
    {
        if ($xml === null) {
            return null;
        }

        $xml = preg_replace(['#<w:tab/>#', '#<w:br[^>]*/>#', '#</w:p>#'], ["\t", "\n", "\n\n"], $xml) ?? $xml;

        return $this->textNodes($xml, '#<w:t(?:\s[^>]*)?>(.*?)</w:t>|(\n\n|\n|\t)#s');
    }

    private function drawingText(?string $xml): ?string
    {
        if ($xml === null) {
            return null;
        }

        $xml = preg_replace('#</a:p>#', "\n", $xml) ?? $xml;

        return $this->textNodes($xml, '#<a:t(?:\s[^>]*)?>(.*?)</a:t>|(\n)#s');
    }

    private function sharedStrings(?string $xml): ?string
    {
        if ($xml === null) {
            return null;
        }

        $xml = preg_replace('#</si>#', "\n", $xml) ?? $xml;

        return $this->textNodes($xml, '#<t(?:\s[^>]*)?>(.*?)</t>|(\n)#s');
    }

    private function odfText(?string $xml): ?string
    {
        if ($xml === null) {
            return null;
        }

        $xml = preg_replace(['#<text:tab/>#', '#<text:line-break/>#', '#</text:(?:p|h)>#'], ["\t", "\n", "\n\n"], $xml) ?? $xml;
        $xml = preg_replace('#<[^>]+>#', '', $xml) ?? $xml;

        return $this->clean(html_entity_decode($xml, ENT_QUOTES | ENT_XML1, 'UTF-8'));
    }

    /**
     * The text captured by `$pattern` (group 1 a text node, group 2 a kept break), entity-decoded.
     */
    private function textNodes(string $xml, string $pattern): string
    {
        preg_match_all($pattern, $xml, $matches, PREG_SET_ORDER);
        $text = '';

        foreach ($matches as $match) {
            $text .= ($match[2] ?? '') !== '' ? $match[2] : html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
        }

        return $this->clean($text);
    }

    private function clean(string $text): string
    {
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
    }

    /**
     * @param  list<array{heading: string, text: string}>  $parts
     * @return list<array{heading: string, text: string}>
     */
    private function withinTextLimit(array $parts): array
    {
        $remaining = self::MAX_TEXT_CHARS;

        foreach ($parts as $part) {
            $remaining -= mb_strlen($part['text']);

            if ($remaining <= 0) {
                throw new DocumentScreeningException('Document text exceeds the screening limit.');
            }
        }

        return $parts;
    }
}
