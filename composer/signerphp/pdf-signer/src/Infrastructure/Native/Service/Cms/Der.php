<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Cms;

/** @internal */
final class Der
{
    public static function sequence(string $contents) : string
    {
        return self::tlv(0x30, $contents);
    }
    public static function set(string $contents) : string
    {
        return self::tlv(0x31, $contents);
    }
    public static function octetString(string $bytes) : string
    {
        return self::tlv(0x4, $bytes);
    }
    public static function null() : string
    {
        return "\x05\x00";
    }
    public static function utcTime(\DateTimeInterface $time) : string
    {
        return self::tlv(0x17, $time->setTimezone(new \DateTimeZone('UTC'))->format('ymdHis') . 'Z');
    }
    public static function objectIdentifier(string|array $oid) : string
    {
        $parts = \is_array($oid) ? \array_values($oid) : \explode('.', $oid);
        if (\count($parts) < 2) {
            throw new \InvalidArgumentException('OID must have at least two arcs.');
        }
        $bytes = self::base128((string) $parts[1], 40 * (int) $parts[0]);
        $count = \count($parts);
        for ($i = 2; $i < $count; $i++) {
            $bytes .= self::base128((string) $parts[$i]);
        }
        return self::tlv(0x6, $bytes);
    }
    /** The number stays in decimal digits because an arc can be larger than an int, as in the OIDs made from a UUID. */
    private static function base128(string $decimal, int $increment = 0) : string
    {
        $groups = [0];
        foreach (\str_split($decimal) as $digit) {
            $groups = self::multiplyAndAdd($groups, 10, (int) $digit);
        }
        $groups = self::multiplyAndAdd($groups, 1, $increment);
        $encoded = '';
        foreach ($groups as $position => $group) {
            $encoded = \chr($position === 0 ? $group : 0x80 | $group) . $encoded;
        }
        return $encoded;
    }
    /**
     * @param  list<int>  $groups  7 bits each, the lowest first
     * @return list<int>
     */
    private static function multiplyAndAdd(array $groups, int $factor, int $carry) : array
    {
        $result = [];
        foreach ($groups as $group) {
            $carry += $group * $factor;
            $result[] = $carry & 0x7f;
            $carry >>= 7;
        }
        if ($carry > 0) {
            $result[] = $carry;
        }
        return $result;
    }
    public static function algorithmIdentifier(string|array $oid, bool $withNullParameters = \true) : string
    {
        return self::sequence(self::objectIdentifier($oid) . ($withNullParameters ? self::null() : ''));
    }
    public static function contextSpecific(int $tag, string $contents, bool $constructed = \true) : string
    {
        $classTag = 0x80 | ($constructed ? 0x20 : 0) | $tag;
        return self::tlv($classTag, $contents);
    }
    public static function tlv(int $tag, string $value) : string
    {
        return \chr($tag) . self::length(\strlen($value)) . $value;
    }
    public static function length(int $length) : string
    {
        if ($length < 128) {
            return \chr($length);
        }
        $bytes = \ltrim(\pack('N', $length), "\x00");
        return \chr(0x80 | \strlen($bytes)) . $bytes;
    }
    /**
     * @return array{0: int, 1: string, 2: int} tag, value, next offset
     */
    public static function readTlv(string $der, int $offset = 0) : array
    {
        $tag = \ord($der[$offset]);
        $offset++;
        $first = \ord($der[$offset]);
        $offset++;
        if (($first & 0x80) === 0) {
            $length = $first;
        } else {
            $count = $first & 0x7f;
            $length = \unpack('N', \str_pad(\substr($der, $offset, $count), 4, "\x00", \STR_PAD_LEFT))[1];
            $offset += $count;
        }
        return [$tag, \substr($der, $offset, $length), $offset + $length];
    }
    /**
     * readTlv() with bounds checks: truncated or oversized input throws instead of being read past its end.
     *
     * @return array{0:int,1:string,2:int}
     */
    public static function readTlvStrict(string $der, int $offset = 0) : array
    {
        if ($offset + 2 > \strlen($der)) {
            throw new \UnexpectedValueException('Truncated DER.');
        }
        $first = \ord($der[$offset + 1]);
        $header = 2 + (($first & 0x80) === 0 ? 0 : $first & 0x7f);
        if (($first & 0x7f) > 4 && ($first & 0x80) !== 0) {
            throw new \UnexpectedValueException('Unsupported DER length.');
        }
        if ($offset + $header > \strlen($der)) {
            throw new \UnexpectedValueException('Truncated DER length.');
        }
        $tlv = self::readTlv($der, $offset);
        if ($tlv[2] > \strlen($der)) {
            throw new \UnexpectedValueException('DER value exceeds its container.');
        }
        return $tlv;
    }
}
