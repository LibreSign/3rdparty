<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Encryption;

use OCA\Libresign\Vendor\SignerPHP\PdfCore\PdfDocument;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\Service\PdfDocumentPreparer;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\Struct;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\ProtectionProcessException;
/**
 * Loads every live object of the latest revision of a PDF, unpacking object streams,
 * so the document can be written again as a single, non-incremental revision.
 *
 * pdf-core resolves the cross-reference data (tables and streams, including /Prev chains)
 * and decodes object streams; object bodies are parsed with {@see PdfSyntaxParser} so that
 * every value, including strings and non-dictionary objects, round-trips exactly.
 * @internal
 */
final class PdfObjectGraphReader
{
    public function __construct(private readonly PdfDocumentPreparer $documentPreparer = new PdfDocumentPreparer())
    {
    }
    /**
     * @param  OpenedStandardSecurityHandler|null  $decryptor  required to read an encrypted document; its objects
     *                                                         are returned in clear, the /Encrypt dictionary as is
     */
    public function read(string $pdfContent, ?OpenedStandardSecurityHandler $decryptor = null) : PdfObjectGraph
    {
        if (\preg_match('/%PDF-(\\d\\.\\d)/', \substr($pdfContent, 0, 1024), $matches) !== 1) {
            throw new ProtectionProcessException('Input is not a PDF document: header not found.');
        }
        $document = $decryptor === null ? $this->documentPreparer->prepare($pdfContent) : self::prepareStructure($pdfContent);
        $trailer = (new PdfSyntaxParser((string) $document->getTrailerObject()))->parseValue();
        if (!$trailer instanceof PdfDictionaryNode || !$trailer->has('Root')) {
            throw new ProtectionProcessException('PDF trailer has no /Root entry.');
        }
        $encryptObjectNumber = null;
        if (self::encryptEntry($trailer) !== null) {
            if ($decryptor === null) {
                throw new ProtectionProcessException('PDF document is already encrypted.');
            }
            $encryptObjectNumber = self::referencedObjectNumber($trailer->rawToken('Encrypt'));
        }
        $objects = [];
        /** @var array<int, array{content: string, offsets: array<int, int>}> $objectStreams */
        $objectStreams = [];
        // Every object is read before any is decrypted, so a stream's /Crypt parameters stored in another
        // object can be looked up whatever the order of the cross-reference entries.
        /** @var array<int, array{0: PdfIndirectObject, 1: bool}> $read object and whether it is stored directly */
        $read = [];
        foreach ($document->getXrefEntries() as $objectNumber => $entry) {
            if ($objectNumber === 0 || $entry->isFree()) {
                continue;
            }
            $read[$objectNumber] = [$entry->isDirectOffset() ? $this->readDirectObject($pdfContent, $objectNumber, (int) $entry->offset()) : $this->readCompressedObject($document, $objectStreams, $objectNumber, (int) $entry->objectStreamId(), $pdfContent, $decryptor), $entry->isDirectOffset()];
        }
        $resolve = static fn(int $objectNumber): ?PdfNode => ($read[$objectNumber][0] ?? null)?->value;
        foreach ($read as $objectNumber => [$object, $isDirect]) {
            if ($decryptor !== null && $isDirect && $objectNumber !== $encryptObjectNumber) {
                $object = $this->decryptObject($object, $decryptor, $resolve);
            }
            if (!$this->isStructuralObject($object)) {
                $objects[$objectNumber] = $decryptor === null ? self::withoutIdentityCryptFilter($object, $resolve) : $object;
            }
        }
        \ksort($objects);
        return new PdfObjectGraph($matches[1], $trailer, $objects);
    }
    /**
     * The latest trailer and, for an encrypted document, its /Encrypt dictionary and object number
     * (the encryption dictionary is never stored in an object stream, §7.5.7).
     *
     * @return array{trailer: PdfDictionaryNode, encrypt: PdfDictionaryNode|null, encryptObjectNumber: int|null}
     */
    public function encryption(string $pdfContent) : array
    {
        $document = self::prepareStructure($pdfContent);
        $trailer = (new PdfSyntaxParser((string) $document->getTrailerObject()))->parseValue();
        if (!$trailer instanceof PdfDictionaryNode) {
            throw new ProtectionProcessException('PDF trailer is not a dictionary.');
        }
        $encrypt = self::encryptEntry($trailer);
        if ($encrypt === null) {
            return ['trailer' => $trailer, 'encrypt' => null, 'encryptObjectNumber' => null];
        }
        if ($encrypt instanceof PdfDictionaryNode) {
            return ['trailer' => $trailer, 'encrypt' => $encrypt, 'encryptObjectNumber' => null];
        }
        $number = self::referencedObjectNumber($encrypt instanceof PdfRawNode ? $encrypt->token : null);
        $entry = $number === null ? null : $document->getXrefEntries()[$number] ?? null;
        if ($number === null || $entry === null || !$entry->isDirectOffset()) {
            throw new ProtectionProcessException('Could not resolve the /Encrypt dictionary.');
        }
        $dictionary = $this->readDirectObject($pdfContent, $number, (int) $entry->offset())->value;
        if (!$dictionary instanceof PdfDictionaryNode) {
            throw new ProtectionProcessException('The /Encrypt entry is not a dictionary.');
        }
        return ['trailer' => $trailer, 'encrypt' => $dictionary, 'encryptObjectNumber' => $number];
    }
    /**
     * Cross-reference data, trailer and revisions only. pdf-core's preparer also walks the page tree,
     * which it cannot do when the pages sit in an encrypted object stream.
     */
    private static function prepareStructure(string $pdfContent) : PdfDocument
    {
        $document = new PdfDocument();
        $document->setBufferFromString($pdfContent);
        $structure = Struct::new()->withPdfDocument($document)->parse();
        $document->setPdfVersion($structure->version);
        if ($structure->trailer !== null) {
            $document->setTrailerObject($structure->trailer);
        }
        $document->setXrefPosition($structure->xrefPosition);
        $document->setXrefTable($structure->xrefTable);
        $document->setXrefTableVersion($structure->xrefVersion);
        $document->setRevisions($structure->revisions);
        $numbers = \array_keys($structure->xrefTable);
        $document->setMaxOid($numbers === [] ? 0 : (int) \max($numbers));
        return $document;
    }
    /**
     * @param  list<int>  $resolving  objects whose indirect /Length is being resolved, outermost first
     */
    private function readDirectObject(string $pdfContent, int $objectNumber, int $offset, array $resolving = []) : PdfIndirectObject
    {
        $parser = new PdfSyntaxParser($pdfContent, $offset);
        $header = $parser->readObjectHeader();
        if ($header === null || $header[0] !== $objectNumber) {
            $parser = new PdfSyntaxParser($pdfContent, $this->locateObjectHeader($pdfContent, $objectNumber));
            $header = (array) $parser->readObjectHeader();
        }
        $generation = $header[1] ?? 0;
        $value = $parser->parseValue();
        if ($parser->readKeyword() !== 'stream') {
            return new PdfIndirectObject($objectNumber, $generation, $value);
        }
        if (!$value instanceof PdfDictionaryNode) {
            throw new ProtectionProcessException(\sprintf('Stream object %d has no dictionary.', $objectNumber));
        }
        $stream = $this->readStreamData($pdfContent, $parser->position(), $this->resolveStreamLength($pdfContent, $value, [...$resolving, $objectNumber]));
        return new PdfIndirectObject($objectNumber, $generation, $value, $stream);
    }
    private function locateObjectHeader(string $pdfContent, int $objectNumber) : int
    {
        $pattern = '/(?<![0-9])' . $objectNumber . '[\\0\\t\\n\\f\\r ]+[0-9]+[\\0\\t\\n\\f\\r ]+obj\\b/';
        if (\preg_match_all($pattern, $pdfContent, $matches, \PREG_OFFSET_CAPTURE) < 1) {
            throw new ProtectionProcessException(\sprintf('Could not locate object %d in the PDF.', $objectNumber));
        }
        $last = \array_pop($matches[0]);
        return $last === null ? 0 : $last[1];
    }
    /**
     * @param  list<int>  $resolving  the stream being read and the objects it was reached from
     */
    private function resolveStreamLength(string $pdfContent, PdfDictionaryNode $dictionary, array $resolving) : ?int
    {
        $length = $dictionary->rawToken('Length');
        if ($length === null) {
            return null;
        }
        if (\ctype_digit($length)) {
            return (int) $length;
        }
        // A /Length that refers back to an object in the chain is cyclic: §7.3.8.1 fallback to "endstream".
        if (\preg_match('/^(\\d+) \\d+ R$/', $length, $matches) !== 1 || \in_array((int) $matches[1], $resolving, \true)) {
            return null;
        }
        try {
            $lengthObject = $this->readDirectObject($pdfContent, (int) $matches[1], $this->locateObjectHeader($pdfContent, (int) $matches[1]), $resolving);
        } catch (ProtectionProcessException) {
            return null;
        }
        $value = $lengthObject->value;
        return $value instanceof PdfRawNode && \ctype_digit($value->token) ? (int) $value->token : null;
    }
    private function readStreamData(string $pdfContent, int $afterKeyword, ?int $length) : string
    {
        $start = $afterKeyword;
        if (\substr($pdfContent, $start, 2) === "\r\n") {
            $start += 2;
        } elseif (\in_array(\substr($pdfContent, $start, 1), ["\n", "\r"], \true)) {
            $start++;
        }
        if ($length !== null && $length >= 0) {
            $afterData = new PdfSyntaxParser($pdfContent, $start + $length);
            if ($afterData->readKeyword() === 'endstream') {
                return \substr($pdfContent, $start, $length);
            }
        }
        // §7.3.8.1 fallback for a wrong or unresolvable /Length: the data ends at the EOL before "endstream".
        $end = \strpos($pdfContent, 'endstream', $start);
        if ($end === \false) {
            throw new ProtectionProcessException('Unterminated stream in PDF document.');
        }
        $data = \substr($pdfContent, $start, $end - $start);
        if (\str_ends_with($data, "\r\n")) {
            return \substr($data, 0, -2);
        }
        return \str_ends_with($data, "\n") || \str_ends_with($data, "\r") ? \substr($data, 0, -1) : $data;
    }
    /**
     * @param  array<int, array{content: string, offsets: array<int, int>}>  $objectStreams
     */
    private function readCompressedObject(PdfDocument $document, array &$objectStreams, int $objectNumber, int $streamNumber, string $pdfContent, ?OpenedStandardSecurityHandler $decryptor) : PdfIndirectObject
    {
        if (!isset($objectStreams[$streamNumber])) {
            $objectStreams[$streamNumber] = $decryptor === null ? $this->decodeObjectStream($document, $streamNumber) : $this->decodeEncryptedObjectStream($document, $streamNumber, $pdfContent, $decryptor);
        }
        $objectStream = $objectStreams[$streamNumber];
        if (!isset($objectStream['offsets'][$objectNumber])) {
            throw new ProtectionProcessException(\sprintf('Object %d not found in object stream %d.', $objectNumber, $streamNumber));
        }
        $parser = new PdfSyntaxParser($objectStream['content'], $objectStream['offsets'][$objectNumber]);
        return new PdfIndirectObject($objectNumber, 0, $parser->parseValue());
    }
    /**
     * @return array{content: string, offsets: array<int, int>}
     */
    private function decodeObjectStream(PdfDocument $document, int $streamNumber) : array
    {
        $stream = $document->findObject($streamNumber);
        $first = $stream?->getField('First')?->asIntOrNull();
        $count = $stream?->getField('N')?->asIntOrNull();
        if ($stream === null || $first === null || $count === null) {
            throw new ProtectionProcessException(\sprintf('Invalid object stream %d.', $streamNumber));
        }
        $content = $stream->getStream(\false);
        \preg_match_all('/\\d+/', \substr($content, 0, $first), $numbers);
        $offsets = [];
        $pairs = \array_chunk($numbers[0], 2);
        foreach (\array_slice($pairs, 0, $count) as $pair) {
            if (\count($pair) === 2) {
                $offsets[(int) $pair[0]] = $first + (int) $pair[1];
            }
        }
        return ['content' => $content, 'offsets' => $offsets];
    }
    /**
     * An encrypted object stream is decrypted as a whole before being decompressed; the objects
     * inside it are not encrypted individually (§7.6.2).
     *
     * @return array{content: string, offsets: array<int, int>}
     */
    private function decodeEncryptedObjectStream(PdfDocument $document, int $streamNumber, string $pdfContent, OpenedStandardSecurityHandler $decryptor) : array
    {
        $entry = $document->getXrefEntries()[$streamNumber] ?? null;
        if ($entry === null || !$entry->isDirectOffset()) {
            throw new ProtectionProcessException(\sprintf('Invalid object stream %d.', $streamNumber));
        }
        $stream = $this->readDirectObject($pdfContent, $streamNumber, (int) $entry->offset());
        $dictionary = $stream->value;
        $first = $dictionary instanceof PdfDictionaryNode ? $dictionary->rawToken('First') : null;
        $count = $dictionary instanceof PdfDictionaryNode ? $dictionary->rawToken('N') : null;
        if (!$dictionary instanceof PdfDictionaryNode || $stream->stream === null || $first === null || $count === null || !\ctype_digit($first) || !\ctype_digit($count)) {
            throw new ProtectionProcessException(\sprintf('Invalid object stream %d.', $streamNumber));
        }
        $data = $decryptor->decrypt($stream->stream, $streamNumber, $stream->generation);
        $filter = $dictionary->get('Filter');
        $filterName = $filter instanceof PdfArrayNode && \count($filter->items) === 1 ? $filter->items[0] : $filter;
        if ($filterName !== null) {
            if (!$filterName instanceof PdfRawNode || $filterName->token !== '/FlateDecode' || $dictionary->has('DecodeParms')) {
                throw new ProtectionProcessException(\sprintf('Unsupported filter on encrypted object stream %d.', $streamNumber));
            }
            $inflated = @\gzuncompress($data);
            if ($inflated === \false) {
                throw new ProtectionProcessException(\sprintf('Could not decompress encrypted object stream %d.', $streamNumber));
            }
            $data = $inflated;
        }
        \preg_match_all('/\\d+/', \substr($data, 0, (int) $first), $numbers);
        $offsets = [];
        foreach (\array_slice(\array_chunk($numbers[0], 2), 0, (int) $count) as $pair) {
            if (\count($pair) === 2) {
                $offsets[(int) $pair[0]] = (int) $first + (int) $pair[1];
            }
        }
        return ['content' => $data, 'offsets' => $offsets];
    }
    /**
     * Decrypts the strings and the stream of a directly stored object. Not encrypted in the file, so
     * left as is: the /Contents of signature dictionaries, cross-reference streams and, when
     * /EncryptMetadata is false, metadata streams (§7.6.2).
     */
    /**
     * @param  \Closure(int): ?PdfNode  $resolve  value of an indirect object of the document
     */
    private function decryptObject(PdfIndirectObject $object, OpenedStandardSecurityHandler $decryptor, \Closure $resolve) : PdfIndirectObject
    {
        // Cross-reference streams, including the strings of their dictionary (/ID), are never encrypted.
        if ($object->value instanceof PdfDictionaryNode && $object->value->rawToken('Type') === '/XRef') {
            return $object;
        }
        $decrypt = static fn(string $bytes): string => $decryptor->decrypt($bytes, $object->objectNumber, $object->generation);
        $value = $object->value instanceof PdfDictionaryNode && PdfObjectSerializer::isSignatureDictionary($object->value) ? self::mapDictionary($object->value, static fn(string $key, PdfNode $entry): PdfNode => $key === 'Contents' ? $entry : self::decryptNode($entry, $decrypt)) : self::decryptNode($object->value, $decrypt);
        $stream = $object->stream;
        if ($stream !== null && $value instanceof PdfDictionaryNode) {
            $crypt = self::cryptFilter($value, $object->objectNumber, $resolve);
            if ($crypt === null) {
                $clear = $value->rawToken('Type') === '/Metadata' && !$decryptor->encryptMetadata;
                $stream = $clear ? $stream : $decrypt($stream);
            } else {
                [$name, $value] = $crypt;
                if ($name !== '/Identity' && $name !== $decryptor->streamFilterName()) {
                    throw self::unsupportedCryptFilter($name, $object->objectNumber);
                }
                $stream = $name === '/Identity' ? $stream : $decrypt($stream);
            }
        }
        return new PdfIndirectObject($object->objectNumber, $object->generation, $value, $stream);
    }
    /**
     * A clear document can only carry the /Identity crypt filter (§7.4.10), which leaves the data as is.
     * It is dropped so that the document's own encryption applies to the stream once it is protected.
     */
    /**
     * @param  \Closure(int): ?PdfNode  $resolve  value of an indirect object of the document
     */
    private static function withoutIdentityCryptFilter(PdfIndirectObject $object, \Closure $resolve) : PdfIndirectObject
    {
        $crypt = $object->stream !== null && $object->value instanceof PdfDictionaryNode ? self::cryptFilter($object->value, $object->objectNumber, $resolve) : null;
        if ($crypt === null) {
            return $object;
        }
        if ($crypt[0] !== '/Identity') {
            throw self::unsupportedCryptFilter($crypt[0], $object->objectNumber);
        }
        return new PdfIndirectObject($object->objectNumber, $object->generation, $crypt[1], $object->stream);
    }
    /**
     * The crypt filter a stream names in its own /Filter (ISO 32000-2 §7.4.10), and the stream dictionary
     * without it, so the filter is not applied again: its /Name in the matching /DecodeParms, /Identity
     * when absent. The /Crypt filter has to come first, before any decoding filter.
     *
     * @param  \Closure(int): ?PdfNode  $resolve  value of an indirect object of the document
     * @return array{0: string, 1: PdfDictionaryNode}|null null when the stream has no /Crypt filter
     */
    private static function cryptFilter(PdfDictionaryNode $dictionary, int $objectNumber, \Closure $resolve) : ?array
    {
        $filter = $dictionary->get('Filter');
        $filters = $filter instanceof PdfArrayNode ? $filter->items : ($filter === null ? [] : [$filter]);
        $index = null;
        foreach ($filters as $position => $item) {
            if ($item instanceof PdfRawNode && $item->token === '/Crypt') {
                $index = $position;
                break;
            }
        }
        if ($index === null) {
            return null;
        }
        if ($index !== 0) {
            throw new ProtectionProcessException(\sprintf('Stream object %d applies the /Crypt filter after another filter.', $objectNumber));
        }
        // The parameters, and each element of a parameter array, may be stored in another object (an
        // indirect reference, §7.3.10).
        $dereference = static function (?PdfNode $node) use($resolve) : ?PdfNode {
            $reference = $node instanceof PdfRawNode ? self::referencedObjectNumber($node->token) : null;
            return $reference === null ? $node : $resolve($reference) ?? new PdfRawNode('null');
        };
        $parameters = $dereference($dictionary->get('DecodeParms'));
        $parameter = $dereference($filter instanceof PdfArrayNode ? $parameters instanceof PdfArrayNode ? $parameters->items[0] ?? null : $parameters : $parameters);
        if ($parameter instanceof PdfRawNode && $parameter->token === 'null') {
            $parameter = null;
        }
        if ($parameter !== null && !$parameter instanceof PdfDictionaryNode) {
            throw new ProtectionProcessException(\sprintf('Unsupported /DecodeParms of the /Crypt filter of stream object %d.', $objectNumber));
        }
        $name = $parameter?->get('Name');
        if ($name === null || $name instanceof PdfRawNode && $name->token === 'null') {
            // An absent or null /Name selects the default, /Identity (ISO 32000-1 §7.3.7, §7.4.10).
            $name = new PdfRawNode('/Identity');
        }
        if (!$name instanceof PdfRawNode || !\str_starts_with($name->token, '/')) {
            throw new ProtectionProcessException(\sprintf('Invalid crypt filter /Name in stream object %d.', $objectNumber));
        }
        $remainingFilters = \array_slice($filters, 1);
        $remainingParameters = $parameters instanceof PdfArrayNode ? \array_slice($parameters->items, 1) : [];
        $entries = [];
        foreach ($dictionary->entries() as [$key, $entry]) {
            if ($key === 'Filter') {
                if ($remainingFilters !== []) {
                    $entries[] = [$key, new PdfArrayNode($remainingFilters)];
                }
            } elseif ($key === 'DecodeParms') {
                if ($remainingFilters !== [] && $remainingParameters !== []) {
                    $entries[] = [$key, new PdfArrayNode($remainingParameters)];
                }
            } else {
                $entries[] = [$key, $entry];
            }
        }
        return [$name->token, new PdfDictionaryNode($entries)];
    }
    private static function unsupportedCryptFilter(string $name, int $objectNumber) : ProtectionProcessException
    {
        return new ProtectionProcessException(\sprintf('Unsupported per-stream crypt filter %s in stream object %d.', $name, $objectNumber));
    }
    /**
     * @param  callable(string): string  $decrypt
     */
    private static function decryptNode(PdfNode $node, callable $decrypt) : PdfNode
    {
        return match (\true) {
            $node instanceof PdfStringNode => new PdfStringNode($decrypt($node->bytes)),
            $node instanceof PdfArrayNode => new PdfArrayNode(\array_map(static fn(PdfNode $item): PdfNode => self::decryptNode($item, $decrypt), $node->items)),
            $node instanceof PdfDictionaryNode => self::mapDictionary($node, static fn(string $key, PdfNode $entry): PdfNode => self::decryptNode($entry, $decrypt)),
            default => $node,
        };
    }
    /**
     * @param  callable(string, PdfNode): PdfNode  $map
     */
    private static function mapDictionary(PdfDictionaryNode $dictionary, callable $map) : PdfDictionaryNode
    {
        return new PdfDictionaryNode(\array_map(static fn(array $entry): array => [$entry[0], $map($entry[0], $entry[1])], $dictionary->entries()));
    }
    /**
     * The trailer /Encrypt value; a null object is the same as an absent entry (§7.3.9).
     */
    private static function encryptEntry(PdfDictionaryNode $trailer) : ?PdfNode
    {
        $encrypt = $trailer->get('Encrypt');
        return $encrypt instanceof PdfRawNode && $encrypt->token === 'null' ? null : $encrypt;
    }
    private static function referencedObjectNumber(?string $reference) : ?int
    {
        return $reference !== null && \preg_match('/^(\\d+) \\d+ R$/', $reference, $matches) === 1 ? (int) $matches[1] : null;
    }
    /**
     * Object streams, cross-reference streams and linearization dictionaries describe the
     * source file layout; they are rebuilt (or dropped) when the document is rewritten.
     */
    private function isStructuralObject(PdfIndirectObject $object) : bool
    {
        if (!$object->value instanceof PdfDictionaryNode) {
            return \false;
        }
        return \in_array($object->value->rawToken('Type'), ['/ObjStm', '/XRef'], \true) || $object->value->has('Linearized');
    }
}
