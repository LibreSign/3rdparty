<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Legacy;

use OCA\Libresign\Vendor\phpseclib4\Crypt\Hash;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Cms\Asn1Node;
/**
 * Authenticates the original PKCS#12 AuthenticatedSafe octets before the
 * compatibility decoder opens any encrypted bags.
 *
 * @internal
 */
final class Pkcs12MacVerifier
{
    private const HASHES = ['1.3.14.3.2.26' => 'sha1', '2.16.840.1.101.3.4.2.4' => 'sha224', '2.16.840.1.101.3.4.2.1' => 'sha256', '2.16.840.1.101.3.4.2.2' => 'sha384', '2.16.840.1.101.3.4.2.3' => 'sha512'];
    public function authenticate(
        #[\SensitiveParameter]
        string $content,
        #[\SensitiveParameter]
        string $password,
        Pkcs12ImportBudget $budget
    ): ?string
    {
        // phpseclib 4.0's PKCS#12 KDF handles byte-oriented passwords and
        // one repeated block. Fail closed outside that supported input range.
        if (strlen($content) > Pkcs12ImportBudget::MAX_ARCHIVE_BYTES || strlen($password) > 31 || preg_match('/[^\x01-\x7f]/', $password) !== 0) {
            return null;
        }
        try {
            $pfx = Asn1Node::readExact($content)->expectTag(Asn1Node::TAG_SEQUENCE)->children();
            if (count($pfx) !== 3 || $pfx[0]->expectTag(Asn1Node::TAG_INTEGER)->content !== "\x03") {
                return null;
            }
            $authSafe = $pfx[1]->expectTag(Asn1Node::TAG_SEQUENCE)->children();
            if (count($authSafe) !== 2 || $authSafe[0]->oid() !== '1.2.840.113549.1.7.1') {
                return null;
            }
            $octets = $authSafe[1]->expectTag(0xa0)->children();
            if (count($octets) !== 1 || ($octets[0]->tag & ~0x20) !== Asn1Node::TAG_OCTET_STRING) {
                return null;
            }
            $mac = $pfx[2]->expectTag(Asn1Node::TAG_SEQUENCE)->children();
            if (count($mac) < 2 || count($mac) > 3) {
                return null;
            }
            $digest = $mac[0]->expectTag(Asn1Node::TAG_SEQUENCE)->children();
            if (count($digest) !== 2) {
                return null;
            }
            $algorithm = $digest[0]->expectTag(Asn1Node::TAG_SEQUENCE)->children();
            if (count($algorithm) < 1 || count($algorithm) > 2 || isset($algorithm[1]) && $algorithm[1]->encoded !== "\x05\x00") {
                return null;
            }
            $hashName = self::HASHES[$algorithm[0]->oid()] ?? null;
            if ($hashName === null) {
                return null;
            }
            $hash = new Hash($hashName);
            $salt = $mac[1]->expectTag(Asn1Node::TAG_OCTET_STRING)->content;
            if ($salt === '' || strlen($salt) > $hash->getBlockLengthInBytes()) {
                return null;
            }
            $expected = $digest[1]->expectTag(Asn1Node::TAG_OCTET_STRING)->content;
            $hash->setPassword($password, $salt, $budget->reserve($mac[2] ?? null));
            $authenticatedSafe = $octets[0]->octets();
            return hash_equals($expected, $hash->hash($authenticatedSafe)) ? $authenticatedSafe : null;
        } catch (\Exception) {
            return null;
        }
    }
}
