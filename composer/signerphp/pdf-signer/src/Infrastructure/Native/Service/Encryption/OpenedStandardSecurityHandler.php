<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Encryption;

use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\ProtectionProcessException;
/**
 * Standard security handler of an existing encrypted document, opened with its user or owner
 * password, so objects can be read in clear and objects appended to it encrypted with the same key.
 *
 * Supported: RC4 (/V 1–2, /R 2–3), /V 4 /R 4 with the AESV2 or V2 (RC4) crypt filter, and /V 5 /R 6 (AESV3).
 */
final class OpenedStandardSecurityHandler implements StandardSecurityHandlerInterface
{
    private const METHOD_RC4 = 'rc4';
    private const METHOD_AESV2 = 'aesv2';
    private const METHOD_AESV3 = 'aesv3';
    private function __construct(private readonly PdfDictionaryNode $encryptionDictionary, private readonly string $fileKey, private readonly string $method, public readonly bool $encryptMetadata)
    {
    }
    /**
     * The name of the document's default stream crypt filter (/StmF, /V 4 and 5 only): a stream whose own
     * /Crypt filter names it is decrypted as any other stream (ISO 32000-2 §7.4.10).
     */
    public function streamFilterName(): ?string
    {
        return in_array($this->encryptionDictionary->rawToken('V'), ['4', '5'], \true) ? $this->encryptionDictionary->rawToken('StmF') : null;
    }
    /**
     * @param  string  $firstDocumentId  the first element of the trailer /ID
     *
     * @throws ProtectionProcessException when the encryption is not supported or the password is wrong
     */
    public static function open(
        PdfDictionaryNode $encrypt,
        string $firstDocumentId,
        #[\SensitiveParameter]
        string $password
    ): self
    {
        if ($encrypt->rawToken('Filter') !== '/Standard') {
            throw new ProtectionProcessException('Only the standard security handler is supported for encrypted PDFs.');
        }
        $version = (int) ($encrypt->rawToken('V') ?? '0');
        $revision = (int) ($encrypt->rawToken('R') ?? '0');
        $encryptMetadata = $encrypt->rawToken('EncryptMetadata') !== 'false';
        return match (\true) {
            $version === 5 && $revision === 6 => self::openRevision6($encrypt, $password, $encryptMetadata),
            in_array($version, [1, 2], \true) && in_array($revision, [2, 3], \true) => self::openRevision2To4($encrypt, $firstDocumentId, $password, self::METHOD_RC4, $encryptMetadata),
            $version === 4 && $revision === 4 => self::openRevision2To4($encrypt, $firstDocumentId, $password, self::revision4CryptFilterMethod($encrypt), $encryptMetadata),
            default => throw new ProtectionProcessException(sprintf('Unsupported PDF encryption (/V %d /R %d).', $version, $revision)),
        };
    }
    public function encrypt(string $data, int $objectNumber, int $generation): string
    {
        return match ($this->method) {
            self::METHOD_RC4 => StandardSecurityPrimitives::rc4($this->objectKey($objectNumber, $generation), $data),
            self::METHOD_AESV2 => $this->aesEncrypt($data, 'aes-128-cbc', $this->objectKey($objectNumber, $generation)),
            default => $this->aesEncrypt($data, 'aes-256-cbc', $this->fileKey),
        };
    }
    public function decrypt(string $data, int $objectNumber, int $generation): string
    {
        if ($this->method === self::METHOD_RC4) {
            return StandardSecurityPrimitives::rc4($this->objectKey($objectNumber, $generation), $data);
        }
        // AES: a 16-byte IV followed by PKCS#5 padded cipher text (§7.6.3.2).
        if (strlen($data) < 32 || strlen($data) % 16 !== 0) {
            throw new ProtectionProcessException(sprintf('Encrypted data of object %d has an invalid length.', $objectNumber));
        }
        [$cipher, $key] = $this->method === self::METHOD_AESV2 ? ['aes-128-cbc', $this->objectKey($objectNumber, $generation)] : ['aes-256-cbc', $this->fileKey];
        $plain = StandardSecurityPrimitives::opensslDecrypt(substr($data, 16), $cipher, $key, 0, substr($data, 0, 16));
        if ($plain === null) {
            throw new ProtectionProcessException(sprintf('Could not decrypt data of object %d.', $objectNumber));
        }
        return $plain;
    }
    public function encryptionDictionary(): PdfDictionaryNode
    {
        return $this->encryptionDictionary;
    }
    public function minimumPdfVersion(): string
    {
        return '1.4';
    }
    public function adobeExtensionLevel(): ?int
    {
        return null;
    }
    /**
     * Algorithm 2.A: the file key is unwrapped from /OE with the owner password or from /UE with the user password,
     * then checked against /Perms when present (a /P that disagrees with /Perms is tolerated).
     */
    private static function openRevision6(
        PdfDictionaryNode $encrypt,
        #[\SensitiveParameter]
        string $password,
        bool $encryptMetadata
    ): self
    {
        if (self::cryptFilterMethod($encrypt) !== self::METHOD_AESV3) {
            throw new ProtectionProcessException('AES-256 encryption (/R 6) requires the AESV3 crypt filter.');
        }
        $password = StandardSecurityPrimitives::prepareUtf8Password($password);
        $owner = self::stringEntry($encrypt, 'O');
        $user = self::stringEntry($encrypt, 'U');
        if (strlen($owner) < 48 || strlen($user) < 48) {
            throw new ProtectionProcessException('Malformed AES-256 encryption dictionary.');
        }
        $user = substr($user, 0, 48);
        if (hash_equals(substr($owner, 0, 32), StandardSecurityPrimitives::hashR6($password, substr($owner, 32, 8), $user))) {
            $intermediate = StandardSecurityPrimitives::hashR6($password, substr($owner, 40, 8), $user);
            $wrapped = self::stringEntry($encrypt, 'OE');
        } elseif (hash_equals(substr($user, 0, 32), StandardSecurityPrimitives::hashR6($password, substr($user, 32, 8), ''))) {
            $intermediate = StandardSecurityPrimitives::hashR6($password, substr($user, 40, 8), '');
            $wrapped = self::stringEntry($encrypt, 'UE');
        } else {
            throw new ProtectionProcessException('The password does not open this encrypted PDF.');
        }
        $fileKey = StandardSecurityPrimitives::opensslDecrypt($wrapped, 'aes-256-cbc', $intermediate, \OPENSSL_ZERO_PADDING, str_repeat("\x00", 16));
        if ($fileKey === null || strlen($fileKey) !== 32) {
            throw new ProtectionProcessException('Could not unwrap the AES-256 file encryption key.');
        }
        // Algorithm 13: /Perms decrypts, with the file key, to a block whose bytes 9–11 are "adb".
        if ($encrypt->has('Perms')) {
            $perms = self::stringEntry($encrypt, 'Perms');
            $block = strlen($perms) < 16 ? null : StandardSecurityPrimitives::opensslDecrypt(substr($perms, 0, 16), 'aes-256-ecb', $fileKey, \OPENSSL_ZERO_PADDING, '');
            if ($block === null || substr($block, 9, 3) !== 'adb') {
                throw new ProtectionProcessException('The AES-256 file encryption key does not match /Perms (wrong key).');
            }
        }
        return new self($encrypt, $fileKey, self::METHOD_AESV3, $encryptMetadata);
    }
    /**
     * Algorithm 2 (file key from the user password), algorithm 7 (user password recovered from /O with the
     * owner password) and algorithms 4/5 (/U check).
     */
    private static function openRevision2To4(
        PdfDictionaryNode $encrypt,
        string $firstDocumentId,
        #[\SensitiveParameter]
        string $password,
        string $method,
        bool $encryptMetadata
    ): self
    {
        $revision = (int) $encrypt->rawToken('R');
        $keyLength = $revision === 2 ? 5 : intdiv((int) ($encrypt->rawToken('Length') ?? '40'), 8);
        if ($keyLength < 5 || $keyLength > 16) {
            throw new ProtectionProcessException('Malformed encryption key length.');
        }
        $owner = substr(self::stringEntry($encrypt, 'O'), 0, 32);
        $user = self::stringEntry($encrypt, 'U');
        $permissions = (int) ($encrypt->rawToken('P') ?? '0');
        $fileKeyFor = static function (string $paddedUserPassword) use ($owner, $permissions, $firstDocumentId, $revision, $keyLength, $encryptMetadata): string {
            $input = $paddedUserPassword . $owner . pack('V', $permissions & 0xffffffff) . $firstDocumentId;
            if ($revision >= 4 && !$encryptMetadata) {
                $input .= "\xff\xff\xff\xff";
            }
            return $revision >= 3 ? StandardSecurityPrimitives::iterateMd5(md5($input, \true), $keyLength) : substr(md5($input, \true), 0, $keyLength);
        };
        $userEntryFor = static fn(string $fileKey): string => $revision >= 3 ? substr(StandardSecurityPrimitives::rc4Rounds($fileKey, md5(StandardSecurityPrimitives::PADDING . $firstDocumentId, \true)), 0, 16) : StandardSecurityPrimitives::rc4($fileKey, StandardSecurityPrimitives::PADDING);
        $matchesUser = static fn(string $fileKey): bool => hash_equals(substr($user, 0, $revision >= 3 ? 16 : 32), $userEntryFor($fileKey));
        $padded = StandardSecurityPrimitives::padPassword($password);
        $fileKey = $fileKeyFor($padded);
        if ($matchesUser($fileKey)) {
            return new self($encrypt, $fileKey, $method, $encryptMetadata);
        }
        foreach (self::ownerKeyCandidates($padded, $revision, $keyLength) as $ownerKey) {
            $recoveredUser = $revision >= 3 ? StandardSecurityPrimitives::rc4Rounds($ownerKey, $owner, \true) : StandardSecurityPrimitives::rc4($ownerKey, $owner);
            $fileKey = $fileKeyFor($recoveredUser);
            if ($matchesUser($fileKey)) {
                return new self($encrypt, $fileKey, $method, $encryptMetadata);
            }
        }
        throw new ProtectionProcessException('The password does not open this encrypted PDF.');
    }
    /**
     * Algorithm 3, steps a–d: the RC4 key that encrypts /O. For revision 3+ with keys shorter than 128 bits,
     * writers differ in step c: some hash the first n bytes of each digest (as algorithm 2 does for the
     * file key), others the full 16-byte digest, as the step literally says. Both are tried, in that order.
     *
     * @return list<string>
     */
    private static function ownerKeyCandidates(
        #[\SensitiveParameter]
        string $paddedOwnerPassword,
        int $revision,
        int $keyLength
    ): array
    {
        $digest = md5($paddedOwnerPassword, \true);
        if ($revision < 3) {
            return [substr($digest, 0, $keyLength)];
        }
        $candidates = [StandardSecurityPrimitives::iterateMd5($digest, $keyLength)];
        if ($keyLength < 16) {
            $candidates[] = StandardSecurityPrimitives::iterateMd5($digest, $keyLength, fullDigest: \true);
        }
        return $candidates;
    }
    private static function revision4CryptFilterMethod(PdfDictionaryNode $encrypt): string
    {
        $method = self::cryptFilterMethod($encrypt);
        if ($method === self::METHOD_AESV3) {
            throw new ProtectionProcessException('The AESV3 crypt filter requires AES-256 encryption (/V 5 /R 6).');
        }
        return $method;
    }
    private static function cryptFilterMethod(PdfDictionaryNode $encrypt): string
    {
        $streamFilter = $encrypt->rawToken('StmF') ?? '/Identity';
        $stringFilter = $encrypt->rawToken('StrF') ?? '/Identity';
        if ($streamFilter !== $stringFilter || $streamFilter === '/Identity') {
            throw new ProtectionProcessException('Encrypted PDFs with different or identity stream and string crypt filters are not supported.');
        }
        $filters = $encrypt->get('CF');
        $filter = $filters instanceof PdfDictionaryNode ? $filters->get(substr($streamFilter, 1)) : null;
        $method = $filter instanceof PdfDictionaryNode ? $filter->rawToken('CFM') : null;
        return match ($method) {
            '/AESV2' => self::METHOD_AESV2,
            '/AESV3' => self::METHOD_AESV3,
            '/V2' => self::METHOD_RC4,
            default => throw new ProtectionProcessException(sprintf('Unsupported crypt filter method %s.', $method ?? 'none')),
        };
    }
    /**
     * Algorithm 1: per-object key from the file key, the object number and the generation ("sAlT" for AES).
     */
    private function objectKey(int $objectNumber, int $generation): string
    {
        $input = $this->fileKey . substr(pack('V', $objectNumber), 0, 3) . substr(pack('V', $generation), 0, 2);
        if ($this->method === self::METHOD_AESV2) {
            $input .= 'sAlT';
        }
        return substr(md5($input, \true), 0, min(strlen($this->fileKey) + 5, 16));
    }
    private function aesEncrypt(string $data, string $cipher, string $key): string
    {
        $iv = random_bytes(16);
        return $iv . StandardSecurityPrimitives::openssl($data, $cipher, $key, 0, $iv);
    }
    private static function stringEntry(PdfDictionaryNode $dictionary, string $key): string
    {
        $value = $dictionary->get($key);
        if (!$value instanceof PdfStringNode) {
            throw new ProtectionProcessException(sprintf('Encryption dictionary has no /%s string.', $key));
        }
        return $value->bytes;
    }
}
