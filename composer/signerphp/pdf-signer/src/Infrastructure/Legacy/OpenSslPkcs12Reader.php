<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Legacy;

use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\InvalidCertificateException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\InvalidCertificateReason;
/**
 * Reads modern PKCS#12 natively, with an in-memory compatibility path for legacy ciphers.
 *
 * @internal
 */
final readonly class OpenSslPkcs12Reader
{
    public function __construct(private bool $allowLegacyPkcs12 = \false)
    {
    }
    /** @return array{cert?: string, pkey?: string, extracerts?: list<string>} */
    public function read(#[\SensitiveParameter] string $content, #[\SensitiveParameter] string $password) : array
    {
        self::drainErrors();
        $bundle = [];
        if (\openssl_pkcs12_read($content, $bundle, $password)) {
            return $bundle;
        }
        $errors = self::drainErrors();
        $message = 'Could not decode PKCS#12 certificate: ' . ($errors === [] ? 'unknown error' : \implode('; ', $errors));
        // Never retry MAC/password failures. Independently authenticate the
        // original archive before passing it to the compatibility decoder.
        // OpenSSL checks the MAC before decrypting, so an unsupported-cipher
        // error means the password matched the MAC (or there is no MAC).
        if (self::canRetry($errors)) {
            $reason = InvalidCertificateReason::LegacyPkcs12Disabled;
            if ($this->allowLegacyPkcs12) {
                $reason = InvalidCertificateReason::UnsupportedLegacyPkcs12;
                try {
                    $legacyBundle = (new LegacyPkcs12Reader())->read($content, $password);
                    if ($legacyBundle !== null) {
                        return $legacyBundle;
                    }
                } finally {
                    self::drainErrors();
                }
            }
            $message .= '. The file probably uses a legacy encryption algorithm. ';
            if (!$this->allowLegacyPkcs12) {
                $message .= 'Legacy PKCS#12 compatibility is disabled; enable it explicitly or re-export the archive. ';
            }
            $message .= 'See docs/legacy-pkcs12.md for compatibility limits and modern re-export instructions.';
            throw InvalidCertificateException::because($reason, $message);
        }
        throw InvalidCertificateException::because(self::isPasswordFailure($errors) ? InvalidCertificateReason::WrongPassword : InvalidCertificateReason::Unreadable, $message);
    }
    /**
     * A MAC mismatch, or a decryption failure in an archive without a MAC.
     *
     * @param  list<string>  $errors
     */
    private static function isPasswordFailure(array $errors) : bool
    {
        foreach ($errors as $error) {
            if (\str_contains($error, 'mac verify failure') || \str_contains($error, 'bad decrypt') || \str_contains($error, 'pkcs12 cipherfinal error')) {
                return \true;
            }
        }
        return \false;
    }
    /** @param list<string> $errors */
    private static function canRetry(array $errors) : bool
    {
        $unsupported = \false;
        foreach ($errors as $error) {
            if (\str_contains($error, 'mac verify failure')) {
                return \false;
            }
            $unsupported = $unsupported || \str_ends_with($error, '::unsupported') || \str_ends_with($error, '::unknown cipher');
        }
        return $unsupported;
    }
    /** @return list<string> */
    private static function drainErrors() : array
    {
        $errors = [];
        while (($error = \openssl_error_string()) !== \false) {
            $errors[] = $error;
        }
        return $errors;
    }
}
