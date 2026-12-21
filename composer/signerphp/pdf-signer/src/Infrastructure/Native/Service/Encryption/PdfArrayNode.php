<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Encryption;

/** @internal */
final readonly class PdfArrayNode implements PdfNode
{
    /**
     * @param  list<PdfNode>  $items
     */
    public function __construct(public array $items)
    {
    }
}
