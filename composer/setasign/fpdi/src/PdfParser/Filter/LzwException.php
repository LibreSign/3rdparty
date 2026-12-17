<?php

/**
 * This file is part of FPDI
 *
 * @package   setasign\Fpdi
 * @copyright Copyright (c) 2026 Setasign GmbH & Co. KG (https://www.setasign.com)
 * @license   http://opensource.org/licenses/mit-license The MIT License
 */
namespace OCA\Libresign\Vendor\setasign\Fpdi\PdfParser\Filter;

/**
 * Exception for LZW filter class
 * @internal
 */
class LzwException extends FilterException
{
    /**
     * @var integer
     */
    const LZW_FLAVOUR_NOT_SUPPORTED = 0x501;
    /**
     * @var integer
     */
    const DECODED_SIZE_EXCEEDED = 0x502;
}
