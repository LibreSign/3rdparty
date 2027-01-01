<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfCore\Service;

use OCA\Libresign\Vendor\SignerPHP\PdfCore\Exception\PdfCoreStructureException;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\Metadata;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\PdfDocument;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\PDFObject;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\PdfValue\PDFValue;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\PdfValue\PDFValueList;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\PdfValue\PDFValueObject;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\PdfValue\PDFValueReference;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\PdfValue\PDFValueSimple;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\PdfValue\PDFValueString;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\SignatureAppearance;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\SignatureField;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\SignatureObject;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\Utils\Str;
/** @internal */
final class SignatureObjectAssembler
{
    public function __construct(private readonly SignatureFieldFinder $fieldFinder = new SignatureFieldFinder())
    {
    }
    /**
     * @param  string|null  $fieldName  Fully qualified name of an existing, unsigned signature field. The
     *                                  signature takes its page and rectangle, and the ones of the
     *                                  appearance are ignored. A new field is created when null.
     */
    public function assemble(PdfDocument $pdfDocument, SignatureAppearance $appearance, Metadata $metadata, ?int $certificationLevel = null, ?string $fieldName = null) : SignatureObject
    {
        $rootObject = $this->resolveRootObject($pdfDocument);
        $signatureObject = $fieldName === null ? $this->attachToNewField($pdfDocument, $rootObject, $appearance) : $this->attachToExistingField($pdfDocument, $rootObject, $appearance, $fieldName);
        $this->applyCertificationIfRequested($pdfDocument, $rootObject, $signatureObject, $certificationLevel);
        return $signatureObject->withName($metadata->getName())->withLocation($metadata->getLocation())->withReason($metadata->getReason())->withContactInfo($metadata->getContactInfo());
    }
    private function attachToNewField(PdfDocument $pdfDocument, PDFObject $rootObject, SignatureAppearance $appearance) : SignatureObject
    {
        $pageObject = $this->resolvePageObject($pdfDocument, $appearance->getPageToAppear());
        $annotationObject = $this->buildAnnotationObject($pdfDocument, $pageObject, $appearance->getRect());
        $signatureObject = $pdfDocument->createObject([], SignatureObject::class, \false);
        \assert($signatureObject instanceof SignatureObject);
        $annotationObject['V'] = new PDFValueReference($signatureObject->getOid());
        if ($this->isVisible($appearance)) {
            $annotationObject = $this->generateAppearance($pdfDocument, $pageObject, $annotationObject, $appearance);
        }
        $annotationList = $this->resolveListValue($pdfDocument, $pageObject['Annots'] ?? new PDFValueList(), 'annotation list', fallbackWhenMissingReference: \true);
        $annotationList->push(new PDFValueReference($annotationObject->getOid()));
        $pageObject['Annots'] = $annotationList;
        $acroFormObject = $this->resolveOrCreateAcroForm($pdfDocument, $rootObject);
        $acroFormObject['SigFlags'] = 3;
        $fieldsList = $this->resolveListValue($pdfDocument, $acroFormObject['Fields'] ?? new PDFValueList(), 'AcroForm fields');
        $fieldsList->push(new PDFValueReference($annotationObject->getOid()));
        $acroFormObject['Fields'] = $fieldsList;
        $pdfDocument->addObject($pageObject);
        $this->registerAcroForm($pdfDocument, $rootObject, $acroFormObject);
        return $signatureObject;
    }
    private function attachToExistingField(PdfDocument $pdfDocument, PDFObject $rootObject, SignatureAppearance $appearance, string $fieldName) : SignatureObject
    {
        $field = $this->findUnsignedField($pdfDocument, $fieldName);
        $widgetObject = $pdfDocument->getObject($field->widgetOid);
        $fieldObject = $field->fieldOid === $field->widgetOid ? $widgetObject : $pdfDocument->getObject($field->fieldOid);
        if ($widgetObject === null || $fieldObject === null) {
            throw new PdfCoreStructureException('Could not resolve the signature field "' . $fieldName . '".');
        }
        $signatureObject = $pdfDocument->createObject([], SignatureObject::class, \false);
        \assert($signatureObject instanceof SignatureObject);
        if ($field->page !== null && $field->hasVisibleRectangle() && $this->isVisible($appearance)) {
            $originalRect = $widgetObject['Rect'];
            [$llx, $lly, $urx, $ury] = $field->rect;
            // Only the size matters here: the field keeps its own rectangle.
            $widgetObject = $this->generateAppearance($pdfDocument, $this->resolvePageObject($pdfDocument, $field->page), $widgetObject, (clone $appearance)->addSignAppearanceInPage($field->page)->withRect([0, 0, $urx - $llx, $ury - $lly]));
            $widgetObject['Rect'] = $originalRect;
        }
        // Last, so a failure above does not leave the field as signed.
        $fieldObject['V'] = new PDFValueReference($signatureObject->getOid());
        $acroForm = $this->resolveOrCreateAcroForm($pdfDocument, $rootObject);
        $acroForm['SigFlags'] = 3;
        $pdfDocument->addObject($widgetObject);
        $pdfDocument->addObject($fieldObject);
        $this->registerAcroForm($pdfDocument, $rootObject, $acroForm);
        return $signatureObject;
    }
    private function findUnsignedField(PdfDocument $pdfDocument, string $fieldName) : SignatureField
    {
        foreach ($this->fieldFinder->find($pdfDocument) as $field) {
            if ($field->name !== $fieldName) {
                continue;
            }
            if ($field->signed) {
                throw new PdfCoreStructureException('The signature field "' . $fieldName . '" is already signed.');
            }
            return $field;
        }
        throw new PdfCoreStructureException('The document has no signature field named "' . $fieldName . '".');
    }
    private function isVisible(SignatureAppearance $appearance) : bool
    {
        return $appearance->getBackgroundImage() !== null || $appearance->getXObject() !== null || $appearance->getSignatureImage() !== null;
    }
    private function generateAppearance(PdfDocument $pdfDocument, PDFObject $pageObject, PDFObject $annotationObject, SignatureAppearance $appearance) : PDFObject
    {
        return $appearance->withPageRotate($pageObject['Rotate'] ?? new PDFValueSimple(0))->withAnnotationObject($annotationObject)->withPdfDocument($pdfDocument)->generate();
    }
    /** An inline /AcroForm has no object of its own: it is written with the catalog. */
    private function registerAcroForm(PdfDocument $pdfDocument, PDFObject $rootObject, PDFObject|PDFValueObject $acroForm) : void
    {
        $pdfDocument->addObject($acroForm instanceof PDFObject ? $acroForm : $rootObject);
    }
    private function resolveRootObject(PdfDocument $pdfDocument) : PDFObject
    {
        $root = $pdfDocument->getTrailerObject()['Root'] ?? null;
        if ($root === null || ($root = $root->asObjectReferenceOrNull()) === null || \is_array($root)) {
            throw new PdfCoreStructureException('Could not find the root object from the trailer');
        }
        $rootObject = $pdfDocument->getObject($root);
        if ($rootObject === null) {
            throw new PdfCoreStructureException('Invalid root object');
        }
        return $rootObject;
    }
    private function resolvePageObject(PdfDocument $pdfDocument, int $pageIndex) : PDFObject
    {
        $pageObject = $pdfDocument->getPageInfo()->getPage($pageIndex);
        if ($pageObject === null) {
            throw new PdfCoreStructureException('Invalid page');
        }
        return $pageObject;
    }
    private function resolveListValue(PdfDocument $pdfDocument, PDFValue $value, string $context, bool $fallbackWhenMissingReference = \false) : PDFValueList
    {
        if ($value instanceof PDFValueList) {
            return new PDFValueList($value->val());
        }
        $reference = $value->asObjectReferenceOrNull();
        if ($reference !== null && !\is_array($reference)) {
            $listObject = $pdfDocument->getObject($reference);
            if ($listObject === null) {
                if ($fallbackWhenMissingReference) {
                    return new PDFValueList();
                }
                throw new PdfCoreStructureException('Could not resolve ' . $context . ' object');
            }
            return new PDFValueList(\array_values($listObject->getValue()->val()));
        }
        if ($value instanceof PDFValueObject) {
            return new PDFValueList(\array_values($value->val()));
        }
        return new PDFValueList();
    }
    private function resolveOrCreateAcroForm(PdfDocument $pdfDocument, PDFObject $rootObject) : PDFObject|PDFValueObject
    {
        if (!isset($rootObject['AcroForm'])) {
            $acroFormObject = $pdfDocument->createObject(['Fields' => new PDFValueList()]);
            $rootObject['AcroForm'] = new PDFValueReference($acroFormObject->getOid());
            $pdfDocument->addObject($rootObject);
            return $acroFormObject;
        }
        $acroForm = $rootObject['AcroForm'];
        if ($acroForm instanceof PDFValueObject) {
            return $acroForm;
        }
        if (($reference = $acroForm->asObjectReferenceOrNull()) !== null && !\is_array($reference)) {
            $resolvedAcroForm = $pdfDocument->getObject($reference);
            if ($resolvedAcroForm === null) {
                throw new PdfCoreStructureException('Could not resolve AcroForm object');
            }
            return $resolvedAcroForm;
        }
        throw new PdfCoreStructureException('Invalid AcroForm dictionary');
    }
    /**
     * @param  array<int, int|float>  $rect
     */
    private function buildAnnotationObject(PdfDocument $pdfDocument, PDFObject $pageObject, array $rect) : PDFObject
    {
        return $pdfDocument->createObject(['Type' => '/Annot', 'Subtype' => '/Widget', 'FT' => '/Sig', 'V' => new PDFValueString(''), 'T' => new PDFValueString('Signature' . Str::random()), 'P' => new PDFValueReference($pageObject->getOid()), 'Rect' => $rect, 'F' => 132]);
    }
    private function applyCertificationIfRequested(PdfDocument $pdfDocument, PDFObject $rootObject, SignatureObject $signatureObject, ?int $certificationLevel) : void
    {
        if ($certificationLevel === null) {
            return;
        }
        if (isset($rootObject['Perms']) && $this->hasExistingDocMdp($pdfDocument, $rootObject['Perms'])) {
            return;
        }
        $signatureObject['Reference'] = new PDFValueList([new PDFValueObject(['Type' => '/SigRef', 'TransformMethod' => '/DocMDP', 'Data' => new PDFValueReference($rootObject->getOid()), 'TransformParams' => new PDFValueObject(['Type' => '/TransformParams', 'V' => '/1.2', 'P' => $certificationLevel])])]);
        $this->setPermsEntry($pdfDocument, $rootObject, 'DocMDP', new PDFValueReference($signatureObject->getOid()));
    }
    private function hasExistingDocMdp(PdfDocument $pdfDocument, PDFValue $permsValue) : bool
    {
        if ($permsValue instanceof PDFValueObject) {
            return isset($permsValue['DocMDP']);
        }
        $reference = $permsValue->asObjectReferenceOrNull();
        if ($reference === null || \is_array($reference)) {
            return \false;
        }
        $permsObject = $pdfDocument->getObject($reference);
        if ($permsObject === null) {
            return \false;
        }
        return isset($permsObject['DocMDP']);
    }
    /**
     * Writes an entry into the catalog's /Perms dictionary (ISO 32000-1, 12.8.4),
     * whether /Perms is missing, inline or an indirect object.
     */
    private function setPermsEntry(PdfDocument $pdfDocument, PDFObject $rootObject, string $key, PDFValue $value) : void
    {
        $perms = $rootObject['Perms'] ?? null;
        if ($perms !== null && !$perms instanceof PDFValueObject) {
            $reference = $perms->asObjectReferenceOrNull();
            if ($reference !== null && !\is_array($reference)) {
                $permsObject = $pdfDocument->getObject($reference);
                if ($permsObject === null) {
                    throw new PdfCoreStructureException('Could not resolve existing Perms object.');
                }
                $permsObject[$key] = $value;
                $pdfDocument->addObject($permsObject);
                return;
            }
        }
        $entries = $perms instanceof PDFValueObject ? $perms->val() : [];
        $entries[$key] = $value;
        $rootObject['Perms'] = new PDFValueObject($entries);
        $pdfDocument->addObject($rootObject);
    }
}
