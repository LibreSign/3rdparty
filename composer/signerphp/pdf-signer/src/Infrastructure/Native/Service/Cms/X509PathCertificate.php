<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Cms;

/**
 * The fields of an X.509 certificate that certification path validation needs, decoded straight
 * from the DER so the result does not depend on how the local OpenSSL build formats them.
 * @internal
 */
final readonly class X509PathCertificate
{
    private const OID_SUBJECT_KEY_IDENTIFIER = '2.5.29.14';
    private const OID_KEY_USAGE = '2.5.29.15';
    private const OID_BASIC_CONSTRAINTS = '2.5.29.19';
    private const OID_AUTHORITY_KEY_IDENTIFIER = '2.5.29.35';
    /**
     * Extensions that may be critical without changing the path validation outcome here: the ones
     * this class decodes, names and distribution/access points, certificatePolicies (no initial
     * explicit policy is required and policy constraints are rejected below, so RFC 5280 policy
     * processing cannot invalidate the path) and extKeyUsage (not part of RFC 5280 path
     * processing; usage purposes, such as RFC 3161 timeStamping, are checked by the callers).
     */
    private const RECOGNIZED_EXTENSIONS = [
        self::OID_SUBJECT_KEY_IDENTIFIER,
        self::OID_KEY_USAGE,
        '2.5.29.17',
        // subjectAltName
        '2.5.29.18',
        // issuerAltName
        self::OID_BASIC_CONSTRAINTS,
        '2.5.29.31',
        // cRLDistributionPoints
        '2.5.29.32',
        // certificatePolicies
        self::OID_AUTHORITY_KEY_IDENTIFIER,
        '2.5.29.37',
        // extKeyUsage
        '1.3.6.1.5.5.7.1.1',
    ];
    /**
     * Constraints on the certificates below a CA that this validator does not enforce. Ignoring
     * them would accept paths they forbid, so a certificate carrying one is rejected whether or
     * not the extension is marked critical (fail closed).
     */
    private const UNSUPPORTED_CONSTRAINTS = ['2.5.29.30' => 'nameConstraints', '2.5.29.33' => 'policyMappings', '2.5.29.36' => 'policyConstraints', '2.5.29.54' => 'inhibitAnyPolicy'];
    /**
     * Signature algorithms with a digest below OpenSSL's default security level (80 bits):
     * MD2, MD4, MD5 and SHA-1 with RSA, DSA or ECDSA.
     */
    private const WEAK_SIGNATURE_ALGORITHMS = ['1.2.840.113549.1.1.2', '1.2.840.113549.1.1.3', '1.2.840.113549.1.1.4', '1.2.840.113549.1.1.5', '1.3.14.3.2.29', '1.2.840.10040.4.3', '1.2.840.10045.4.1'];
    /** RSASSA-PSS (RFC 4055): the digest is named in the parameters, not in the OID. */
    private const OID_RSASSA_PSS = '1.2.840.113549.1.1.10';
    private const OID_SHA1 = '1.3.14.3.2.26';
    /** MD2, MD4, MD5 and SHA-1 as RSASSA-PSS hashAlgorithm. */
    private const WEAK_PSS_DIGESTS = ['1.2.840.113549.2.2', '1.2.840.113549.2.4', '1.2.840.113549.2.5', self::OID_SHA1];
    /**
     * Directory string types whose values are compared after canonicalization, as OpenSSL does:
     * UTF8String, PrintableString, TeletexString, IA5String, VisibleString, UniversalString, BMPString.
     */
    private const CANONICAL_STRING_TYPES = [0xc, 0x13, 0x14, 0x16, 0x1a, 0x1c, 0x1e];
    /** Issuer name in the canonical form of canonicalName(). */
    public string $issuerCanonical;
    /** Subject name in the canonical form of canonicalName(). */
    public string $subjectCanonical;
    /**
     * @param  list<string>  $unrecognizedCriticalExtensions  dotted OIDs
     * @param  list<string>  $unsupportedConstraints  names of constraint extensions that are not enforced
     */
    public function __construct(public string $der, public string $pem, public int $version, public string $issuerDer, public string $subjectDer, public string $subjectPublicKeyInfoDer, public int $notBefore, public int $notAfter, public ?bool $isCa, public ?int $pathLength, public ?bool $keyCertSign, public ?string $subjectKeyIdentifier, public ?string $authorityKeyIdentifier, public array $unrecognizedCriticalExtensions, public array $unsupportedConstraints = [], public string $signatureAlgorithmOid = '', public string $signatureAlgorithmParameters = '')
    {
        $this->issuerCanonical = self::canonicalName($issuerDer);
        $this->subjectCanonical = self::canonicalName($subjectDer);
    }
    /**
     * A comparable form of a DER Name, following OpenSSL's x509_name_canon(): each attribute value
     * of a directory string type is converted to UTF-8, trimmed, has internal whitespace runs
     * collapsed to one space and is ASCII-lowercased, then re-encoded as a UTF8String; values of
     * other types are kept byte for byte. Each RDN is re-encoded as a DER SET OF (sorted), and the
     * RDNs are concatenated without the outer SEQUENCE. A Name that cannot be read maps to a form
     * that only matches the same bytes.
     */
    public static function canonicalName(string $nameDer) : string
    {
        try {
            [$tag, $rdns, $end] = Der::readTlvStrict($nameDer);
            if ($tag !== 0x30 || $end !== \strlen($nameDer)) {
                throw new \UnexpectedValueException('Name is not a SEQUENCE.');
            }
            $canonical = '';
            $offset = 0;
            while ($offset < \strlen($rdns)) {
                [$setTag, $set, $offset] = Der::readTlvStrict($rdns, $offset);
                if ($setTag !== 0x31) {
                    throw new \UnexpectedValueException('RDN is not a SET.');
                }
                $attributes = [];
                $setOffset = 0;
                while ($setOffset < \strlen($set)) {
                    [$attributeTag, $attribute, $setOffset] = Der::readTlvStrict($set, $setOffset);
                    [$oidTag, , $valueOffset] = Der::readTlvStrict($attribute);
                    [$valueTag, $value, $valueEnd] = Der::readTlvStrict($attribute, $valueOffset);
                    if ($attributeTag !== 0x30 || $oidTag !== 0x6 || $valueEnd !== \strlen($attribute)) {
                        throw new \UnexpectedValueException('Malformed AttributeTypeAndValue.');
                    }
                    $attributes[] = Der::sequence(\substr($attribute, 0, $valueOffset) . (\in_array($valueTag, self::CANONICAL_STRING_TYPES, \true) ? Der::tlv(0xc, self::canonicalString($valueTag, $value)) : \substr($attribute, $valueOffset)));
                }
                \sort($attributes, \SORT_STRING);
                $canonical .= Der::set(\implode('', $attributes));
            }
            return $canonical;
        } catch (\UnexpectedValueException) {
            // Canonical forms start with a SET tag (0x31) or are empty, so this never collides with one.
            return "\xff" . $nameDer;
        }
    }
    /**
     * Decodes a DER certificate, or returns null when it is not a well-formed X.509 certificate.
     */
    public static function fromDer(string $der) : ?self
    {
        try {
            [$tag, $certificate, $end] = Der::readTlvStrict($der);
            if ($tag !== 0x30 || $end !== \strlen($der)) {
                return null;
            }
            [$tbsTag, $tbs, $tbsEnd] = Der::readTlvStrict($certificate);
            [$algorithmTag, $algorithm] = Der::readTlvStrict($certificate, $tbsEnd);
            [$oidTag, $signatureAlgorithm, $oidEnd] = Der::readTlvStrict($algorithm);
            if ($tbsTag !== 0x30 || $algorithmTag !== 0x30 || $oidTag !== 0x6) {
                return null;
            }
            $version = 1;
            $offset = 0;
            [$tag, $value, $next] = Der::readTlvStrict($tbs, $offset);
            if ($tag === 0xa0) {
                [$versionTag, $versionInteger] = Der::readTlvStrict($value);
                // Version is v1(0), v2(1) or v3(2): a one-octet INTEGER.
                if ($versionTag !== 0x2 || \strlen($versionInteger) !== 1 || \ord($versionInteger) > 2) {
                    return null;
                }
                $version = \ord($versionInteger) + 1;
                $offset = $next;
            }
            $fields = [];
            for ($index = 0; $index < 6; $index++) {
                [$tag, $value, $next] = Der::readTlvStrict($tbs, $offset);
                $fields[] = [$tag, $value, \substr($tbs, $offset, $next - $offset)];
                $offset = $next;
            }
            // serialNumber, signature, issuer, validity, subject, subjectPublicKeyInfo
            if ($fields[0][0] !== 0x2 || $fields[2][0] !== 0x30 || $fields[3][0] !== 0x30 || $fields[4][0] !== 0x30 || $fields[5][0] !== 0x30) {
                return null;
            }
            [$notBeforeTag, $notBeforeValue, $notBeforeEnd] = Der::readTlvStrict($fields[3][1]);
            [$notAfterTag, $notAfterValue] = Der::readTlvStrict($fields[3][1], $notBeforeEnd);
            $notBefore = self::parseTime($notBeforeTag, $notBeforeValue);
            $notAfter = self::parseTime($notAfterTag, $notAfterValue);
            if ($notBefore === null || $notAfter === null) {
                return null;
            }
            $extensions = [];
            while ($offset < \strlen($tbs)) {
                [$tag, $value, $offset] = Der::readTlvStrict($tbs, $offset);
                if ($tag === 0xa3) {
                    $extensions = self::readExtensions($value);
                }
            }
        } catch (\Throwable) {
            return null;
        }
        $isCa = null;
        $pathLength = null;
        $keyCertSign = null;
        $subjectKeyIdentifier = null;
        $authorityKeyIdentifier = null;
        $unrecognized = [];
        $unsupported = [];
        try {
            foreach ($extensions as [$oid, $critical, $value]) {
                match ($oid) {
                    self::OID_BASIC_CONSTRAINTS => [$isCa, $pathLength] = self::basicConstraints($value),
                    self::OID_KEY_USAGE => $keyCertSign = self::keyCertSign($value),
                    self::OID_SUBJECT_KEY_IDENTIFIER => $subjectKeyIdentifier = self::octetString($value),
                    self::OID_AUTHORITY_KEY_IDENTIFIER => $authorityKeyIdentifier = self::authorityKeyIdentifier($value),
                    default => null,
                };
                if (isset(self::UNSUPPORTED_CONSTRAINTS[$oid])) {
                    $unsupported[] = self::UNSUPPORTED_CONSTRAINTS[$oid];
                } elseif ($critical && !\in_array($oid, self::RECOGNIZED_EXTENSIONS, \true)) {
                    $unrecognized[] = $oid;
                }
            }
        } catch (\Throwable) {
            return null;
        }
        return new self(der: $der, pem: "-----BEGIN CERTIFICATE-----\n" . \chunk_split(\base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n", version: $version, issuerDer: $fields[2][2], subjectDer: $fields[4][2], subjectPublicKeyInfoDer: $fields[5][2], notBefore: $notBefore, notAfter: $notAfter, isCa: $isCa, pathLength: $pathLength, keyCertSign: $keyCertSign, subjectKeyIdentifier: $subjectKeyIdentifier, authorityKeyIdentifier: $authorityKeyIdentifier, unrecognizedCriticalExtensions: $unrecognized, unsupportedConstraints: $unsupported, signatureAlgorithmOid: self::dottedOid($signatureAlgorithm), signatureAlgorithmParameters: \substr($algorithm, $oidEnd));
    }
    public function isSelfIssued() : bool
    {
        return $this->issuerDer === $this->subjectDer || $this->issuerCanonical === $this->subjectCanonical;
    }
    /**
     * Whether this certificate's issuer name matches the subject name of $issuer (byte-equal DER
     * or equal canonical forms).
     */
    public function hasIssuerName(self $issuer) : bool
    {
        return $this->issuerDer === $issuer->subjectDer || $this->issuerCanonical === $issuer->subjectCanonical;
    }
    /**
     * Same subject and same public key: two encodings of the same CA (e.g. a re-issued root).
     */
    public function hasSameIdentityAs(self $other) : bool
    {
        return $this->subjectPublicKeyInfoDer === $other->subjectPublicKeyInfoDer && ($this->subjectDer === $other->subjectDer || $this->subjectCanonical === $other->subjectCanonical);
    }
    /**
     * Whether the signature uses a digest below OpenSSL's default security level. For RSASSA-PSS
     * the digest is the hashAlgorithm of the parameters (SHA-1 when absent, RFC 4055); missing or
     * unreadable parameters count as weak.
     */
    public function hasWeakSignatureAlgorithm() : bool
    {
        if ($this->signatureAlgorithmOid === self::OID_RSASSA_PSS) {
            $digest = self::pssHashAlgorithm($this->signatureAlgorithmParameters);
            return $digest === null || \in_array($digest, self::WEAK_PSS_DIGESTS, \true);
        }
        return \in_array($this->signatureAlgorithmOid, self::WEAK_SIGNATURE_ALGORITHMS, \true);
    }
    /**
     * Whether the public key is below OpenSSL's default security level (80 bits): RSA, DSA or DH
     * under 1024 bits, EC under 160 bits. Other key types (EdDSA) and unreadable keys are left to the signature check.
     */
    public function hasWeakPublicKey() : bool
    {
        $key = @\openssl_pkey_get_public($this->pem);
        $details = $key === \false ? \false : \openssl_pkey_get_details($key);
        if (!\is_array($details)) {
            return \false;
        }
        $bits = (int) ($details['bits'] ?? 0);
        return match ($details['type'] ?? null) {
            \OPENSSL_KEYTYPE_RSA, \OPENSSL_KEYTYPE_DSA, \OPENSSL_KEYTYPE_DH => $bits < 1024,
            \OPENSSL_KEYTYPE_EC => $bits < 160,
            default => \false,
        };
    }
    public function subjectName() : string
    {
        $parsed = @\openssl_x509_parse($this->pem);
        $name = \is_array($parsed) ? $parsed['name'] ?? null : null;
        return \is_string($name) && $name !== '' ? $name : '(unnamed certificate)';
    }
    /**
     * The value of a directory string as UTF-8, trimmed, with whitespace runs collapsed to one
     * space and ASCII letters lowercased (OpenSSL's asn1_string_canon()).
     */
    private static function canonicalString(int $tag, string $value) : string
    {
        $utf8 = match ($tag) {
            0x14 => self::codePointsToUtf8(\array_map('ord', \str_split($value))),
            0x1c => self::codePointsToUtf8(self::unpackUnits($value, 4)),
            0x1e => self::codePointsToUtf8(self::utf16Units(self::unpackUnits($value, 2))),
            default => $value,
        };
        if (\preg_match('//u', $utf8) !== 1) {
            throw new \UnexpectedValueException('Directory string is not valid text.');
        }
        $whitespace = " \t\n\v\f\r";
        return \strtolower((string) \preg_replace('/[\\x09-\\x0D ]+/', ' ', \trim($utf8, $whitespace)));
    }
    /**
     * Big-endian code units of $size bytes.
     *
     * @return list<int>
     */
    private static function unpackUnits(string $value, int $size) : array
    {
        if (\strlen($value) % $size !== 0) {
            throw new \UnexpectedValueException('Truncated multi-byte string.');
        }
        $units = [];
        foreach (\str_split($value, $size) as $unit) {
            $units[] = (int) \hexdec(\bin2hex($unit));
        }
        return $units;
    }
    /**
     * Code points of UTF-16 code units, combining surrogate pairs.
     *
     * @param  list<int>  $units
     * @return list<int>
     */
    private static function utf16Units(array $units) : array
    {
        $codePoints = [];
        $count = \count($units);
        for ($index = 0; $index < $count; $index++) {
            $unit = $units[$index];
            if ($unit >= 0xd800 && $unit <= 0xdbff && $index + 1 < $count && $units[$index + 1] >= 0xdc00 && $units[$index + 1] <= 0xdfff) {
                $unit = 0x10000 + ($unit - 0xd800 << 10) + ($units[++$index] - 0xdc00);
            }
            $codePoints[] = $unit;
        }
        return $codePoints;
    }
    /**
     * @param  list<int>  $codePoints
     */
    private static function codePointsToUtf8(array $codePoints) : string
    {
        $utf8 = '';
        foreach ($codePoints as $codePoint) {
            if ($codePoint > 0x10ffff || $codePoint >= 0xd800 && $codePoint <= 0xdfff) {
                throw new \UnexpectedValueException('Invalid code point.');
            }
            $utf8 .= match (\true) {
                $codePoint < 0x80 => \chr($codePoint),
                $codePoint < 0x800 => \chr(0xc0 | $codePoint >> 6) . \chr(0x80 | $codePoint & 0x3f),
                $codePoint < 0x10000 => \chr(0xe0 | $codePoint >> 12) . \chr(0x80 | $codePoint >> 6 & 0x3f) . \chr(0x80 | $codePoint & 0x3f),
                default => \chr(0xf0 | $codePoint >> 18) . \chr(0x80 | $codePoint >> 12 & 0x3f) . \chr(0x80 | $codePoint >> 6 & 0x3f) . \chr(0x80 | $codePoint & 0x3f),
            };
        }
        return $utf8;
    }
    private static function parseTime(int $tag, string $value) : ?int
    {
        if ($tag === 0x17 && \preg_match('/^(\\d{2})(\\d{10})Z$/', $value, $match) === 1) {
            $year = (int) $match[1];
            $value = ($year < 50 ? '20' : '19') . $match[1] . $match[2];
        } elseif ($tag === 0x18 && \preg_match('/^(\\d{14})(?:\\.\\d+)?Z$/', $value, $match) === 1) {
            $value = $match[1];
        } else {
            return null;
        }
        $time = \DateTimeImmutable::createFromFormat('!YmdHis', $value, new \DateTimeZone('UTC'));
        // createFromFormat() silently rolls invalid dates over (Feb 30 -> Mar 2): reject anything
        // that does not read back as exactly the encoded value.
        return $time !== \false && $time->format('YmdHis') === $value ? $time->getTimestamp() : null;
    }
    /**
     * @return list<array{0:string,1:bool,2:string}> OID, critical, extnValue contents
     */
    private static function readExtensions(string $explicit) : array
    {
        [, $sequence] = Der::readTlvStrict($explicit);
        $extensions = [];
        $offset = 0;
        while ($offset < \strlen($sequence)) {
            [, $extension, $offset] = Der::readTlvStrict($sequence, $offset);
            [$oidTag, $oid, $next] = Der::readTlvStrict($extension);
            if ($oidTag !== 0x6) {
                throw new \UnexpectedValueException('Extension without OID.');
            }
            [$tag, $value, $next] = Der::readTlvStrict($extension, $next);
            $critical = \false;
            if ($tag === 0x1) {
                $critical = $value !== "\x00";
                [$tag, $value] = Der::readTlvStrict($extension, $next);
            }
            if ($tag !== 0x4) {
                throw new \UnexpectedValueException('Extension value is not an OCTET STRING.');
            }
            $extensions[] = [self::dottedOid($oid), $critical, $value];
        }
        return $extensions;
    }
    private static function dottedOid(string $bytes) : string
    {
        $arcs = [];
        $value = 0;
        $length = \strlen($bytes);
        for ($i = 0; $i < $length; $i++) {
            $byte = \ord($bytes[$i]);
            $value = $value << 7 | $byte & 0x7f;
            if (($byte & 0x80) === 0) {
                $arcs[] = $value;
                $value = 0;
            }
        }
        $first = \array_shift($arcs) ?? 0;
        $prefix = $first < 80 ? [\intdiv($first, 40), $first % 40] : [2, $first - 80];
        return \implode('.', [...$prefix, ...$arcs]);
    }
    /**
     * The hashAlgorithm OID of RSASSA-PSS-params ::= SEQUENCE { hashAlgorithm [0] DEFAULT sha1,
     * maskGenAlgorithm [1], saltLength [2], trailerField [3] }, or null when $parameters is not
     * exactly one such SEQUENCE.
     */
    private static function pssHashAlgorithm(string $parameters) : ?string
    {
        try {
            [$tag, $sequence, $end] = Der::readTlvStrict($parameters);
            if ($tag !== 0x30 || $end !== \strlen($parameters)) {
                return null;
            }
            if ($sequence === '') {
                return self::OID_SHA1;
            }
            [$tag, $explicit] = Der::readTlvStrict($sequence);
            if ($tag !== 0xa0) {
                return self::OID_SHA1;
            }
            [$algorithmTag, $algorithm] = Der::readTlvStrict($explicit);
            [$oidTag, $oid] = Der::readTlvStrict($algorithm);
            return $algorithmTag === 0x30 && $oidTag === 0x6 ? self::dottedOid($oid) : null;
        } catch (\Throwable) {
            return null;
        }
    }
    /**
     * @return array{0:bool,1:?int}
     */
    private static function basicConstraints(string $value) : array
    {
        [, $sequence] = Der::readTlvStrict($value);
        $isCa = \false;
        $pathLength = null;
        $offset = 0;
        while ($offset < \strlen($sequence)) {
            [$tag, $field, $offset] = Der::readTlvStrict($sequence, $offset);
            if ($tag === 0x1) {
                $isCa = $field !== "\x00";
            } elseif ($tag === 0x2) {
                $pathLength = (int) \hexdec(\bin2hex($field));
            }
        }
        return [$isCa, $pathLength];
    }
    private static function keyCertSign(string $value) : bool
    {
        [$tag, $bits] = Der::readTlvStrict($value);
        if ($tag !== 0x3) {
            throw new \UnexpectedValueException('keyUsage is not a BIT STRING.');
        }
        // Bit 5 (keyCertSign) of the first content byte, after the unused-bits count.
        return \strlen($bits) > 1 && (\ord($bits[1]) & 0x4) !== 0;
    }
    private static function octetString(string $value) : string
    {
        [, $bytes] = Der::readTlvStrict($value);
        return $bytes;
    }
    private static function authorityKeyIdentifier(string $value) : ?string
    {
        [, $sequence] = Der::readTlvStrict($value);
        $offset = 0;
        while ($offset < \strlen($sequence)) {
            [$tag, $field, $offset] = Der::readTlvStrict($sequence, $offset);
            if ($tag === 0x80) {
                return $field;
            }
        }
        return null;
    }
}
