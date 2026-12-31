<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Presentation;

use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\TimestampConnectionResultDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\TimestampOptionsDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\Service\TimestampService;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\SignerException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\EncryptedDocumentTimestampApplierInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\DocumentTimestampApplier;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Encryption\EncryptedPdfDocument;
/** @internal */
final class TimestampBuilder
{
    private ?TimestampOptionsDto $options = null;
    private ?string $content = null;
    public function __construct(private readonly TimestampService $service, private readonly EncryptedDocumentTimestampApplierInterface $documentTimestampApplier = new DocumentTimestampApplier())
    {
    }
    public static function new(?TimestampService $service = null) : self
    {
        return new self($service ?? new TimestampService());
    }
    public function withOptions(TimestampOptionsDto $options) : self
    {
        $this->options = $options;
        return $this;
    }
    public function withContent(string $content) : self
    {
        $this->content = $content;
        return $this;
    }
    public function requestTokenHex() : string
    {
        return $this->service->requestTokenHex($this->requireContent(), $this->requireOptions());
    }
    public function requestTokenBase64() : string
    {
        return $this->service->requestTokenBase64($this->requireContent(), $this->requireOptions());
    }
    public function testConnection(?string $probeContent = null) : TimestampConnectionResultDto
    {
        return $this->service->testConnection($this->requireOptions(), $probeContent);
    }
    /**
     * Appends a document timestamp to the PDF given to withContent(), signed or not, without signing it.
     * The previous bytes are kept, so the signatures already there stay valid.
     */
    public function timestampPdf(#[\SensitiveParameter] ?string $pdfPassword = null) : string
    {
        $content = $this->requireContent();
        $options = $this->requireOptions();
        $encrypted = EncryptedPdfDocument::openIfEncrypted($content, $pdfPassword);
        return $encrypted === null ? $this->documentTimestampApplier->apply($content, $options) : $this->documentTimestampApplier->applyToEncrypted($encrypted, $options)->content();
    }
    private function requireOptions() : TimestampOptionsDto
    {
        if ($this->options === null) {
            throw new SignerException('Timestamp options are required. Use withOptions().');
        }
        return $this->options;
    }
    private function requireContent() : string
    {
        if ($this->content === null) {
            throw new SignerException('Timestamp content is required. Use withContent().');
        }
        return $this->content;
    }
}
