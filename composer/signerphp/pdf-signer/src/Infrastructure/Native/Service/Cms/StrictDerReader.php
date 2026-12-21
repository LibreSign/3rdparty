<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Cms;

/**
 * Reads DER (X.690 §10) and refuses anything that is only valid BER: indefinite lengths,
 * non-minimal length encodings, high-tag-number tags, elements running past their container
 * and trailing bytes after a complete element. Every violation throws UnexpectedValueException.
 * @internal
 */
final class StrictDerReader
{
    /**
     * Reads the single element that must span all of $der.
     *
     * @return array{0:int,1:string} tag, value
     */
    public static function readExact(string $der) : array
    {
        [$tag, $value, $next] = self::read($der);
        if ($next !== \strlen($der)) {
            throw new \UnexpectedValueException('Trailing bytes after DER element.');
        }
        return [$tag, $value];
    }
    /**
     * Reads the consecutive elements that must fill all of $contents (a constructed value). With
     * $max, reading stops with an error as soon as one more element is found, so a hostile value
     * made of many tiny elements cannot be expanded into a large array.
     *
     * @return list<array{0:int,1:string,2:string}> tag, value and the element's full encoding
     */
    public static function children(string $contents, ?int $max = null) : array
    {
        $children = [];
        $offset = 0;
        while ($offset < \strlen($contents)) {
            if ($max !== null && \count($children) >= $max) {
                throw new \UnexpectedValueException(\sprintf('DER value has more than %d elements.', $max));
            }
            [$tag, $value, $next] = self::read($contents, $offset);
            $children[] = [$tag, $value, \substr($contents, $offset, $next - $offset)];
            $offset = $next;
        }
        return $children;
    }
    /**
     * Whether $contents is a valid DER INTEGER value (X.690 §8.3.2): at least one octet, and no
     * redundant leading octet (0x00 before an octet below 0x80, or 0xFF before one of 0x80 or more).
     */
    public static function isInteger(string $contents) : bool
    {
        if ($contents === '') {
            return \false;
        }
        if (\strlen($contents) === 1) {
            return \true;
        }
        $first = \ord($contents[0]);
        $second = \ord($contents[1]);
        return !($first === 0x0 && $second < 0x80 || $first === 0xff && $second >= 0x80);
    }
    /**
     * @return array{0:int,1:string,2:int} tag, value, offset after the element
     */
    public static function read(string $der, int $offset = 0) : array
    {
        $size = \strlen($der);
        if ($offset + 2 > $size) {
            throw new \UnexpectedValueException('Truncated DER element.');
        }
        $tag = \ord($der[$offset]);
        if (($tag & 0x1f) === 0x1f) {
            throw new \UnexpectedValueException('Unsupported DER high-tag-number form.');
        }
        $first = \ord($der[$offset + 1]);
        $offset += 2;
        if ($first < 0x80) {
            $length = $first;
        } else {
            $count = $first & 0x7f;
            if ($count === 0) {
                throw new \UnexpectedValueException('Indefinite length is not allowed in DER.');
            }
            if ($count > 4) {
                throw new \UnexpectedValueException('Unsupported DER length.');
            }
            if ($offset + $count > $size) {
                throw new \UnexpectedValueException('Truncated DER length.');
            }
            $lengthBytes = \substr($der, $offset, $count);
            $length = (int) \hexdec(\bin2hex($lengthBytes));
            if ($lengthBytes[0] === "\x00" || $length < 0x80) {
                throw new \UnexpectedValueException('Non-minimal DER length.');
            }
            $offset += $count;
        }
        if ($length > $size - $offset) {
            throw new \UnexpectedValueException('DER value exceeds its container.');
        }
        return [$tag, \substr($der, $offset, $length), $offset + $length];
    }
}
