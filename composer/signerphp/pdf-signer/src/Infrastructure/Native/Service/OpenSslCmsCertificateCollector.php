<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service;

use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\ProcessRunnerInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\SignatureCertificateCollectorInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Cms\CmsSignedData;
/**
 * Lists the X.509 certificates embedded in a CMS signature, read in PHP (no `openssl` binary).
 * @internal
 */
final class OpenSslCmsCertificateCollector implements SignatureCertificateCollectorInterface
{
    /**
     * @param  ProcessRunnerInterface|null  $processRunner  unused since parsing became native; kept for constructor compatibility
     *
     * @psalm-suppress UnusedParam
     */
    public function __construct(?ProcessRunnerInterface $processRunner = null)
    {
    }
    public function collectDerCertificates(string $signatureHex) : array
    {
        try {
            $certificates = CmsSignedData::fromHex(\trim($signatureHex))->certificates;
        } catch (\UnexpectedValueException) {
            return [];
        }
        // Only entries OpenSSL can read as X.509: anything else would be handed on as a certificate.
        // A malformed entry is expected input, so its warning is silenced in scope.
        \set_error_handler(static fn(): bool => \true);
        try {
            return \array_values(\array_filter($certificates, static fn(string $der): bool => \openssl_x509_read("-----BEGIN CERTIFICATE-----\n" . \chunk_split(\base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n") !== \false));
        } finally {
            \restore_error_handler();
        }
    }
}
