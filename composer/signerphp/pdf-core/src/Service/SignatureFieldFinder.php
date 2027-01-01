<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfCore\Service;

use OCA\Libresign\Vendor\SignerPHP\PdfCore\Exception\PdfCoreStructureException;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\PdfDocument;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\PDFObject;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\PdfValue\PDFValue;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\PdfValue\PDFValueHexString;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\PdfValue\PDFValueList;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\PdfValue\PDFValueObject;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\PdfValue\PDFValueString;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\SignatureField;
/**
 * Lists the signature fields of the AcroForm, signed or not, in document order.
 * @internal
 */
final class SignatureFieldFinder
{
    private const FLAG_HIDDEN = 2;
    private const FLAG_NO_VIEW = 32;
    private const ESCAPES = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f"];
    /** Bytes of PDFDocEncoding that differ from ISO-8859-1 (ISO 32000-1, annex D). */
    private const PDF_DOC_ENCODING = [0x18 => 0x2d8, 0x19 => 0x2c7, 0x1a => 0x2c6, 0x1b => 0x2d9, 0x1c => 0x2dd, 0x1d => 0x2db, 0x1e => 0x2da, 0x1f => 0x2dc, 0x80 => 0x2022, 0x81 => 0x2020, 0x82 => 0x2021, 0x83 => 0x2026, 0x84 => 0x2014, 0x85 => 0x2013, 0x86 => 0x192, 0x87 => 0x2044, 0x88 => 0x2039, 0x89 => 0x203a, 0x8a => 0x2212, 0x8b => 0x2030, 0x8c => 0x201e, 0x8d => 0x201c, 0x8e => 0x201d, 0x8f => 0x2018, 0x90 => 0x2019, 0x91 => 0x201a, 0x92 => 0x2122, 0x93 => 0xfb01, 0x94 => 0xfb02, 0x95 => 0x141, 0x96 => 0x152, 0x97 => 0x160, 0x98 => 0x178, 0x99 => 0x17d, 0x9a => 0x131, 0x9b => 0x142, 0x9c => 0x153, 0x9d => 0x161, 0x9e => 0x17e, 0xa0 => 0x20ac];
    /**
     * @return list<SignatureField>
     */
    public function find(PdfDocument $pdfDocument) : array
    {
        $rootOid = ($pdfDocument->getTrailerObject()['Root'] ?? null)?->asObjectReferenceOrNull();
        $root = \is_int($rootOid) ? $pdfDocument->getObject($rootOid) : null;
        if ($root === null) {
            throw new PdfCoreStructureException('Could not resolve root object to list the signature fields.');
        }
        $acroForm = $root['AcroForm'] ?? null;
        if ($acroForm !== null && !$acroForm instanceof PDFValueObject) {
            $acroForm = $this->resolve($pdfDocument, $acroForm);
        }
        if ($acroForm === null) {
            return [];
        }
        $fields = [];
        $visited = [];
        foreach ($this->references($pdfDocument, $acroForm['Fields'] ?? null) as $oid) {
            $this->collect($pdfDocument, $oid, '', null, null, $visited, $fields);
        }
        return $fields;
    }
    /**
     * @param  array<int, true>  $visited
     * @param  list<SignatureField>  $fields
     */
    private function collect(PdfDocument $pdfDocument, int $oid, string $parentName, ?string $inheritedType, ?PDFValue $inheritedValue, array &$visited, array &$fields) : void
    {
        $object = isset($visited[$oid]) ? null : $pdfDocument->getObject($oid);
        $visited[$oid] = \true;
        if ($object === null) {
            return;
        }
        $name = $this->qualifiedName($parentName, $this->direct($pdfDocument, $object['T'] ?? null));
        $type = $this->direct($pdfDocument, $object['FT'] ?? null)?->__toString() ?? $inheritedType;
        $value = $this->direct($pdfDocument, $object['V'] ?? null) ?? $inheritedValue;
        $widgets = [];
        foreach ($this->references($pdfDocument, $object['Kids'] ?? null) as $kidOid) {
            $kid = $pdfDocument->getObject($kidOid);
            if ($kid === null) {
                continue;
            }
            // A kid without a partial name is a widget of this field, not another field.
            if (isset($kid['T']) || isset($kid['Kids'])) {
                $this->collect($pdfDocument, $kidOid, $name, $type, $value, $visited, $fields);
                continue;
            }
            $widgets[] = $kid;
        }
        if ($type !== '/Sig' || $widgets === [] && isset($object['Kids']) && $this->references($pdfDocument, $object['Kids']) !== []) {
            return;
        }
        $widget = $widgets[0] ?? $object;
        $flags = $this->direct($pdfDocument, $widget['F'] ?? null)?->asIntOrNull() ?? 0;
        $fields[] = new SignatureField($name, $this->pageOf($pdfDocument, $widget), $this->rect($pdfDocument, $widget['Rect'] ?? null), $value !== null && (string) $value !== '()', ($flags & (self::FLAG_HIDDEN | self::FLAG_NO_VIEW)) !== 0, $object->getOid(), $widget->getOid());
    }
    private function qualifiedName(string $parentName, ?PDFValue $partialName) : string
    {
        if (!$partialName instanceof PDFValueString) {
            return $parentName;
        }
        $name = $this->decodeText($partialName);
        return $parentName === '' ? $name : $parentName . '.' . $name;
    }
    private function decodeText(PDFValueString $text) : string
    {
        $bytes = (string) $text->val();
        if ($text instanceof PDFValueHexString) {
            $hex = (string) \preg_replace('/[^0-9A-Fa-f]/', '', $bytes);
            $bytes = (string) \hex2bin(\strlen($hex) % 2 === 0 ? $hex : $hex . '0');
        } else {
            $bytes = (string) \preg_replace_callback('/\\\\(?:([0-7]{1,3})|(\\r\\n|\\r|\\n)|(.))/s', static fn(array $match): string => match (\true) {
                ($match[1] ?? '') !== '' => \chr((int) \octdec($match[1]) & 0xff),
                ($match[2] ?? '') !== '' => '',
                default => self::ESCAPES[$match[3]] ?? $match[3],
            }, (string) \preg_replace('/\\r\\n?/', "\n", $bytes));
        }
        if (\str_starts_with($bytes, "\xfe\xff")) {
            return $this->utf16BeToUtf8(\substr($bytes, 2));
        }
        if (\str_starts_with($bytes, "﻿")) {
            return \substr($bytes, 3);
        }
        // Many writers store UTF-8 without the marker. Otherwise it is PDFDocEncoding.
        return (string) \preg_replace_callback(\preg_match('//u', $bytes) === 1 ? '/[\\x18-\\x1F]/' : '/[\\x18-\\x1F\\x80-\\xFF]/', static fn(array $match): string => self::codePointToUtf8(self::PDF_DOC_ENCODING[\ord($match[0])] ?? \ord($match[0])), $bytes);
    }
    private function utf16BeToUtf8(string $bytes) : string
    {
        $text = '';
        $units = \array_values(\unpack('n*', $bytes) ?: []);
        for ($i = 0, $count = \count($units); $i < $count; $i++) {
            $code = $units[$i];
            $low = $units[$i + 1] ?? 0;
            if ($code >= 0xd800 && $code <= 0xdbff && $low >= 0xdc00 && $low <= 0xdfff) {
                $code = 0x10000 + ($code - 0xd800 << 10) + ($low - 0xdc00);
                $i++;
            }
            $text .= self::codePointToUtf8($code);
        }
        return $text;
    }
    private static function codePointToUtf8(int $code) : string
    {
        return match (\true) {
            $code < 0x80 => \chr($code),
            $code < 0x800 => \chr(0xc0 | $code >> 6) . \chr(0x80 | $code & 0x3f),
            $code < 0x10000 => \chr(0xe0 | $code >> 12) . \chr(0x80 | $code >> 6 & 0x3f) . \chr(0x80 | $code & 0x3f),
            default => \chr(0xf0 | $code >> 18) . \chr(0x80 | $code >> 12 & 0x3f) . \chr(0x80 | $code >> 6 & 0x3f) . \chr(0x80 | $code & 0x3f),
        };
    }
    private function pageOf(PdfDocument $pdfDocument, PDFObject $widget) : ?int
    {
        $pageInfo = $pdfDocument->getPageInfo();
        $pageOid = ($widget['P'] ?? null)?->asObjectReferenceOrNull();
        $fallback = null;
        for ($index = 0; ($page = $pageInfo->getPage($index)) !== null; $index++) {
            if ($page->getOid() === $pageOid) {
                return $index;
            }
            // /P is optional.
            if ($fallback === null && \in_array($widget->getOid(), $this->references($pdfDocument, $page['Annots'] ?? null), \true)) {
                $fallback = $index;
            }
        }
        return $fallback;
    }
    /**
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function rect(PdfDocument $pdfDocument, ?PDFValue $value) : array
    {
        $list = $this->listOf($pdfDocument, $value);
        $coordinates = \preg_replace_callback('/\\b(\\d+)\\s+\\d+\\s+R\\b/', static fn(array $match): string => (string) $pdfDocument->getObject((int) $match[1])?->getScalarValue(), $list === null ? '' : \implode(' ', $list->val()));
        $numbers = \preg_split('/\\s+/', (string) $coordinates, -1, \PREG_SPLIT_NO_EMPTY);
        if (!\is_array($numbers) || \count($numbers) !== 4) {
            return [0.0, 0.0, 0.0, 0.0];
        }
        [$x1, $y1, $x2, $y2] = \array_map(\floatval(...), $numbers);
        // Any two opposite corners are valid (ISO 32000-1, 7.9.5).
        return [\min($x1, $x2), \min($y1, $y2), \max($x1, $x2), \max($y1, $y2)];
    }
    /**
     * @return list<int>
     */
    private function references(PdfDocument $pdfDocument, ?PDFValue $value) : array
    {
        $references = $this->listOf($pdfDocument, $value)?->asObjectReferenceOrNull();
        return \is_array($references) ? \array_values($references) : [];
    }
    private function listOf(PdfDocument $pdfDocument, ?PDFValue $value) : ?PDFValueList
    {
        return $value instanceof PDFValueList ? $value : $this->resolve($pdfDocument, $value)?->getListValue();
    }
    /** Any value of a dictionary can be a reference to an object that holds it, and null is the same as absent. */
    private function direct(PdfDocument $pdfDocument, ?PDFValue $value) : ?PDFValue
    {
        if (\is_int($value?->asObjectReferenceOrNull())) {
            $object = $this->resolve($pdfDocument, $value);
            $value = $object === null ? null : $object->getScalarValue() ?? $value;
        }
        return (string) $value === 'null' ? null : $value;
    }
    private function resolve(PdfDocument $pdfDocument, ?PDFValue $value) : ?PDFObject
    {
        $reference = $value?->asObjectReferenceOrNull();
        return \is_int($reference) ? $pdfDocument->getObject($reference) : null;
    }
}
