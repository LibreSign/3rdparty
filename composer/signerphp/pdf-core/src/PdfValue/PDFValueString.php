<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfCore\PdfValue;

class PDFValueString extends PDFValue
{
    public function __toString(): string
    {
        return '(' . $this->value . ')';
    }
}
