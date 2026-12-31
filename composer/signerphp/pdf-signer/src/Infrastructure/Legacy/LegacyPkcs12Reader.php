<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Legacy;

use OCA\Libresign\Vendor\phpseclib4\Crypt\RC2;
use OCA\Libresign\Vendor\phpseclib4\Crypt\TripleDES;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Cms\Asn1Node;
/**
 * Reads the narrow PKCS#12 SHA-1 PBE profile used by older certificate exports.
 * Use the native ASN.1 reader for structure, phpseclib for legacy decryption,
 * and OpenSSL for parsing the resulting unencrypted key and certificates.
 *
 * @internal
 */
final class LegacyPkcs12Reader
{
    private const DATA = '1.2.840.113549.1.7.1';
    private const ENCRYPTED_DATA = '1.2.840.113549.1.7.6';
    private const SHROUDED_KEY_BAG = '1.2.840.113549.1.12.10.1.2';
    private const CERT_BAG = '1.2.840.113549.1.12.10.1.3';
    private const X509_CERTIFICATE = '1.2.840.113549.1.9.22.1';
    private const MAX_SAFES = 8;
    private const MAX_BAGS = 32;
    /** @return array{cert: string, pkey: string, extracerts: list<string>}|null */
    public function read(
        #[\SensitiveParameter]
        string $content,
        #[\SensitiveParameter]
        string $password
    ): ?array
    {
        try {
            $budget = new Pkcs12ImportBudget();
            $authenticated = (new Pkcs12MacVerifier())->authenticate($content, $password, $budget);
            if ($authenticated === null) {
                return null;
            }
            $safes = Asn1Node::readExact($authenticated)->expectTag(Asn1Node::TAG_SEQUENCE)->children();
            if (count($safes) > self::MAX_SAFES) {
                return null;
            }
            $certificates = [];
            $privateKey = null;
            $bagCount = 0;
            foreach ($safes as $safe) {
                $decoded = $this->decodeSafe($safe, $password, $budget);
                foreach (Asn1Node::readExact($decoded)->expectTag(Asn1Node::TAG_SEQUENCE)->children() as $bag) {
                    if (++$bagCount > self::MAX_BAGS) {
                        return null;
                    }
                    $fields = $bag->expectTag(Asn1Node::TAG_SEQUENCE)->children();
                    if (count($fields) < 2 || count($fields) > 3 || isset($fields[2]) && $fields[2]->tag !== Asn1Node::TAG_SET) {
                        return null;
                    }
                    $value = self::unwrap($fields[1]);
                    switch ($fields[0]->oid()) {
                        case self::SHROUDED_KEY_BAG:
                            if ($privateKey !== null) {
                                return null;
                            }
                            $privateKey = $this->decodeKey($value, $password, $budget);
                            break;
                        case self::CERT_BAG:
                            $der = self::decodeCertificate($value);
                            $certificates[hash('sha256', $der)] = self::pem('CERTIFICATE', $der);
                            break;
                        default:
                            // No nested safe contents, arbitrary key formats or other bag types.
                            return null;
                    }
                }
            }
            if ($privateKey === null) {
                return null;
            }
            $key = @openssl_pkey_get_private($privateKey, '');
            if ($key === \false) {
                return null;
            }
            $leaf = null;
            $chain = [];
            foreach ($certificates as $certificate) {
                if (@openssl_x509_read($certificate) === \false) {
                    return null;
                }
                if (@openssl_x509_check_private_key($certificate, $key)) {
                    if ($leaf !== null) {
                        return null;
                    }
                    $leaf = $certificate;
                } else {
                    $chain[] = $certificate;
                }
            }
            return $leaf === null ? null : ['cert' => $leaf, 'pkey' => $privateKey, 'extracerts' => $chain];
        } catch (\Throwable) {
            // Parser/decryption errors must not expose archive or key material.
            return null;
        }
    }
    private static function unwrap(Asn1Node $node): Asn1Node
    {
        $children = $node->expectTag(0xa0)->children();
        if (count($children) !== 1) {
            throw new \UnexpectedValueException('Invalid PKCS#12 explicit wrapper.');
        }
        return $children[0];
    }
    private function decodeSafe(
        Asn1Node $safe,
        #[\SensitiveParameter]
        string $password,
        Pkcs12ImportBudget $budget
    ): string
    {
        $fields = $safe->expectTag(Asn1Node::TAG_SEQUENCE)->children();
        if (count($fields) !== 2) {
            throw new \UnexpectedValueException('Invalid PKCS#12 ContentInfo.');
        }
        $value = self::unwrap($fields[1]);
        $type = $fields[0]->oid();
        if ($type === self::DATA) {
            return self::octets($value);
        }
        if ($type !== self::ENCRYPTED_DATA) {
            throw new \UnexpectedValueException('Unsupported PKCS#12 ContentInfo.');
        }
        $fields = $value->expectTag(Asn1Node::TAG_SEQUENCE)->children();
        if (count($fields) !== 2 || $fields[0]->expectTag(Asn1Node::TAG_INTEGER)->content !== "\x00") {
            throw new \UnexpectedValueException('Unsupported PKCS#12 EncryptedData.');
        }
        $info = $fields[1]->expectTag(Asn1Node::TAG_SEQUENCE)->children();
        if (count($info) !== 3 || $info[0]->oid() !== self::DATA || ($info[2]->tag & ~0x20) !== 0x80) {
            throw new \UnexpectedValueException('Invalid PKCS#12 encrypted content.');
        }
        return $this->decrypt($info[1], $info[2]->octets(), $password, $budget);
    }
    private function decodeKey(
        Asn1Node $value,
        #[\SensitiveParameter]
        string $password,
        Pkcs12ImportBudget $budget
    ): string
    {
        $fields = $value->expectTag(Asn1Node::TAG_SEQUENCE)->children();
        if (count($fields) !== 2) {
            throw new \UnexpectedValueException('Invalid encrypted PKCS#8 key.');
        }
        $der = $this->decrypt($fields[0], self::octets($fields[1]), $password, $budget);
        $keyInfo = Asn1Node::readExact($der)->expectTag(Asn1Node::TAG_SEQUENCE)->children();
        if (count($keyInfo) < 3 || count($keyInfo) > 5 || !in_array($keyInfo[0]->expectTag(Asn1Node::TAG_INTEGER)->content, ["\x00", "\x01"], \true) || $keyInfo[1]->tag !== Asn1Node::TAG_SEQUENCE || $keyInfo[2]->tag !== Asn1Node::TAG_OCTET_STRING) {
            throw new \UnexpectedValueException('Expected an unencrypted PKCS#8 private key.');
        }
        return self::pem('PRIVATE KEY', $der);
    }
    private static function decodeCertificate(Asn1Node $value): string
    {
        $fields = $value->expectTag(Asn1Node::TAG_SEQUENCE)->children();
        if (count($fields) !== 2 || $fields[0]->oid() !== self::X509_CERTIFICATE) {
            throw new \UnexpectedValueException('Unsupported PKCS#12 certificate bag.');
        }
        return self::octets(self::unwrap($fields[1]));
    }
    private static function octets(Asn1Node $node): string
    {
        if (($node->tag & ~0x20) !== Asn1Node::TAG_OCTET_STRING) {
            throw new \UnexpectedValueException('Expected a PKCS#12 OCTET STRING.');
        }
        return $node->octets();
    }
    private function decrypt(
        Asn1Node $identifier,
        #[\SensitiveParameter]
        string $ciphertext,
        #[\SensitiveParameter]
        string $password,
        Pkcs12ImportBudget $budget
    ): string
    {
        $fields = $identifier->expectTag(Asn1Node::TAG_SEQUENCE)->children();
        if (count($fields) !== 2) {
            throw new \UnexpectedValueException('Invalid PKCS#12 PBE identifier.');
        }
        $oid = $fields[0]->oid();
        [$cipher, $bits, $blocks] = match ($oid) {
            '1.2.840.113549.1.12.1.3' => [new TripleDES('cbc'), 192, 3],
            '1.2.840.113549.1.12.1.4' => [new TripleDES('cbc'), 128, 2],
            '1.2.840.113549.1.12.1.5' => [new RC2('cbc'), 128, 2],
            '1.2.840.113549.1.12.1.6' => [new RC2('cbc'), 40, 2],
            default => throw new \UnexpectedValueException('Unsupported legacy PKCS#12 PBE algorithm.'),
        };
        $parameters = $fields[1]->expectTag(Asn1Node::TAG_SEQUENCE)->children();
        if (count($parameters) !== 2) {
            throw new \UnexpectedValueException('Invalid legacy PKCS#12 PBE parameters.');
        }
        $salt = $parameters[0]->expectTag(Asn1Node::TAG_OCTET_STRING)->content;
        if ($salt === '' || strlen($salt) > 64 || $ciphertext === '' || strlen($ciphertext) % 8 !== 0) {
            throw new \UnexpectedValueException('Invalid legacy PKCS#12 PBE salt or ciphertext.');
        }
        // SHA-1 takes one 20-byte hash block for the IV and one or two for the key.
        // Charge every derivation, including the MAC, against the same archive budget.
        $iterations = $budget->reserve($parameters[1], $blocks);
        $cipher->setKeyLength($bits);
        $cipher->setPassword($password, 'pkcs12', 'sha1', $salt, $iterations);
        return $cipher->decrypt($ciphertext);
    }
    private static function pem(
        string $type,
        #[\SensitiveParameter]
        string $der
    ): string
    {
        return "-----BEGIN {$type}-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END {$type}-----\n";
    }
}
