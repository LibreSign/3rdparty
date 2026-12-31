<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Presentation;

use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureFieldDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\Service\PdfProtectionService;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\Service\PdfSignatureValidationService;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\Service\PdfSigningService;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\Service\TimestampService;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Legacy\OpenSslCertificateValidator;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Legacy\OpenSslPkcs12Reader;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\NativePdfProtectionEngine;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\NativePdfSignatureValidationEngine;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\NativePdfSigningEngine;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\SignatureFieldReader;
final class Signer
{
    public static function signer(bool $allowLegacyPkcs12 = \false): SignerBuilder
    {
        $signingService = new PdfSigningService(new OpenSslCertificateValidator(new OpenSslPkcs12Reader($allowLegacyPkcs12)), new NativePdfSigningEngine());
        $protectionService = new PdfProtectionService(new NativePdfProtectionEngine());
        return SignerBuilder::new($signingService, $protectionService);
    }
    /**
     * Read or normalize PKCS#12 archives with the same policy as signer().
     */
    public static function pkcs12(bool $allowLegacyPkcs12 = \false): Pkcs12Reader
    {
        return new Pkcs12Reader($allowLegacyPkcs12);
    }
    /**
     * The signature fields of a PDF, signed or not. The password is needed only when the PDF asks for one to open.
     *
     * @return list<SignatureFieldDto>
     */
    public static function signatureFields(
        string $pdfContent,
        #[\SensitiveParameter]
        ?string $pdfPassword = null
    ): array
    {
        return (new SignatureFieldReader())->read($pdfContent, $pdfPassword);
    }
    public static function externalSigner(): ExternalSignerBuilder
    {
        return ExternalSignerBuilder::new();
    }
    public static function protection(): PdfProtectionBuilder
    {
        $service = new PdfProtectionService(new NativePdfProtectionEngine());
        return PdfProtectionBuilder::new($service);
    }
    public static function validation(): PdfSignatureValidatorBuilder
    {
        $service = new PdfSignatureValidationService(new NativePdfSignatureValidationEngine());
        return PdfSignatureValidatorBuilder::new($service);
    }
    public static function timestamp(): TimestampBuilder
    {
        return TimestampBuilder::new(new TimestampService());
    }
}
