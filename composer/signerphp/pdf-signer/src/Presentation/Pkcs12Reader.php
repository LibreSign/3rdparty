<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Presentation;

use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\InvalidCertificateException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\InvalidCertificateReason;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Legacy\OpenSslPkcs12Reader;
/**
 * Public entry point for decoding PKCS#12 archives with the signer's legacy-format policy.
 *
 * read(), normalize() and Signer::signer() apply the same legacy-format policy when
 * configured with the same allowLegacyPkcs12 option. Decoding does not validate
 * certificates: an archive read here can still be rejected when signing, for example
 * because the certificate has expired.
 */
final readonly class Pkcs12Reader
{
    public function __construct(private bool $allowLegacyPkcs12 = \false)
    {
    }
    /**
     * Decode the archive. It must hold a certificate and its private key; the certificate
     * itself is not validated. extracerts is an empty list when the archive has no chain.
     *
     * @return array{cert: string, pkey: string, extracerts: list<string>}
     *
     * @throws InvalidCertificateException
     */
    public function read(
        #[\SensitiveParameter]
        string $content,
        #[\SensitiveParameter]
        string $password
    ): array
    {
        return self::requireIdentity((new OpenSslPkcs12Reader($this->allowLegacyPkcs12))->read($content, $password));
    }
    /**
     * Return an archive that the native OpenSSL reader accepts with the same password.
     *
     * A natively readable archive containing a certificate and private key is returned
     * unchanged. A legacy archive accepted by the opt-in compatibility path is
     * re-exported with PHP's OpenSSL defaults, keeping the certificate, the private
     * key and the certificate chain.
     *
     * @throws InvalidCertificateException
     */
    public function normalize(
        #[\SensitiveParameter]
        string $content,
        #[\SensitiveParameter]
        string $password
    ): string
    {
        self::drainErrors();
        $native = [];
        if (openssl_pkcs12_read($content, $native, $password)) {
            self::requireIdentity($native);
            return $content;
        }
        self::drainErrors();
        $bundle = $this->read($content, $password);
        $options = [];
        if ($bundle['extracerts'] !== []) {
            $options['extracerts'] = $bundle['extracerts'];
        }
        $exported = '';
        if (!openssl_pkcs12_export($bundle['cert'], $exported, $bundle['pkey'], $password, $options)) {
            $errors = self::drainErrors();
            throw InvalidCertificateException::because(InvalidCertificateReason::ExportFailed, 'Could not re-export PKCS#12 certificate: ' . ($errors === [] ? 'unknown error' : implode('; ', $errors)));
        }
        self::drainErrors();
        return $exported;
    }
    /**
     * @param  array<array-key, mixed>  $bundle
     * @return array{cert: string, pkey: string, extracerts: list<string>}
     *
     * @throws InvalidCertificateException
     */
    private static function requireIdentity(
        #[\SensitiveParameter]
        array $bundle
    ): array
    {
        $cert = $bundle['cert'] ?? null;
        $pkey = $bundle['pkey'] ?? null;
        if (!is_string($cert) || $cert === '' || !is_string($pkey) || $pkey === '') {
            throw InvalidCertificateException::because(InvalidCertificateReason::MissingCertificateOrKey, 'Could not decode PKCS#12 certificate: the archive must contain a certificate and its private key.');
        }
        $chain = $bundle['extracerts'] ?? [];
        return ['cert' => $cert, 'pkey' => $pkey, 'extracerts' => is_array($chain) ? array_values(array_filter($chain, is_string(...))) : []];
    }
    /** @return list<string> */
    private static function drainErrors(): array
    {
        $errors = [];
        while (($error = openssl_error_string()) !== \false) {
            $errors[] = $error;
        }
        return $errors;
    }
}
