<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO;

final readonly class PdfContentDto
{
    public function __construct(public string $content)
    {
    }
}
