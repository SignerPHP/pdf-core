<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SignerPHP\PdfCore\Exception\PdfCoreStructureException;
use SignerPHP\PdfCore\Metadata;
use SignerPHP\PdfCore\PageDescriptor;
use SignerPHP\PdfCore\PageInfo;
use SignerPHP\PdfCore\PdfDocument;
use SignerPHP\PdfCore\PDFObject;
use SignerPHP\PdfCore\PdfValue\PDFValueList;
use SignerPHP\PdfCore\PdfValue\PDFValueObject;
use SignerPHP\PdfCore\PdfValue\PDFValueReference;
use SignerPHP\PdfCore\PdfValue\PDFValueSimple;
use SignerPHP\PdfCore\Service\SignatureObjectAssembler;
use SignerPHP\PdfCore\SignatureAppearance;

final class SignatureObjectAssemblerTest extends TestCase
{
    public function test_assemble_creates_annotation_and_acroform_field(): void
    {
        $document = $this->buildSinglePageDocument();
        $appearance = SignatureAppearance::new()->withRect([10, 10, 100, 60]);
        $metadata = Metadata::new()->withName('John')->withReason('Approval');

        $signature = (new SignatureObjectAssembler)->assemble($document, $appearance, $metadata);
        $root = $document->getObject(1);
        $page = $document->getObject(3);

        self::assertNotNull($root);
        self::assertNotNull($page);
        self::assertNotNull($signature['Name']);
        self::assertNotNull($signature['Reason']);

        $acroFormOid = $root['AcroForm']->asObjectReferenceOrNull();
        self::assertIsInt($acroFormOid);

        $acroForm = $document->getObject($acroFormOid);
        self::assertNotNull($acroForm);
        self::assertSame(3, $acroForm['SigFlags']->asIntOrNull());

        $fieldRefs = $acroForm['Fields']->asObjectReferenceOrNull();
        self::assertIsArray($fieldRefs);
        self::assertCount(1, $fieldRefs);

        $annotRefs = $page['Annots']->asObjectReferenceOrNull();
        self::assertSame($fieldRefs, $annotRefs);
    }

    public function test_assemble_throws_when_page_index_is_invalid(): void
    {
        $document = $this->buildSinglePageDocument();
        $appearance = SignatureAppearance::new()
            ->addSignAppearanceInPage(9)
            ->withRect([10, 10, 100, 60]);

        $this->expectException(PdfCoreStructureException::class);
        $this->expectExceptionMessage('Invalid page');

        (new SignatureObjectAssembler)->assemble($document, $appearance, Metadata::new());
    }

    public function test_assemble_sets_docmdp_when_certification_level_is_requested(): void
    {
        $document = $this->buildSinglePageDocument();
        $appearance = SignatureAppearance::new()->withRect([10, 10, 100, 60]);

        $signature = (new SignatureObjectAssembler)->assemble(
            $document,
            $appearance,
            Metadata::new(),
            certificationLevel: 2,
        );

        $referenceList = $signature['Reference'];
        self::assertInstanceOf(PDFValueList::class, $referenceList);

        $root = $document->getObject(1);
        self::assertNotNull($root);
        self::assertFalse(isset($root['DocMDP']), 'DocMDP must live inside /Perms, not on the catalog');

        $perms = $root['Perms'];
        self::assertInstanceOf(PDFValueObject::class, $perms);
        self::assertSame($signature->getOid(), $perms['DocMDP']->asObjectReferenceOrNull());
        self::assertStringContainsString('/Perms<</DocMDP '.$signature->getOid().' 0 R>>', (string) $root);
    }

    public function test_assemble_keeps_existing_inline_perms_entries_when_adding_docmdp(): void
    {
        $document = $this->buildSinglePageDocument();
        $root = $document->getObject(1);
        self::assertNotNull($root);
        $root['Perms'] = new PDFValueObject(['UR3' => new PDFValueReference(42)]);
        $document->addObject($root);

        $signature = (new SignatureObjectAssembler)->assemble(
            $document,
            SignatureAppearance::new()->withRect([10, 10, 100, 60]),
            Metadata::new(),
            certificationLevel: 1,
        );

        $root = $document->getObject(1);
        self::assertNotNull($root);
        self::assertFalse(isset($root['DocMDP']));
        self::assertSame(42, $root['Perms']['UR3']->asObjectReferenceOrNull());
        self::assertSame($signature->getOid(), $root['Perms']['DocMDP']->asObjectReferenceOrNull());
    }

    public function test_assemble_writes_docmdp_into_indirect_perms_object(): void
    {
        $document = $this->buildSinglePageDocument();
        $permsObject = $document->createObject(['UR3' => new PDFValueReference(42)]);
        $root = $document->getObject(1);
        self::assertNotNull($root);
        $root['Perms'] = new PDFValueReference($permsObject->getOid());
        $document->addObject($root);

        $signature = (new SignatureObjectAssembler)->assemble(
            $document,
            SignatureAppearance::new()->withRect([10, 10, 100, 60]),
            Metadata::new(),
            certificationLevel: 2,
        );

        $root = $document->getObject(1);
        self::assertNotNull($root);
        self::assertFalse(isset($root['DocMDP']));
        self::assertSame($permsObject->getOid(), $root['Perms']->asObjectReferenceOrNull());

        $resolvedPerms = $document->getObject($permsObject->getOid());
        self::assertNotNull($resolvedPerms);
        self::assertSame(42, $resolvedPerms['UR3']->asObjectReferenceOrNull());
        self::assertSame($signature->getOid(), $resolvedPerms['DocMDP']->asObjectReferenceOrNull());
    }

    public function test_assemble_generates_visible_appearance_when_image_is_present(): void
    {
        $document = $this->buildSinglePageDocument();
        $page = $document->getObject(3);
        self::assertNotNull($page);
        $page['Rotate'] = new PDFValueSimple(90);
        $document->addObject($page);
        $this->injectPageInfoWithStringMediaBox($document);

        $appearance = SignatureAppearance::new()
            ->withBackgroundImage($this->tinyPngBase64())
            ->withRect([10, 10, 100, 60]);

        (new SignatureObjectAssembler)->assemble($document, $appearance, Metadata::new()->withName('Visible'));

        $root = $document->getObject(1);
        self::assertNotNull($root);
        $acroFormOid = $root['AcroForm']->asObjectReferenceOrNull();
        self::assertIsInt($acroFormOid);
        $acroForm = $document->getObject($acroFormOid);
        self::assertNotNull($acroForm);
        $annotOid = $acroForm['Fields']->asObjectReferenceOrNull()[0] ?? null;
        self::assertIsInt($annotOid);
        $annotation = $document->getObject($annotOid);
        self::assertNotNull($annotation);
        self::assertNotNull($annotation['AP']);
    }

    public function test_assemble_throws_when_acroform_reference_cannot_be_resolved(): void
    {
        $document = $this->buildSinglePageDocument();
        $root = $document->getObject(1);
        self::assertNotNull($root);
        $root['AcroForm'] = new PDFValueReference(9999);
        $document->addObject($root);

        $this->expectException(PdfCoreStructureException::class);
        $this->expectExceptionMessage('Could not resolve AcroForm object');

        (new SignatureObjectAssembler)->assemble(
            $document,
            SignatureAppearance::new()->withRect([10, 10, 100, 60]),
            Metadata::new()
        );
    }

    public function test_assemble_throws_when_acroform_fields_reference_cannot_be_resolved(): void
    {
        $document = $this->buildSinglePageDocument();
        $acroForm = $document->createObject([
            'Fields' => new PDFValueReference(9996),
        ]);

        $root = $document->getObject(1);
        self::assertNotNull($root);
        $root['AcroForm'] = new PDFValueReference($acroForm->getOid());
        $document->addObject($root);

        $this->expectException(PdfCoreStructureException::class);
        $this->expectExceptionMessage('Could not resolve AcroForm fields object');

        (new SignatureObjectAssembler)->assemble(
            $document,
            SignatureAppearance::new()->withRect([10, 10, 100, 60]),
            Metadata::new()
        );
    }

    public function test_assemble_uses_resolved_acroform_object_fields(): void
    {
        $document = $this->buildSinglePageDocument();
        $acroForm = $document->createObject([
            'Fields' => new PDFValueObject([
                'One' => new PDFValueReference(10),
            ]),
        ]);

        $root = $document->getObject(1);
        self::assertNotNull($root);
        $root['AcroForm'] = new PDFValueReference($acroForm->getOid());
        $document->addObject($root);

        (new SignatureObjectAssembler)->assemble(
            $document,
            SignatureAppearance::new()->withRect([10, 10, 100, 60]),
            Metadata::new()
        );

        $updatedRoot = $document->getObject(1);
        self::assertNotNull($updatedRoot);
        self::assertNotNull($updatedRoot['AcroForm']);
        $resolvedAcroForm = $document->getObject($updatedRoot['AcroForm']->asObjectReferenceOrNull());
        self::assertNotNull($resolvedAcroForm);
        self::assertInstanceOf(PDFValueList::class, $resolvedAcroForm['Fields']);
    }

    public function test_assemble_throws_when_perms_reference_cannot_be_resolved(): void
    {
        $document = $this->buildSinglePageDocument();
        $root = $document->getObject(1);
        self::assertNotNull($root);
        $root['Perms'] = new PDFValueReference(9998);
        $document->addObject($root);

        $this->expectException(PdfCoreStructureException::class);
        $this->expectExceptionMessage('Could not resolve existing Perms object.');

        (new SignatureObjectAssembler)->assemble(
            $document,
            SignatureAppearance::new()->withRect([10, 10, 100, 60]),
            Metadata::new(),
            certificationLevel: 2
        );
    }

    public function test_assemble_keeps_existing_docmdp_when_already_present(): void
    {
        $document = $this->buildSinglePageDocument();
        $root = $document->getObject(1);
        self::assertNotNull($root);
        $root['Perms'] = new PDFValueObject([
            'DocMDP' => new PDFValueReference(777),
        ]);
        $document->addObject($root);

        $signature = (new SignatureObjectAssembler)->assemble(
            $document,
            SignatureAppearance::new()->withRect([10, 10, 100, 60]),
            Metadata::new(),
            certificationLevel: 1
        );

        self::assertNull($signature['Reference']);
        self::assertSame(777, $root['Perms']['DocMDP']->asObjectReferenceOrNull());
    }

    public function test_assemble_uses_existing_annotation_list_reference_object(): void
    {
        $document = $this->buildSinglePageDocument();
        $page = $document->getObject(3);
        self::assertNotNull($page);
        $existingAnnots = $document->createObject([
            'A' => new PDFValueReference(99),
        ]);
        $page['Annots'] = new PDFValueReference($existingAnnots->getOid());
        $document->addObject($page);

        (new SignatureObjectAssembler)->assemble(
            $document,
            SignatureAppearance::new()->withRect([10, 10, 100, 60]),
            Metadata::new()
        );

        $updatedPage = $document->getObject(3);
        self::assertNotNull($updatedPage);
        self::assertInstanceOf(PDFValueList::class, $updatedPage['Annots']);
        self::assertCount(2, $updatedPage['Annots']->val());
    }

    public function test_assemble_recovers_when_annotation_reference_list_object_cannot_be_resolved(): void
    {
        $document = $this->buildSinglePageDocument();
        $page = $document->getObject(3);
        self::assertNotNull($page);
        $page['Annots'] = new PDFValueReference(9997);
        $document->addObject($page);
        (new SignatureObjectAssembler)->assemble(
            $document,
            SignatureAppearance::new()->withRect([10, 10, 100, 60]),
            Metadata::new()
        );

        $updatedPage = $document->getObject(3);
        self::assertNotNull($updatedPage);
        self::assertInstanceOf(PDFValueList::class, $updatedPage['Annots']);
        self::assertCount(1, $updatedPage['Annots']->val());
    }

    public function test_assemble_uses_inline_object_as_acroform_when_reference_is_not_resolvable(): void
    {
        $document = $this->buildSinglePageDocument();
        $root = $document->getObject(1);
        self::assertNotNull($root);
        $root['AcroForm'] = new PDFValueObject([
            'Fields' => new PDFValueObject(['One' => new PDFValueReference(10)]),
        ]);
        $document->addObject($root);

        (new SignatureObjectAssembler)->assemble(
            $document,
            SignatureAppearance::new()->withRect([10, 10, 100, 60]),
            Metadata::new()
        );

        $acroForm = $root['AcroForm'];
        self::assertInstanceOf(PDFValueObject::class, $acroForm);
        self::assertSame(3, $acroForm['SigFlags']->asIntOrNull());
        self::assertInstanceOf(PDFValueList::class, $acroForm['Fields']);
        self::assertCount(2, $acroForm['Fields']->val());
        self::assertFalse(isset($root['Fields']));
    }

    public function test_assemble_replaces_malformed_perms_value_with_docmdp_dictionary(): void
    {
        $document = $this->buildSinglePageDocument();
        $root = $document->getObject(1);
        self::assertNotNull($root);
        $root['Perms'] = new PDFValueList([]);
        $document->addObject($root);

        $signature = (new SignatureObjectAssembler)->assemble(
            $document,
            SignatureAppearance::new()->withRect([10, 10, 100, 60]),
            Metadata::new(),
            certificationLevel: 1
        );

        self::assertNotNull($signature['Reference']);
        self::assertFalse(isset($root['DocMDP']));
        self::assertInstanceOf(PDFValueObject::class, $root['Perms']);
        self::assertSame($signature->getOid(), $root['Perms']['DocMDP']->asObjectReferenceOrNull());
    }

    public function test_assemble_throws_when_root_reference_is_invalid_list(): void
    {
        $document = new PdfDocument;
        $document->setTrailerObject(new PDFValueObject([
            'Root' => new PDFValueList([new PDFValueReference(1)]),
        ]));

        $this->expectException(PdfCoreStructureException::class);
        $this->expectExceptionMessage('Could not find the root object from the trailer');

        (new SignatureObjectAssembler)->assemble(
            $document,
            SignatureAppearance::new()->withRect([10, 10, 100, 60]),
            Metadata::new()
        );
    }

    private function buildSinglePageDocument(): PdfDocument
    {
        $document = new PdfDocument;
        $document->setTrailerObject(new PDFValueObject([
            'Root' => new PDFValueReference(1),
        ]));

        $root = new PDFObject(1, [
            'Type' => '/Catalog',
            'Pages' => new PDFValueReference(2),
        ]);

        $pages = new PDFObject(2, [
            'Type' => '/Pages',
            'Kids' => new PDFValueList([new PDFValueReference(3)]),
            'Count' => 1,
            'MediaBox' => new PDFValueList([
                new PDFValueSimple(0),
                new PDFValueSimple(0),
                new PDFValueSimple(595),
                new PDFValueSimple(842),
            ]),
        ]);

        $page = new PDFObject(3, [
            'Type' => '/Page',
            'Parent' => new PDFValueReference(2),
            'MediaBox' => new PDFValueList([
                new PDFValueSimple(0),
                new PDFValueSimple(0),
                new PDFValueSimple(595),
                new PDFValueSimple(842),
            ]),
        ]);

        $document->addObject($root);
        $document->addObject($pages);
        $document->addObject($page);
        $document->acquirePagesInfo();

        return $document;
    }

    private function tinyPngBase64(): string
    {
        return 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO7+0mQAAAAASUVORK5CYII=';
    }

    private function injectPageInfoWithStringMediaBox(PdfDocument $document): void
    {
        $pageInfo = PageInfo::new()->withPdfDocument($document);
        $descriptor = new PageDescriptor(3, [new class
        {
            public function val(): string
            {
                return '0 0 595 842';
            }
        }]);

        $this->setPrivateProperty($pageInfo, 'pagesInfo', [$descriptor]);
        $this->setPrivateProperty($document, 'pageInfo', $pageInfo);
    }

    private function setPrivateProperty(object $target, string $property, mixed $value): void
    {
        $reflection = new \ReflectionClass($target);
        $prop = $reflection->getProperty($property);
        $prop->setAccessible(true);
        $prop->setValue($target, $value);
    }
}
