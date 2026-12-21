<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Legacy;

use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\Contract\CertificateValidatorInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\CertificateCredentialsDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\InvalidCertificateException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\InvalidCertificateReason;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\ValueObject\VerifiedCertificate;
/** @internal */
final class OpenSslCertificateValidator implements CertificateValidatorInterface
{
    public function __construct(private readonly OpenSslPkcs12Reader $reader = new OpenSslPkcs12Reader())
    {
    }
    public function validate(CertificateCredentialsDto $credentials) : VerifiedCertificate
    {
        $content = $credentials->certificateContent;
        if ($content === null || $content === '') {
            $path = $credentials->certificatePath;
            if (!\is_string($path) || $path === '' || !\is_file($path)) {
                throw InvalidCertificateException::because(InvalidCertificateReason::Unreadable, \sprintf('Could not read certificate file: %s', (string) $path));
            }
            $content = @\file_get_contents($path);
            if ($content === \false) {
                throw InvalidCertificateException::because(InvalidCertificateReason::Unreadable, \sprintf('Could not read certificate file: %s', $path));
            }
        }
        $certificate = $this->reader->read($content, $credentials->password);
        $parsed = \openssl_x509_parse((string) ($certificate['cert'] ?? ''));
        if (!\is_array($parsed)) {
            throw InvalidCertificateException::because(InvalidCertificateReason::InvalidCertificate, 'Could not parse certificate metadata.');
        }
        $verified = new VerifiedCertificate($credentials, $parsed, ['cert' => (string) ($certificate['cert'] ?? ''), 'pkey' => (string) ($certificate['pkey'] ?? ''), 'extracerts' => $certificate['extracerts'] ?? '']);
        if ($verified->isExpiredAt(\time())) {
            throw InvalidCertificateException::because(InvalidCertificateReason::Expired, 'Certificate has expired.');
        }
        return $verified;
    }
}
