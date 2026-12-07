<?php

declare(strict_types=1);

namespace Tests\Support;

final class PdfFixture
{
    /**
     * A minimal, valid PDF with one line of text per page.
     *
     * @param  list<string>  $lines
     */
    public static function withPages(array $lines, ?string $infoDictionary = null, ?string $embeddedText = null): string
    {
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>'];
        $kids = [];
        $pageObjects = [];

        foreach ($lines as $index => $line) {
            $pageNumber = 4 + $index * 2;
            $kids[] = $pageNumber.' 0 R';
            $stream = 'BT /F1 18 Tf 40 700 Td ('.$line.') Tj ET';
            $pageObjects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents '.($pageNumber + 1).' 0 R >>';
            $pageObjects[] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
        }

        $objects[] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($lines).' >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects = [...$objects, ...$pageObjects];

        if ($embeddedText !== null) {
            $stream = gzcompress($embeddedText);
            $streamNumber = count($objects) + 1;
            $fileNumber = $streamNumber + 1;
            $objects[0] = '<< /Type /Catalog /Pages 2 0 R /Names << /EmbeddedFiles << /Names [(memo.txt) '.$fileNumber.' 0 R] >> >> >>';
            $objects[] = '<< /Type /EmbeddedFile /Filter /FlateDecode /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
            $objects[] = '<< /Type /Filespec /F (memo.txt) /EF << /F '.$streamNumber.' 0 R >> >>';
        }

        $infoReference = '';
        if ($infoDictionary !== null) {
            $objects[] = '<< '.$infoDictionary.' >>';
            $infoReference = ' /Info '.count($objects).' 0 R';
        }

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $number => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($number + 1)." 0 obj\n".$object."\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1).' /Root 1 0 R'.$infoReference." >>\nstartxref\n".$xref."\n%%EOF\n";
    }
}
