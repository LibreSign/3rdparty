<?php

/*
 * This file is part of Twig.
 *
 * (c) Fabien Potencier
 * (c) Armin Ronacher
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
namespace OCA\Libresign\Vendor\Twig\Node;

use OCA\Libresign\Vendor\Twig\Attribute\YieldReady;
use OCA\Libresign\Vendor\Twig\Compiler;
/**
 * Represents a text node.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 * @internal
 */
#[YieldReady]
class TextNode extends Node implements NodeOutputInterface
{
    public function __construct(string $data, int $lineno)
    {
        parent::__construct([], ['data' => $data], $lineno);
    }
    public function compile(Compiler $compiler) : void
    {
        if ($this->hasAttribute('is_output_suppressed') && $this->getAttribute('is_output_suppressed')) {
            return;
        }
        $compiler->addDebugInfo($this);
        $compiler->write('yield ')->string($this->getAttribute('data'))->raw(";\n");
    }
    public function isBlank() : bool
    {
        if (\ctype_space($this->getAttribute('data'))) {
            return \true;
        }
        if (\str_contains((string) $this, \chr(0xef) . \chr(0xbb) . \chr(0xbf))) {
            $t = \substr($this->getAttribute('data'), 3);
            if ('' === $t || \ctype_space($t)) {
                return \true;
            }
        }
        return \false;
    }
}
