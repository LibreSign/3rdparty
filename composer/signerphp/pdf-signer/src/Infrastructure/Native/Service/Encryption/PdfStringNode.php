<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Encryption;

/**
 * A literal or hexadecimal string, holding its decoded bytes.
 * @internal
 */
final readonly class PdfStringNode implements PdfNode
{
    public function __construct(public string $bytes)
    {
    }
}
