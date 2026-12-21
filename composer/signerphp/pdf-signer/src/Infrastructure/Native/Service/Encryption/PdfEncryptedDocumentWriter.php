<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Encryption;

/**
 * Writes an object graph as a complete, single-revision PDF with every string and stream
 * encrypted by the given security handler (ISO 32000-2 §7.6.2).
 *
 * Not encrypted: the /Encrypt dictionary itself, the trailer /ID, the /Contents of signature
 * dictionaries and, when /EncryptMetadata is false, metadata streams.
 * @internal
 */
final class PdfEncryptedDocumentWriter
{
    /**
     * @param  array{0: string, 1: string}  $documentId
     */
    public function write(PdfObjectGraph $graph, StandardSecurityHandlerInterface $handler, array $documentId, bool $encryptMetadata) : string
    {
        $objects = $graph->objects;
        $rootNumber = self::referencedObjectNumber($graph->trailer->rawToken('Root'));
        $extensionLevel = $handler->adobeExtensionLevel();
        if ($extensionLevel !== null && $rootNumber !== null && isset($objects[$rootNumber])) {
            $objects[$rootNumber] = self::withAdobeExtension($objects[$rootNumber], $extensionLevel);
        }
        $version = \version_compare($graph->version, $handler->minimumPdfVersion(), '<') ? $handler->minimumPdfVersion() : $graph->version;
        $output = "%PDF-{$version}\n%\xe2\xe3\xcf\xd3\n";
        /** @var array<int, array{0: int, 1: int}> $offsets */
        $offsets = [];
        foreach ($objects as $object) {
            $offsets[$object->objectNumber] = [\strlen($output), $object->generation];
            $output .= PdfObjectSerializer::writeObject($object, $handler, $encryptMetadata);
        }
        $encryptNumber = ($objects === [] ? 0 : \max(\array_keys($objects))) + 1;
        $offsets[$encryptNumber] = [\strlen($output), 0];
        $output .= $encryptNumber . " 0 obj\n" . PdfObjectSerializer::serialize($handler->encryptionDictionary(), null) . "\nendobj\n";
        $xrefOffset = \strlen($output);
        $output .= PdfCrossReferenceTable::complete($offsets);
        $trailer = new PdfDictionaryNode([['Size', new PdfRawNode((string) ($encryptNumber + 1))], ['Root', new PdfRawNode((string) $graph->trailer->rawToken('Root'))]]);
        $info = $graph->trailer->rawToken('Info');
        if ($info !== null && isset($objects[(int) self::referencedObjectNumber($info)])) {
            $trailer->set('Info', new PdfRawNode($info));
        }
        $trailer->set('ID', new PdfArrayNode([new PdfStringNode($documentId[0]), new PdfStringNode($documentId[1])]));
        $trailer->set('Encrypt', new PdfRawNode($encryptNumber . ' 0 R'));
        return $output . 'trailer' . "\n" . PdfObjectSerializer::serialize($trailer, null) . "\nstartxref\n" . $xrefOffset . "\n%%EOF\n";
    }
    private static function withAdobeExtension(PdfIndirectObject $catalog, int $level) : PdfIndirectObject
    {
        if (!$catalog->value instanceof PdfDictionaryNode) {
            return $catalog;
        }
        $adobe = new PdfDictionaryNode([['BaseVersion', new PdfRawNode('/1.7')], ['ExtensionLevel', new PdfRawNode((string) $level)]]);
        $extensions = $catalog->value->get('Extensions');
        if ($extensions instanceof PdfDictionaryNode) {
            $existing = $extensions->get('ADBE');
            if ($existing !== null && !$existing instanceof PdfDictionaryNode) {
                return $catalog;
            }
            // A level the document already declares is kept when it covers the encryption; a lower one is raised.
            $existingLevel = $existing?->rawToken('ExtensionLevel');
            if ($existingLevel !== null && \ctype_digit($existingLevel) && (int) $existingLevel >= $level) {
                return $catalog;
            }
            $extensions = (clone $extensions)->set('ADBE', $adobe);
        } elseif ($extensions === null) {
            $extensions = new PdfDictionaryNode([['ADBE', $adobe]]);
        } else {
            return $catalog;
        }
        $value = (clone $catalog->value)->set('Extensions', $extensions);
        return new PdfIndirectObject($catalog->objectNumber, $catalog->generation, $value, $catalog->stream);
    }
    private static function referencedObjectNumber(?string $reference) : ?int
    {
        if ($reference === null || \preg_match('/^(\\d+) \\d+ R$/', $reference, $matches) !== 1) {
            return null;
        }
        return (int) $matches[1];
    }
}
