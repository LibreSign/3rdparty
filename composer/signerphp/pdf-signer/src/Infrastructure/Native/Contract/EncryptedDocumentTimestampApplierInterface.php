<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract;

use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\TimestampOptionsDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Encryption\EncryptedPdfDocument;
/**
 * Adds a document timestamp to an encrypted PDF, with the timestamp token covering the final encrypted bytes.
 * @internal
 */
interface EncryptedDocumentTimestampApplierInterface extends DocumentTimestampApplierInterface
{
    public function applyToEncrypted(EncryptedPdfDocument $document, TimestampOptionsDto $options) : EncryptedPdfDocument;
}
