<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO;

/** @internal */
final readonly class SigningOptionsDto
{
    public function __construct(
        public ?SignatureMetadataDto $metadata = null,
        public ?SignatureAppearanceDto $appearance = null,
        public ?TimestampOptionsDto $timestamp = null,
        public bool $useDefaultAppearance = \true,
        public SignatureProfile $signatureProfile = SignatureProfile::PdfBasic,
        public ?CertificationLevel $certificationLevel = null,
        public ?SignaturePolicyIdentifierDto $signaturePolicy = null,
        /** Password that opens an encrypted input PDF (user or owner); the empty user password is tried by default. */
        #[\SensitiveParameter] public ?string $pdfPassword = null,
        public HashAlgorithm $hashAlgorithm = HashAlgorithm::Sha256,
        /** Fully qualified name of an existing, unsigned signature field to sign; null creates a new one. */
        public ?string $signatureFieldName = null
    )
    {
    }
    public static function empty() : self
    {
        return new self();
    }
}
