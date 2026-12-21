<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Encryption;

/**
 * Cross-reference table sections (ISO 32000-2 §7.5.4).
 * @internal
 */
final class PdfCrossReferenceTable
{
    /**
     * The table of a file written in a single revision: one subsection from object 0 up to the highest
     * object number, with a free entry for every absent number, as ISO 32000-2 §7.5.4 requires of a
     * file that was never incrementally updated. Absent numbers are not linked into the free list, so
     * they carry generation 65535 (never reused).
     *
     * @param  array<int, array{0:int,1:int}>  $offsets  object number => [byte offset, generation]
     */
    public static function complete(array $offsets) : string
    {
        $size = ($offsets === [] ? 0 : \max(\array_keys($offsets))) + 1;
        $lines = ['0000000000 65535 f'];
        for ($number = 1; $number < $size; $number++) {
            $lines[] = isset($offsets[$number]) ? \sprintf('%010d %05d n', $offsets[$number][0], $offsets[$number][1]) : '0000000000 65535 f';
        }
        return "xref\n0 " . $size . "\n" . \implode("\r\n", $lines) . "\r\n";
    }
    /**
     * A complete table that lists only the head of the free list (object 0) and the in-use objects, one
     * subsection per run of consecutive numbers, so its size does not depend on how sparse the object
     * numbers are. Not conforming for a file written out: used only for the clear mirror of an encrypted
     * document, an internal input that never leaves the process.
     *
     * @param  array<int, array{0:int,1:int}>  $offsets  object number => [byte offset, generation]
     */
    public static function sparseForClearMirror(array $offsets) : string
    {
        return "xref\n0 1\n0000000000 65535 f\r\n" . self::subsections($offsets);
    }
    /**
     * The table of an incremental update: only the objects it adds or changes.
     *
     * @param  array<int, array{0:int,1:int}>  $offsets  object number => [byte offset, generation]
     */
    public static function update(array $offsets) : string
    {
        return "xref\n" . self::subsections($offsets);
    }
    /**
     * @param  array<int, array{0:int,1:int}>  $offsets
     */
    private static function subsections(array $offsets) : string
    {
        \ksort($offsets);
        $sections = '';
        $run = [];
        $previous = null;
        foreach ($offsets as $number => $entry) {
            if ($previous !== null && $number !== $previous + 1) {
                $sections .= self::subsection($run);
                $run = [];
            }
            $run[$number] = $entry;
            $previous = $number;
        }
        return $run === [] ? $sections : $sections . self::subsection($run);
    }
    /**
     * @param  array<int, array{0:int,1:int}>  $run  consecutive object numbers
     */
    private static function subsection(array $run) : string
    {
        $lines = (int) \array_key_first($run) . ' ' . \count($run) . "\n";
        foreach ($run as [$offset, $generation]) {
            $lines .= \sprintf('%010d %05d n', $offset, $generation) . "\r\n";
        }
        return $lines;
    }
}
