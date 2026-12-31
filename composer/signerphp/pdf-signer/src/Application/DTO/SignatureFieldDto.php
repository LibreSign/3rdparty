<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO;

/** @internal */
final readonly class SignatureFieldDto
{
    /**
     * @param  string  $name  Fully qualified name, the one withSignatureField() takes
     * @param  int|null  $page  0-based page index; null when the field is in no page
     * @param  array{0: float, 1: float, 2: float, 3: float}  $rect  [llx, lly, urx, ury] in PDF user space
     */
    public function __construct(public string $name, public ?int $page, public array $rect, public bool $signed, public bool $hidden)
    {
    }
    public function hasVisibleRectangle() : bool
    {
        return $this->rect[2] > $this->rect[0] && $this->rect[3] > $this->rect[1];
    }
}
