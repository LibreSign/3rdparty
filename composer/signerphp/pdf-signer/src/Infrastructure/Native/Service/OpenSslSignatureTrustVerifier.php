<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service;

use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureValidationOptionsDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\ProcessRunnerInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\SignatureCertificateCollectorInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\TimeAwareSignatureTrustVerifierInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Cms\CmsSignedData;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Cms\X509PathValidator;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\ValueObject\SignatureTrustVerification;
/** @internal */
final readonly class OpenSslSignatureTrustVerifier implements TimeAwareSignatureTrustVerifierInterface
{
    public function __construct(
        private SignatureCertificateCollectorInterface $certificateCollector = new OpenSslCmsCertificateCollector(),
        private IcpBrasilTrustAnchorBundleProvider $trustAnchorBundleProvider = new IcpBrasilTrustAnchorBundleProvider(),
        /**
         * @deprecated Unused since certificate chain validation is native PHP; kept for constructor compatibility.
         */
        private ?ProcessRunnerInterface $processRunner = null,
        private X509PathValidator $pathValidator = new X509PathValidator()
    )
    {
    }
    public function verify(string $signatureHex, SignatureValidationOptionsDto $options) : SignatureTrustVerification
    {
        return $this->verifyChain($signatureHex, $options, null);
    }
    /**
     * Validates the chain at $validationTime (e.g. a timestamp's genTime) instead of now.
     */
    public function verifyAt(string $signatureHex, SignatureValidationOptionsDto $options, \DateTimeImmutable $validationTime) : SignatureTrustVerification
    {
        return $this->verifyChain($signatureHex, $options, $validationTime);
    }
    private function verifyChain(string $signatureHex, SignatureValidationOptionsDto $options, ?\DateTimeImmutable $validationTime) : SignatureTrustVerification
    {
        if (!$options->checkTrustChain) {
            return new SignatureTrustVerification(\true);
        }
        $trustStore = $this->resolveTrustStore($options);
        if ($trustStore === null) {
            return new SignatureTrustVerification(\false, 'No trust store found for certificate chain validation.');
        }
        $certificatesDer = $this->certificateCollector->collectDerCertificates($signatureHex);
        if ($certificatesDer === []) {
            return new SignatureTrustVerification(\false, 'Could not extract certificates from signature CMS payload.');
        }
        $signerIndex = $this->signerCertificateIndex($signatureHex, $certificatesDer);
        if ($signerIndex === null) {
            return new SignatureTrustVerification(\false, 'Could not identify signer certificate from CMS payload.');
        }
        $trustStoreContents = @\file_get_contents($trustStore);
        $trustedDer = \is_string($trustStoreContents) ? X509PathValidator::certificatesFromBundle($trustStoreContents) : [];
        $untrustedDer = $certificatesDer;
        unset($untrustedDer[$signerIndex]);
        $error = $this->pathValidator->validate($certificatesDer[$signerIndex], $untrustedDer, $trustedDer, $validationTime ?? new \DateTimeImmutable());
        return new SignatureTrustVerification($error === null, $error);
    }
    private function resolveTrustStore(SignatureValidationOptionsDto $options) : ?string
    {
        $explicitPath = $options->trustStorePath;
        if ($explicitPath !== null) {
            return \is_file($explicitPath) ? $explicitPath : null;
        }
        if ($options->policy === 'br-iti') {
            $directory = $options->trustAnchorsDirectory ?? \rtrim(\sys_get_temp_dir(), '/') . '/signer-php/trust-anchors';
            $urls = $options->trustAnchorsUrls ?? [];
            if ($urls !== []) {
                $bundle = $this->trustAnchorBundleProvider->resolveBundle($directory, $urls);
                if ($bundle !== null && \is_file($bundle)) {
                    return $bundle;
                }
            }
            // The ICP-Brasil policy must not silently substitute unrelated system trust anchors.
            return null;
        }
        $locations = \openssl_get_cert_locations();
        $configuredFile = $locations['ini_cafile'] ?? '';
        if ($configuredFile !== '') {
            // An administrator's explicit CA configuration is authoritative; do not widen trust on failure.
            return \is_file($configuredFile) ? $configuredFile : null;
        }
        $candidates = ['/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/ca-bundle.pem', $locations['default_cert_file'] ?? '', '/etc/ssl/cert.pem'];
        foreach ($candidates as $candidate) {
            if (\is_file($candidate)) {
                return $candidate;
            }
        }
        return null;
    }
    /**
     * Index of the certificate that matches the first SignerInfo's sid (issuerAndSerialNumber or
     * subjectKeyIdentifier). The certificates SET is unordered - a TSA token commonly lists its CA
     * first - so position alone does not identify the signer. Reject missing or ambiguous matches.
     *
     * @param  array<int, string>  $certificatesDer
     */
    private function signerCertificateIndex(string $signatureHex, array $certificatesDer) : ?int
    {
        try {
            $signerInfo = CmsSignedData::fromHex($signatureHex)->signerInfos[0] ?? null;
        } catch (\UnexpectedValueException) {
            return null;
        }
        if ($signerInfo === null) {
            return null;
        }
        $match = null;
        foreach ($certificatesDer as $index => $certificateDer) {
            if ($signerInfo->identifiesCertificate($certificateDer)) {
                if ($match !== null && $certificatesDer[$match] !== $certificateDer) {
                    return null;
                }
                $match = $index;
            }
        }
        return $match;
    }
    private function derToPem(string $der) : ?string
    {
        if ($der === '') {
            return null;
        }
        return "-----BEGIN CERTIFICATE-----\n" . \chunk_split(\base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    }
}
