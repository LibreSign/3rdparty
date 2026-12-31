<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfCore;

/**
 * A signature field of the AcroForm.
 * @internal
 */
final readonly class SignatureField
{
    /**
     * @param  string  $name  Fully qualified name (ISO 32000-1, 12.7.3.2), in UTF-8
     * @param  int|null  $page  0-based page index; null when no page has the widget
     * @param  array{0: float, 1: float, 2: float, 3: float}  $rect  [llx, lly, urx, ury] in PDF user space
     * @param  int  $fieldOid  Object that holds /V
     * @param  int  $widgetOid  Object that holds /Rect and /AP; the same object when they are merged
     */
    public function __construct(public string $name, public ?int $page, public array $rect, public bool $signed, public bool $hidden, public int $fieldOid, public int $widgetOid)
    {
    }
    public function hasVisibleRectangle() : bool
    {
        return $this->rect[2] > $this->rect[0] && $this->rect[3] > $this->rect[1];
    }
}
