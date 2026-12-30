<?php

/*
 * This file is part of Twig.
 *
 * (c) Fabien Potencier
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
namespace OCA\Libresign\Vendor\Twig\Node\Expression\Binary;

use OCA\Libresign\Vendor\Twig\Compiler;
use OCA\Libresign\Vendor\Twig\Node\EmptyNode;
use OCA\Libresign\Vendor\Twig\Node\Expression\AbstractExpression;
use OCA\Libresign\Vendor\Twig\Node\Expression\BlockReferenceExpression;
use OCA\Libresign\Vendor\Twig\Node\Expression\CoalescedValueExpression;
use OCA\Libresign\Vendor\Twig\Node\Expression\GetAttrExpression;
use OCA\Libresign\Vendor\Twig\Node\Expression\OperatorEscapeInterface;
use OCA\Libresign\Vendor\Twig\Node\Expression\Test\DefinedTest;
use OCA\Libresign\Vendor\Twig\Node\Expression\Test\NullTest;
use OCA\Libresign\Vendor\Twig\Node\Expression\Unary\NotUnary;
use OCA\Libresign\Vendor\Twig\Node\Expression\Variable\LocalVariable;
use OCA\Libresign\Vendor\Twig\Node\Node;
use OCA\Libresign\Vendor\Twig\TwigTest;
/** @internal */
final class NullCoalesceBinary extends AbstractBinary implements OperatorEscapeInterface
{
    /**
     * @param AbstractExpression $left
     * @param AbstractExpression $right
     */
    public function __construct(Node $left, Node $right, int $lineno)
    {
        parent::__construct($left, $right, $lineno);
        $leftLine = $left->getTemplateLine();
        $test = new DefinedTest(clone $left, new TwigTest('defined', null, ['always_allowed_in_sandbox' => \true]), new EmptyNode(), $leftLine);
        $left->setAttribute('always_defined', \true);
        $value = $left;
        if (GetAttrExpression::class === $left::class) {
            $variable = new LocalVariable(null, $leftLine);
            $value = new CoalescedValueExpression($variable, $leftLine, $left);
            $this->setNode('left', new CoalescedValueExpression($variable, $leftLine));
        }
        // for "block()", we don't need the null test as the return value is always a string
        if (!$left instanceof BlockReferenceExpression) {
            $test = new AndBinary($test, new NotUnary(new NullTest($value, new TwigTest('null', null, ['always_allowed_in_sandbox' => \true]), new EmptyNode(), $leftLine), $leftLine), $leftLine);
        }
        $this->setNode('test', $test);
    }
    public function compile(Compiler $compiler) : void
    {
        $compiler->raw('((')->subcompile($this->getNode('test'))->raw(') ? (')->subcompile($this->getNode('left'))->raw(') : (')->subcompile($this->getNode('right'))->raw('))');
    }
    public function operator(Compiler $compiler) : Compiler
    {
        return $compiler->raw('??');
    }
    public function getOperandNamesToEscape() : array
    {
        return ['left', 'right'];
    }
}
