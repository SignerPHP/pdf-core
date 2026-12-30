<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Form;

use SignerPHP\PdfCore\PdfDocument;
use SignerPHP\PdfCore\PDFObject;
use SignerPHP\PdfCore\PdfValue\PDFValue;
use SignerPHP\PdfCore\PdfValue\PDFValueList;
use SignerPHP\PdfCore\PdfValue\PDFValueObject;
use SignerPHP\PdfCore\PdfValue\PDFValueReference;
use SignerPHP\PdfCore\PdfValue\PDFValueSimple;
use SignerPHP\PdfCore\Service\TrailerObjectResolver;
use SignerPHP\PdfCore\Utils\PdfTextString;

/**
 * Reads the interactive form of a document (ISO 32000-1, 12.7): walks /AcroForm /Fields,
 * builds fully qualified names, applies inherited /FT, /Ff and /V, and resolves the widgets,
 * /Lock dictionaries and signature dictionaries of signature fields.
 *
 * Reading never mutates the document. Malformed parts (dangling references, cycles in
 * /Kids, non-dictionary nodes) are skipped and reported in FormStructure::$warnings.
 *
 * Strings of an encrypted document (field names, /Lock field lists, signer name and
 * reason) are encrypted with the key of the object that holds them (ISO 32000-1, 7.6.2).
 * pdf-core has no security handler, so the caller passes one as $decryptString; without
 * it those strings are returned as stored. /Contents of a signature dictionary is never
 * encrypted and is never passed to it.
 */
final class FormFieldReader
{
    private const MAX_DEPTH = 32;

    private PdfDocument $document;

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<int, true> */
    private array $visited = [];

    /** @var array<int, int>|null page object number => page index */
    private ?array $pageIndexes = null;

    /** @var (\Closure(string, int, int): string)|null */
    private ?\Closure $decryptString = null;

    public function __construct(private readonly TrailerObjectResolver $trailerResolver = new TrailerObjectResolver) {}

    /**
     * @param  (\Closure(string $bytes, int $objectNumber, int $generation): string)|null  $decryptString
     *                                                                                                     decrypts a string held by the given indirect object
     */
    public function read(PdfDocument $document, ?\Closure $decryptString = null): FormStructure
    {
        $this->document = $document;
        $this->warnings = [];
        $this->visited = [];
        $this->pageIndexes = null;
        $this->decryptString = $decryptString;

        $encrypted = $document->getTrailerObject()['Encrypt'] !== null;
        $root = $this->trailerResolver->resolveRootObject($document);
        $docMdp = $this->docMdpSignatureOid($root->getValue());
        [, $acroForm] = $this->resolve($root->getField('AcroForm'));
        if (! $acroForm instanceof PDFValueObject) {
            return new FormStructure([], null, $docMdp, $this->warnings, $encrypted);
        }

        $fields = [];
        foreach ($this->references($acroForm->get('Fields'), 'AcroForm /Fields') as $oid) {
            array_push($fields, ...$this->readNode($oid, null, null, 0, [null, $oid], 0));
        }

        return new FormStructure($fields, $this->intOrNull($acroForm->get('SigFlags')), $docMdp, $this->warnings, $encrypted);
    }

    /**
     * @param  array{0:PDFValue|null,1:int}  $inheritedValue  /V of the nearest ancestor and the object that holds it
     * @return list<FormField>
     */
    private function readNode(int $oid, ?string $parentName, ?string $inheritedType, int $inheritedFlags, array $inheritedValue, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            $this->warnings[] = sprintf('Field tree deeper than %d levels at object %d; skipped.', self::MAX_DEPTH, $oid);

            return [];
        }

        if (isset($this->visited[$oid])) {
            $this->warnings[] = sprintf('Field object %d is reachable more than once; skipped.', $oid);

            return [];
        }

        $this->visited[$oid] = true;
        $node = $this->dictionary($oid);
        if ($node === null) {
            $this->warnings[] = sprintf('Field object %d is missing or not a dictionary.', $oid);

            return [];
        }

        $partialName = $this->text($node->get('T'), $oid);
        $fullName = $partialName === null ? $parentName : ($parentName === null ? $partialName : $parentName.'.'.$partialName);
        $fieldType = $this->name($node->get('FT')) ?? $inheritedType;
        $flags = $this->intOrNull($node->get('Ff')) ?? $inheritedFlags;

        $fieldValue = $node->has('V') ? [$node->get('V'), $oid] : $inheritedValue;

        $childFields = [];
        $hasChildFields = false;
        $widgets = [];
        $kids = $this->references($node->get('Kids'), sprintf('/Kids of object %d', $oid));
        foreach ($kids as $kidOid) {
            $kid = $this->dictionary($kidOid);
            if ($kid !== null && $kid->has('T')) {
                $hasChildFields = true;
                array_push($childFields, ...$this->readNode($kidOid, $fullName, $fieldType, $flags, $fieldValue, $depth + 1));

                continue;
            }

            if (isset($this->visited[$kidOid])) {
                $this->warnings[] = sprintf('Widget object %d is reachable more than once; skipped.', $kidOid);

                continue;
            }

            $this->visited[$kidOid] = true;
            if ($kid === null) {
                $this->warnings[] = sprintf('Widget object %d is missing or not a dictionary.', $kidOid);

                continue;
            }

            $widgets[] = $this->widget($kidOid, $kid);
        }

        if ($hasChildFields) {
            return $childFields;
        }

        if ($fullName === null) {
            $this->warnings[] = sprintf('Field object %d has no name; skipped.', $oid);

            return [];
        }

        if ($kids === []) {
            $widgets[] = $this->widget($oid, $node);
        }

        [$valueOid, $value] = $this->resolve($fieldValue[0]);
        $signature = null;
        if ($fieldType === 'Sig' && $value instanceof PDFValueObject) {
            $signature = $this->signatureDictionary($valueOid, $value, $valueOid ?? $fieldValue[1]);
        }

        return [new FormField(
            fullName: $fullName,
            oid: $oid,
            fieldType: $fieldType,
            flags: $flags,
            widgets: $widgets,
            valueOid: $valueOid,
            lock: $this->lock($node->get('Lock'), $oid),
            hasSeedValue: $node->has('SV'),
            signature: $signature,
        )];
    }

    private function widget(int $oid, PDFValueObject $widget): FieldWidget
    {
        $page = $widget->get('P')?->asObjectReferenceOrNull();
        $pageIndex = is_int($page) ? ($this->pageIndexes()[$page] ?? null) : null;
        $pageIndex ??= $this->pageListingAnnotation($oid);

        return new FieldWidget($oid, $pageIndex, $this->rect($widget->get('Rect')));
    }

    private function signatureDictionary(?int $oid, PDFValueObject $dictionary, int $owner): SignatureDictionary
    {
        $contents = PdfTextString::bytes($dictionary->get('Contents')) ?? '';
        $references = [];
        foreach ($this->dictionaries($dictionary->get('Reference')) as [$referenceOid, $reference]) {
            $references[] = $this->signatureReference($reference, $referenceOid ?? $owner);
        }

        return new SignatureDictionary(
            oid: $oid,
            type: $this->name($dictionary->get('Type')),
            filter: $this->name($dictionary->get('Filter')),
            subFilter: $this->name($dictionary->get('SubFilter')),
            byteRange: $this->byteRange($dictionary->get('ByteRange')),
            contents: $contents,
            references: $references,
            name: $this->text($dictionary->get('Name'), $owner),
            reason: $this->text($dictionary->get('Reason'), $owner),
            location: $this->text($dictionary->get('Location'), $owner),
            contactInfo: $this->text($dictionary->get('ContactInfo'), $owner),
            signingTime: $this->text($dictionary->get('M'), $owner),
        );
    }

    private function signatureReference(PDFValueObject $reference, int $owner): SignatureReference
    {
        $method = $this->name($reference->get('TransformMethod'));
        [$paramsOid, $params] = $this->resolve($reference->get('TransformParams'));
        $params = $params instanceof PDFValueObject ? $params : new PDFValueObject;
        $data = $reference->get('Data')?->asObjectReferenceOrNull();

        return new SignatureReference(
            transformMethod: $method,
            docMdpPermissions: $method === 'DocMDP' ? ($this->intOrNull($params->get('P')) ?? 2) : null,
            fieldMdpLock: $method === 'FieldMDP' ? $this->lockFromDictionary($params, $paramsOid ?? $owner) : null,
            dataOid: is_int($data) ? $data : null,
        );
    }

    private function lock(?PDFValue $value, int $owner): ?FieldLock
    {
        [$lockOid, $dictionary] = $this->resolve($value);

        return $dictionary instanceof PDFValueObject ? $this->lockFromDictionary($dictionary, $lockOid ?? $owner) : null;
    }

    private function lockFromDictionary(PDFValueObject $dictionary, int $owner): ?FieldLock
    {
        $action = FieldLockAction::tryFrom((string) $this->name($dictionary->get('Action')));
        if ($action === null) {
            return null;
        }

        $fields = [];
        [$listOid, $list] = $this->resolve($dictionary->get('Fields'));
        if ($list instanceof PDFValueList) {
            foreach ($list->val() as $entry) {
                $name = $entry instanceof PDFValue ? $this->text($entry, $listOid ?? $owner) : null;
                if ($name !== null) {
                    $fields[] = $name;
                }
            }
        }

        return new FieldLock($action, $fields);
    }

    private function docMdpSignatureOid(PDFValueObject $catalog): ?int
    {
        [, $perms] = $this->resolve($catalog->get('Perms'));
        if (! $perms instanceof PDFValueObject) {
            return null;
        }

        $docMdp = $perms->get('DocMDP')?->asObjectReferenceOrNull();

        return is_int($docMdp) ? $docMdp : null;
    }

    /**
     * Resolves an indirect reference to the value it names.
     *
     * @return array{0:int|null,1:PDFValue|null} [object number when indirect, value]
     */
    private function resolve(?PDFValue $value): array
    {
        if ($value === null) {
            return [null, null];
        }

        $reference = $value instanceof PDFValueList ? null : $value->asObjectReferenceOrNull();
        if (! is_int($reference)) {
            return [null, $value];
        }

        $object = $this->object($reference);
        if ($object === null) {
            $this->warnings[] = sprintf('Object %d is referenced but missing.', $reference);

            return [$reference, null];
        }

        return [$reference, $object->getListValue() ?? $object->getScalarValue() ?? $object->getValue()];
    }

    private function dictionary(int $oid): ?PDFValueObject
    {
        $object = $this->object($oid);

        return ($object !== null && $object->hasDictionaryValue()) ? $object->getValue() : null;
    }

    private function object(int $oid): ?PDFObject
    {
        try {
            return $this->document->getObject($oid);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Object numbers in an array of indirect references (directly or through a reference).
     *
     * @return list<int>
     */
    private function references(?PDFValue $value, string $context): array
    {
        [, $list] = $this->resolve($value);
        if ($list === null) {
            return [];
        }

        $references = $list instanceof PDFValueList ? $list->asObjectReferenceOrNull() : null;
        if (! is_array($references) || ($references === [] && $list->val() !== [])) {
            $this->warnings[] = sprintf('%s is not an array of indirect references; skipped.', $context);

            return [];
        }

        return array_values($references);
    }

    /**
     * Dictionaries in an array whose entries are inline dictionaries or references to them.
     *
     * @return list<array{0:int|null,1:PDFValueObject}> [object number when indirect, dictionary]
     */
    private function dictionaries(?PDFValue $value): array
    {
        [, $list] = $this->resolve($value);
        if (! $list instanceof PDFValueList) {
            return [];
        }

        $dictionaries = [];
        foreach ($list->val() as $entry) {
            foreach ($this->arrayItems($entry) as $item) {
                [$oid, $dictionary] = $this->resolve($item);
                if ($dictionary instanceof PDFValueObject) {
                    $dictionaries[] = [$oid, $dictionary];
                }
            }
        }

        return $dictionaries;
    }

    /**
     * The parser keeps neighbouring references of an array in one simple value ("24 0 R 22 0 R").
     *
     * @return list<PDFValue>
     */
    private function arrayItems(PDFValue $entry): array
    {
        if (! $entry instanceof PDFValueSimple
            || preg_match_all('/\b(\d+)\s+\d+\s+R\b/', (string) $entry->val(), $matches) === 0) {
            return [$entry];
        }

        return array_map(static fn (string $oid): PDFValue => new PDFValueReference((int) $oid), $matches[1]);
    }

    /**
     * A text string, decrypted when a decryptor is set with the key of the object that holds
     * it: its own when the string is an indirect object, $owner otherwise.
     */
    private function text(?PDFValue $value, int $owner): ?string
    {
        [$stringOid, $string] = $this->resolve($value);
        $owner = $stringOid ?? $owner;
        $bytes = PdfTextString::bytes($string);
        if ($bytes === null) {
            return null;
        }

        if ($this->decryptString !== null) {
            $bytes = ($this->decryptString)($bytes, $owner, $this->object($owner)?->getGeneration() ?? 0);
        }

        return PdfTextString::decodeText($bytes);
    }

    /**
     * @return array{0:int,1:int,2:int,3:int}|null
     */
    private function byteRange(?PDFValue $value): ?array
    {
        $numbers = $this->numbers($value);
        if ($numbers === null || count($numbers) !== 4) {
            return null;
        }

        foreach ($numbers as $number) {
            if ($number < 0 || floor($number) !== $number) {
                return null;
            }
        }

        return [(int) $numbers[0], (int) $numbers[1], (int) $numbers[2], (int) $numbers[3]];
    }

    /**
     * @return array{0:float,1:float,2:float,3:float}|null
     */
    private function rect(?PDFValue $value): ?array
    {
        $numbers = $this->numbers($value);

        return ($numbers === null || count($numbers) !== 4) ? null : [$numbers[0], $numbers[1], $numbers[2], $numbers[3]];
    }

    /**
     * @return list<float>|null
     */
    private function numbers(?PDFValue $value): ?array
    {
        [, $list] = $this->resolve($value);
        if (! $list instanceof PDFValueList) {
            return null;
        }

        $numbers = [];
        foreach ($list->val(true) as $entry) {
            if (! is_numeric($entry)) {
                return null;
            }

            $numbers[] = (float) $entry;
        }

        return $numbers;
    }

    private function name(?PDFValue $value): ?string
    {
        [, $resolved] = $this->resolve($value);
        if ($resolved === null || is_array($resolved->val())) {
            return null;
        }

        $name = ltrim(trim((string) $resolved->val()), '/');

        return $name === '' ? null : $name;
    }

    private function intOrNull(?PDFValue $value): ?int
    {
        [, $resolved] = $this->resolve($value);

        return $resolved?->asIntOrNull();
    }

    /**
     * @return array<int, int>
     */
    private function pageIndexes(): array
    {
        if ($this->pageIndexes !== null) {
            return $this->pageIndexes;
        }

        $this->pageIndexes = [];
        try {
            $pageInfo = $this->document->getPageInfo();
            for ($index = 0; ($page = $pageInfo->getPage($index)) !== null; $index++) {
                $this->pageIndexes[$page->getOid()] = $index;
            }
        } catch (\Throwable) {
            $this->warnings[] = 'The page tree could not be read; widget pages are unknown.';
        }

        return $this->pageIndexes;
    }

    /**
     * Widgets without /P (optional for widgets) are located through the pages' /Annots.
     */
    private function pageListingAnnotation(int $widgetOid): ?int
    {
        foreach ($this->pageIndexes() as $pageOid => $index) {
            $page = $this->dictionary($pageOid);
            if ($page === null) {
                continue;
            }

            [, $annots] = $this->resolve($page->get('Annots'));
            $references = $annots instanceof PDFValueList ? $annots->asObjectReferenceOrNull() : null;
            if (is_array($references) && in_array($widgetOid, $references, true)) {
                return $index;
            }
        }

        return null;
    }
}
