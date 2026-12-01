<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SignerPHP\PdfCore\Form\FieldLock;
use SignerPHP\PdfCore\Form\FieldLockAction;
use SignerPHP\PdfCore\Form\FieldWidget;
use SignerPHP\PdfCore\Form\FormField;
use SignerPHP\PdfCore\Form\FormFieldReader;
use SignerPHP\PdfCore\Form\FormStructure;
use SignerPHP\PdfCore\PdfDocument;
use SignerPHP\PdfCore\Service\PdfDocumentPreparer;
use SignerPHP\PdfCore\Tests\Support\IncrementalPdfBuilder;

final class FormFieldReaderTest extends TestCase
{
    public function test_reads_fully_qualified_fields_with_inherited_type_and_widgets(): void
    {
        $form = $this->read($this->formObjects());

        self::assertSame(['parent.a', 'parent.b', 'txt)', 'Ação'], array_map(static fn (FormField $field): string => $field->fullName, $form->fields));
        self::assertSame(['parent.a', 'parent.b', 'Ação'], array_map(static fn (FormField $field): string => $field->fullName, $form->signatureFields()));
        self::assertSame(3, $form->sigFlags);
        self::assertSame(20, $form->docMdpSignatureOid);
        self::assertSame([], $form->warnings);
        self::assertFalse($form->encrypted);

        $a = $form->field('parent.a');
        self::assertNotNull($a);
        self::assertSame([12, 'Sig', 20], [$a->oid, $a->fieldType, $a->valueOid]);
        self::assertEquals([new FieldWidget(12, 0, [0.0, 0.0, 100.0, 50.0])], $a->widgets);
        self::assertTrue($a->widgets[0]->isVisible());
        self::assertTrue($a->isSignatureField());
        self::assertTrue($a->isSigned());
        self::assertEquals(new FieldLock(FieldLockAction::All), $a->lock);

        $b = $form->field('parent.b');
        self::assertNotNull($b);
        self::assertSame(13, $b->oid);
        self::assertFalse($b->isSigned());
        self::assertNull($b->valueOid);
        self::assertTrue($b->hasSeedValue);
        self::assertEquals([new FieldWidget(14, 0, [10.0, 10.0, 10.0, 10.0])], $b->widgets);
        self::assertFalse($b->widgets[0]->isVisible());
        self::assertEquals(new FieldLock(FieldLockAction::Include, ['parent.a', 'é']), $b->lock);

        $text = $form->field('txt)');
        self::assertNotNull($text);
        self::assertSame(['Tx', 1], [$text->fieldType, $text->flags]);
        self::assertTrue($text->isReadOnly());
        self::assertFalse($text->isSignatureField());
        self::assertNull($text->signature);
        self::assertEquals([new FieldWidget(15, null, [1.0, 2.0, 3.0, 4.0])], $text->widgets);
        self::assertFalse($text->widgets[0]->isVisible());
        self::assertNull($form->field('missing'));
    }

    public function test_reads_signature_dictionaries_and_their_transforms(): void
    {
        $form = $this->read($this->formObjects());

        $signature = $form->field('parent.a')?->signature;
        self::assertNotNull($signature);
        self::assertSame(20, $signature->oid);
        self::assertSame(['Sig', 'Adobe.PPKLite', 'ETSI.CAdES.detached'], [$signature->type, $signature->filter, $signature->subFilter]);
        self::assertSame([0, 10, 20, 30], $signature->byteRange);
        self::assertSame(50, $signature->signedSpanEnd());
        self::assertSame("\x30\x82\x01\xff", $signature->contents);
        self::assertSame(['Maria (Silva)', 'ok', 'SP', 'x', 'D:20261130'], [$signature->name, $signature->reason, $signature->location, $signature->contactInfo, $signature->signingTime]);
        self::assertFalse($signature->isDocumentTimestamp());
        self::assertSame(2, $signature->docMdpPermissions());
        self::assertEquals(new FieldLock(FieldLockAction::Exclude, ['parent.b']), $signature->fieldMdpLock());
        self::assertSame(['DocMDP', 'FieldMDP'], array_map(static fn ($reference): ?string => $reference->transformMethod, $signature->references));
        self::assertSame(1, $signature->references[0]->dataOid);
        self::assertNull($signature->references[1]->dataOid);
        self::assertSame($form->field('parent.a'), $form->fieldHoldingSignature(20));
        self::assertNull($form->fieldHoldingSignature(99));

        $timestamp = $form->field('Ação')?->signature;
        self::assertNotNull($timestamp);
        self::assertNull($timestamp->oid);
        self::assertTrue($timestamp->isDocumentTimestamp());
        self::assertSame([0, 1, 2, 3], $timestamp->byteRange);
        self::assertSame("\x01\x02", $timestamp->contents);
        self::assertNull($timestamp->docMdpPermissions());
        self::assertNull($timestamp->fieldMdpLock());
        self::assertSame([], $timestamp->references);
    }

    public function test_reference_dictionaries_written_inline_and_default_docmdp_permissions(): void
    {
        $objects = $this->formObjects();
        $objects[20] = '<< /Type /Sig /SubFilter /adbe.pkcs7.detached /ByteRange [0 1 2 3] /Contents (\\060\\202) '
            .'/Reference [<< /TransformMethod /DocMDP >> << /TransformMethod /FieldMDP /TransformParams << /Action /Bogus >> >>] >>';

        $signature = $this->read($objects)->field('parent.a')?->signature;

        self::assertNotNull($signature);
        self::assertSame(2, $signature->docMdpPermissions());
        self::assertNull($signature->fieldMdpLock());
        self::assertSame("\x30\x82", $signature->contents);
        self::assertSame('adbe.pkcs7.detached', $signature->subFilter);
    }

    public function test_malformed_byte_ranges_are_null(): void
    {
        foreach (['[0 1 2]', '[0 -1 2 3]', '[0 1.5 2 3]', '[0 1 2 x]', '(text)', '5 0 R'] as $byteRange) {
            $objects = $this->formObjects();
            $objects[20] = '<< /Type /Sig /ByteRange '.$byteRange.' /Contents <00> >>';

            $signature = $this->read($objects)->field('parent.a')?->signature;

            self::assertNotNull($signature, $byteRange);
            self::assertNull($signature->byteRange, $byteRange);
            self::assertNull($signature->signedSpanEnd(), $byteRange);
        }
    }

    public function test_document_without_form_has_no_fields(): void
    {
        $form = (new FormFieldReader)->read((new PdfDocumentPreparer)->prepare(IncrementalPdfBuilder::onePage()->pdf()));

        self::assertEquals(new FormStructure([]), $form);
    }

    public function test_docmdp_through_indirect_perms_and_inline_acroform(): void
    {
        $objects = $this->formObjects();
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [11 0 R] >> /Perms 40 0 R >>';
        $objects[40] = '<< /DocMDP 20 0 R >>';

        $form = $this->read($objects);

        self::assertSame(20, $form->docMdpSignatureOid);
        self::assertNull($form->sigFlags);
        self::assertCount(2, $form->fields);
    }

    public function test_skips_and_reports_malformed_field_trees(): void
    {
        $objects = $this->formObjects();
        $objects[10] = '<< /Fields [11 0 R 50 0 R 51 0 R 52 0 R 11 0 R 53 0 R 59 0 R] >>';
        $objects[11] = '<< /T (loop) /Kids [11 0 R 54 0 R 55 0 R] >>';
        $objects[50] = '<< /FT /Tx >>';
        $objects[51] = '[1 2 3]';
        $objects[52] = '<< /T (k) /Kids (not an array) >>';
        $objects[53] = '<< /T (w) /Kids [56 0 R 56 0 R 57 0 R] >>';
        $objects[54] = '<< /T (x) /Kids 58 0 R >>';
        $objects[55] = '<< /T (y) /V 99 0 R /FT /Sig >>';
        $objects[56] = '<< /Type /Annot /Subtype /Widget >>';
        $objects[57] = '42';
        $objects[58] = '[<< /T (inline) >>]';

        $form = $this->read($objects);

        self::assertSame(['loop.x', 'loop.y', 'k', 'w'], array_map(static fn (FormField $field): string => $field->fullName, $form->fields));
        self::assertNull($form->field('loop.y')?->signature);
        self::assertSame(99, $form->field('loop.y')?->valueOid);
        self::assertCount(1, $form->field('w')?->widgets ?? []);
        self::assertSame([
            'Field object 11 is reachable more than once; skipped.',
            '/Kids of object 54 is not an array of indirect references; skipped.',
            'Object 99 is referenced but missing.',
            'Field object 50 has no name; skipped.',
            'Field object 51 is missing or not a dictionary.',
            '/Kids of object 52 is not an array of indirect references; skipped.',
            'Field object 11 is reachable more than once; skipped.',
            'Widget object 56 is reachable more than once; skipped.',
            'Widget object 57 is missing or not a dictionary.',
            'Field object 59 is missing or not a dictionary.',
        ], $form->warnings);
    }

    public function test_limits_the_depth_of_the_field_tree(): void
    {
        $objects = $this->formObjects();
        $objects[10] = '<< /Fields [100 0 R] >>';
        for ($oid = 100; $oid <= 140; $oid++) {
            $objects[$oid] = '<< /T (n'.$oid.') /Kids ['.($oid + 1).' 0 R] >>';
        }

        $form = $this->read($objects);

        self::assertSame(['Field tree deeper than 32 levels at object 133; skipped.'], $form->warnings);
        self::assertSame([], $form->fields);
    }

    public function test_reports_inline_field_arrays(): void
    {
        $objects = $this->formObjects();
        $objects[10] = '<< /Fields [<< /T (inline) >>] >>';

        self::assertSame(['AcroForm /Fields is not an array of indirect references; skipped.'], $this->read($objects)->warnings);
    }

    public function test_reports_an_unreadable_page_tree(): void
    {
        $document = (new PdfDocumentPreparer)->prepare(IncrementalPdfBuilder::onePage($this->formObjects())->pdf());
        \Closure::bind(static function (PdfDocument $document): void {
            unset($document->pageInfo);
        }, null, PdfDocument::class)($document);

        $form = (new FormFieldReader)->read($document);

        self::assertNull($form->field('parent.a')?->widgets[0]->pageIndex);
        self::assertSame(['The page tree could not be read; widget pages are unknown.'], $form->warnings);
    }

    public function test_decrypts_strings_with_the_key_of_the_object_that_holds_them(): void
    {
        $objects = $this->formObjects();
        $objects[12] = '<< /T (A) /Type /Annot /Subtype /Widget /P 3 0 R /Rect [0 0 100 50] /V 20 0 R /Lock 21 0 R >>';
        $objects[13] = '<< /T (B) /Kids [14 0 R] /Lock << /Action /Include /Fields [(LOCKED)] >> >>';
        $calls = [];
        $decrypt = static function (string $bytes, int $oid, int $generation) use (&$calls): string {
            $calls[] = [$bytes, $oid, $generation];

            return strtolower($bytes);
        };
        $pdf = IncrementalPdfBuilder::create()->withTrailerEntries('/Encrypt 99 0 R')->revision($objects + $this->pageObjects())->pdf();

        $form = (new FormFieldReader)->read((new PdfDocumentPreparer)->prepare($pdf), $decrypt);

        self::assertTrue($form->encrypted);
        self::assertSame(['parent.a', 'parent.b', 'txt)', 'ação'], array_map(static fn (FormField $field): string => $field->fullName, $form->fields));
        self::assertSame(['locked'], $form->field('parent.b')?->lock?->fields);
        self::assertSame('maria (silva)', $form->field('parent.a')?->signature?->name);
        self::assertSame(['parent.b'], $form->field('parent.a')?->signature?->fieldMdpLock()?->fields);
        self::assertContains(['A', 12, 0], $calls);
        self::assertContains(['LOCKED', 13, 0], $calls);
        self::assertContains(['Maria (Silva)', 20, 0], $calls);
        self::assertContains(['parent.b', 23, 0], $calls);
        self::assertNotContains("\x30\x82\x01\xff", array_column($calls, 0));
    }

    public function test_field_lock_matches_names_by_action(): void
    {
        self::assertTrue((new FieldLock(FieldLockAction::All))->locks('any'));
        self::assertTrue((new FieldLock(FieldLockAction::Include, ['a']))->locks('a'));
        self::assertFalse((new FieldLock(FieldLockAction::Include, ['a']))->locks('b'));
        self::assertFalse((new FieldLock(FieldLockAction::Exclude, ['a']))->locks('a'));
        self::assertTrue((new FieldLock(FieldLockAction::Exclude, ['a']))->locks('b'));
    }

    /**
     * @param  array<int, string>  $objects
     */
    private function read(array $objects): FormStructure
    {
        $pdf = IncrementalPdfBuilder::create()->revision($objects + $this->pageObjects())->pdf();

        return (new FormFieldReader)->read((new PdfDocumentPreparer)->prepare($pdf));
    }

    /**
     * @return array<int, string>
     */
    private function pageObjects(): array
    {
        return [
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 144] /Annots [12 0 R 14 0 R] >>',
        ];
    }

    /**
     * @return array<int, string>
     */
    private function formObjects(): array
    {
        return [
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm 10 0 R /Perms << /DocMDP 20 0 R >> >>',
            10 => '<< /Fields [11 0 R 15 0 R 30 0 R] /SigFlags 3 >>',
            11 => '<< /T (parent) /FT /Sig /Kids [12 0 R 13 0 R] >>',
            12 => '<< /T (a) /Type /Annot /Subtype /Widget /P 3 0 R /Rect [0 0 100 50] /V 20 0 R /Lock 21 0 R >>',
            13 => '<< /T (b) /Kids [14 0 R] /Lock << /Action /Include /Fields [(parent.a) <FEFF00E9>] >> /SV << /Type /SV >> >>',
            14 => '<< /Type /Annot /Subtype /Widget /Parent 13 0 R /Rect [10 10 10 10] >>',
            15 => '<< /T (txt\\051) /FT /Tx /Ff 1 /Rect [1 2 3 4] /V (value) >>',
            20 => '<< /Type /Sig /Filter /Adobe.PPKLite /SubFilter /ETSI.CAdES.detached /ByteRange [0 10 20 30] /Contents <3082 01ff> '
                .'/Name (Maria \\(Silva\\)) /Reason (ok) /Location (SP) /ContactInfo (x) /M (D:20261130) '
                .'/Reference [24 0 R 22 0 R] >>',
            21 => '<< /Type /SigFieldLock /Action /All >>',
            22 => '<< /Type /SigRef /TransformMethod /FieldMDP /TransformParams 23 0 R >>',
            23 => '<< /Type /TransformParams /Action /Exclude /Fields [(parent.b)] /V /1.2 >>',
            24 => '<< /Type /SigRef /TransformMethod /DocMDP /TransformParams << /P 2 /V /1.2 >> /Data 1 0 R >>',
            30 => '<< /T <FEFF004100E700E3006F> /FT /Sig /V << /Type /DocTimeStamp /SubFilter /ETSI.RFC3161 /ByteRange [0 1 2 3] /Contents <0102> >> >>',
        ];
    }
}
