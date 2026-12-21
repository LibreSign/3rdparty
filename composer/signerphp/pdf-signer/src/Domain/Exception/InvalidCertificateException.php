<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception;

/** @internal */
final class InvalidCertificateException extends SignerException
{
    private InvalidCertificateReason $reason = InvalidCertificateReason::Unknown;
    public static function because(InvalidCertificateReason $reason, string $message, ?\Throwable $previous = null) : self
    {
        $exception = new self($message, 0, $previous);
        $exception->reason = $reason;
        return $exception;
    }
    public function reason() : InvalidCertificateReason
    {
        return $this->reason;
    }
}
