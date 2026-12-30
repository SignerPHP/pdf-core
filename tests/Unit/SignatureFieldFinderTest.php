<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SignerPHP\PdfCore\Exception\PdfCoreStructureException;
use SignerPHP\PdfCore\Metadata;
use SignerPHP\PdfCore\Service\IncrementalUpdateWriter;
use SignerPHP\PdfCore\Service\PdfDocumentPreparer;
use SignerPHP\PdfCore\Service\SignatureFieldFinder;
use SignerPHP\PdfCore\Service\SignatureObjectAssembler;
use SignerPHP\PdfCore\SignatureAppearance;
use SignerPHP\PdfCore\SignatureField;
use SignerPHP\PdfCore\Tests\Support\PdfFixtureFactory;

final class SignatureFieldFinderTest extends TestCase
{
    /**
     * @return list<SignatureField>
     */
    private function find(string $pdf): array
    {
        return (new SignatureFieldFinder)->find((new PdfDocumentPreparer)->prepare($pdf));
    }

    public function test_finds_nothing_without_an_acroform(): void
    {
        self::assertSame([], $this->find(PdfFixtureFactory::minimalPdf()));
    }

    public function test_reads_the_fields_of_a_form_kept_in_object_streams(): void
    {
        $fields = $this->find((string) file_get_contents(__DIR__.'/../Fixtures/signature-fields.pdf'));

        self::assertCount(8, $fields);
        self::assertSame('Customer Signature', $fields[0]->name);
        self::assertSame(0, $fields[0]->page);
        self::assertSame([70.0, 700.0, 300.0, 760.0], $fields[0]->rect);
        self::assertFalse($fields[0]->signed);
        self::assertFalse($fields[0]->hidden);
        self::assertTrue($fields[0]->hasVisibleRectangle());
        self::assertFalse($fields[1]->hasVisibleRectangle());
        self::assertTrue($fields[2]->hidden);
    }

    #[DataProvider('forms')]
    public function test_reads_the_form_structures_the_specification_allows(string $acroForm, array $objects, array $expected): void
    {
        $fields = $this->find(PdfFixtureFactory::formPdf($acroForm, $objects));

        self::assertSame($expected, array_map(
            static fn (SignatureField $field): array => [$field->name, $field->page, $field->rect, $field->signed],
            $fields,
        ));
    }

    /**
     * @return array<string, array{string, array<int, string>, list<array{string, ?int, array<int, float>, bool}>}>
     */
    public static function forms(): array
    {
        $rect = '/Rect [10 20 110 70]';
        $box = [10.0, 20.0, 110.0, 70.0];

        return [
            'inline form, other field types are left out' => [
                '<< /Fields [10 0 R 11 0 R] >>',
                [10 => '<< /FT /Tx /T (Text) >>', 11 => "<< /FT /Sig /T (Sign) /P 3 0 R $rect >>"],
                [['Sign', 0, $box, false]],
            ],
            'indirect form with an indirect list of fields' => [
                '20 0 R',
                [10 => "<< /FT /Sig /T (Sign) /P 3 0 R $rect >>", 20 => '<< /Fields 21 0 R >>', 21 => '[10 0 R]'],
                [['Sign', 0, $box, false]],
            ],
            'type inherited and name qualified by the parent' => [
                '<< /Fields [10 0 R] >>',
                [10 => '<< /FT /Sig /T (contract) /Kids [11 0 R 12 0 R] >>', 11 => "<< /T (buyer) /Parent 10 0 R /P 3 0 R $rect >>", 12 => "<< /T (seller) /Parent 10 0 R /P 3 0 R $rect >>"],
                [['contract.buyer', 0, $box, false], ['contract.seller', 0, $box, false]],
            ],
            'widget separated from the field' => [
                '<< /Fields [10 0 R] >>',
                [10 => '<< /FT /Sig /T (Sign) /Kids [11 0 R] >>', 11 => "<< /Subtype /Widget /Parent 10 0 R /P 3 0 R $rect >>"],
                [['Sign', 0, $box, false]],
            ],
            'signed field' => [
                '<< /Fields [10 0 R] >>',
                [10 => "<< /FT /Sig /T (Sign) /V 11 0 R /P 3 0 R $rect >>", 11 => '<< /Type /Sig >>'],
                [['Sign', 0, $box, true]],
            ],
            'type, name and null value kept in other objects' => [
                '<< /Fields [10 0 R] >>',
                [10 => "<< /FT 11 0 R /T 12 0 R /V 13 0 R /P 3 0 R $rect >>", 11 => '/Sig', 12 => '(Sign)', 13 => 'null'],
                [['Sign', 0, $box, false]],
            ],
            'null entries do not hide the inherited ones' => [
                '<< /Fields [10 0 R] >>',
                [10 => '<< /FT /Sig /T (a) /V 12 0 R /Kids [11 0 R] >>', 11 => "<< /T (b) /FT null /V null /P 3 0 R $rect >>", 12 => '<< /Type /Sig >>'],
                [['a.b', 0, $box, true]],
            ],
            'rectangle with coordinates in other objects' => [
                '<< /Fields [10 0 R] >>',
                [10 => '<< /FT /Sig /T (Sign) /P 3 0 R /Rect [11 0 R 20 110 12 0 R] >>', 11 => '10', 12 => '70'],
                [['Sign', 0, $box, false]],
            ],
            'null value and swapped corners' => [
                '<< /Fields [10 0 R] >>',
                [10 => '<< /FT /Sig /T (Sign) /V null /P 3 0 R /Rect [110 70 10 20] >>'],
                [['Sign', 0, $box, false]],
            ],
            'page found by its annotations' => [
                '<< /Fields [10 0 R] >>',
                [3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 144] /Annots [10 0 R] >>', 10 => "<< /FT /Sig /T (Sign) $rect >>"],
                [['Sign', 0, $box, false]],
            ],
            'field in no page and without rectangle' => [
                '<< /Fields [10 0 R] >>',
                [10 => '<< /FT /Sig /T (Sign) >>'],
                [['Sign', null, [0.0, 0.0, 0.0, 0.0], false]],
            ],
            'form that points to itself' => [
                '<< /Fields [10 0 R] >>',
                [10 => '<< /FT /Sig /T (loop) /Kids [10 0 R] >>'],
                [],
            ],
            'missing field object' => ['<< /Fields [99 0 R] >>', [], []],
        ];
    }

    public function test_reads_the_flags_kept_in_another_object(): void
    {
        $fields = $this->find(PdfFixtureFactory::formPdf(
            '<< /Fields [10 0 R] >>',
            [10 => '<< /FT /Sig /T (Sign) /F 11 0 R >>', 11 => '2'],
        ));

        self::assertTrue($fields[0]->hidden);
    }

    #[DataProvider('names')]
    public function test_decodes_the_name_to_utf8(string $literal, string $expected): void
    {
        $fields = $this->find(PdfFixtureFactory::formPdf('<< /Fields [10 0 R] >>', [10 => "<< /FT /Sig /T $literal >>"]));

        self::assertSame($expected, $fields[0]->name);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function names(): array
    {
        return [
            'UTF-16 in hexadecimal' => ['<FEFF0041007300730069006E00610074007500720061D83DDE00>', 'Assinatura😀'],
            'UTF-16 in octal' => ['(\\376\\377\\000A\\000\\347)', 'Aç'],
            'UTF-8 with marker' => ["(\xEF\xBB\xBFção)", 'ção'],
            'UTF-8 without marker' => ['(ção)', 'ção'],
            'PDFDocEncoding' => ["(\xE7\xE3o)", 'ção'],
            'PDFDocEncoding outside ISO-8859-1' => ["(\xE7 \\240 \x80)", 'ç € •'],
            'spaces around' => ['( Sign )', ' Sign '],
            'accents of PDFDocEncoding' => ['(Sign \\030)', 'Sign ˘'],
            'line endings' => ["(a\r\nb\rc\\\r\nd)", "a\nb\ncd"],
            'escaped characters' => ['(a \\(b\\) \\\\ c)', 'a (b) \\ c'],
        ];
    }

    #[DataProvider('signableForms')]
    public function test_a_signed_field_keeps_its_name_page_and_rectangle(string $acroForm, array $objects): void
    {
        $original = PdfFixtureFactory::formPdf($acroForm, $objects);
        $document = (new PdfDocumentPreparer)->prepare($original);
        $before = (new SignatureFieldFinder)->find($document);

        $signature = (new SignatureObjectAssembler)->assemble(
            $document,
            SignatureAppearance::new()->withBackgroundImage($this->png())->withRect([1, 2, 3, 4])->addSignAppearanceInPage(7),
            Metadata::new(),
            fieldName: 'Sign',
        );
        $document->addObject($signature);
        $output = (new IncrementalUpdateWriter)->write($document)->raw();

        self::assertStringStartsWith($original, $output);
        $reparsed = (new PdfDocumentPreparer)->prepare($output);
        $after = (new SignatureFieldFinder)->find($reparsed);
        self::assertCount(count($before), $after, 'No field is added.');
        self::assertTrue($after[0]->signed);
        self::assertSame($before[0]->rect, $after[0]->rect);
        self::assertSame($before[0]->page, $after[0]->page);
        self::assertSame($signature->getOid(), $reparsed->getObject($after[0]->fieldOid)['V']->asObjectReferenceOrNull());

        $appearanceOid = $reparsed->getObject($after[0]->widgetOid)['AP']['N']->asObjectReferenceOrNull();
        self::assertSame('[0 0 100 50]', (string) $reparsed->getObject($appearanceOid)['BBox']);
    }

    /**
     * @return array<string, array{string, array<int, string>}>
     */
    public static function signableForms(): array
    {
        $widget = '/P 3 0 R /Rect [10 20 110 70]';

        return [
            'inline form' => ['<< /Fields [10 0 R] >>', [10 => "<< /FT /Sig /T (Sign) $widget >>"]],
            'indirect form' => ['20 0 R', [10 => "<< /FT /Sig /T (Sign) $widget >>", 20 => '<< /Fields [10 0 R] >>']],
            'separated widget' => ['<< /Fields [10 0 R] >>', [10 => '<< /FT /Sig /T (Sign) /Kids [11 0 R] >>', 11 => "<< /Parent 10 0 R $widget >>"]],
        ];
    }

    #[DataProvider('literalNames')]
    public function test_the_name_is_written_as_it_was(string $literal): void
    {
        $document = (new PdfDocumentPreparer)->prepare(
            PdfFixtureFactory::formPdf('<< /Fields [10 0 R] >>', [10 => "<< /FT /Sig /T $literal /P 3 0 R /Rect [10 20 110 70] >>"])
        );
        $name = (new SignatureFieldFinder)->find($document)[0]->name;

        $document->addObject((new SignatureObjectAssembler)->assemble($document, SignatureAppearance::new(), Metadata::new(), fieldName: $name));
        $fields = $this->find((new IncrementalUpdateWriter)->write($document)->raw());

        self::assertSame($name, $fields[0]->name);
        self::assertTrue($fields[0]->signed);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function literalNames(): array
    {
        return [
            'spaces around' => ['( Sign )'],
            'UTF-16 ending in a byte that is a space' => ["(\xFE\xFF\x00S\x01\x20)"],
        ];
    }

    public function test_a_failure_in_the_appearance_leaves_the_field_unsigned(): void
    {
        $document = (new PdfDocumentPreparer)->prepare(
            PdfFixtureFactory::formPdf('<< /Fields [10 0 R] >>', [10 => '<< /FT /Sig /T (Sign) /P 3 0 R /Rect [10 20 110 70] >>'])
        );
        $document->addObject($document->getObject(10));

        try {
            (new SignatureObjectAssembler)->assemble(
                $document,
                SignatureAppearance::new()->withBackgroundImage(''),
                Metadata::new(),
                fieldName: 'Sign',
            );
            self::fail('An empty image was accepted.');
        } catch (PdfCoreStructureException) {
            self::assertFalse((new SignatureFieldFinder)->find($document)[0]->signed);
        }
    }

    public function test_an_invisible_field_gets_no_appearance(): void
    {
        $document = (new PdfDocumentPreparer)->prepare(
            PdfFixtureFactory::formPdf('<< /Fields [10 0 R] >>', [10 => '<< /FT /Sig /T (Sign) /P 3 0 R /Rect [0 0 0 0] >>'])
        );

        (new SignatureObjectAssembler)->assemble(
            $document,
            SignatureAppearance::new()->withBackgroundImage($this->png())->withRect([1, 2, 3, 4]),
            Metadata::new(),
            fieldName: 'Sign',
        );

        self::assertNotNull($document->getObject(10)['V']);
        self::assertFalse(isset($document->getObject(10)['AP']));
    }

    #[DataProvider('unusableFields')]
    public function test_refuses_a_field_that_cannot_be_signed(string $name): void
    {
        $document = (new PdfDocumentPreparer)->prepare(PdfFixtureFactory::formPdf(
            '<< /Fields [10 0 R 11 0 R] >>',
            [10 => '<< /FT /Sig /T (Signed) /V 12 0 R >>', 11 => '<< /FT /Tx /T (Text) >>', 12 => '<< /Type /Sig >>'],
        ));

        $this->expectException(PdfCoreStructureException::class);
        $this->expectExceptionMessage($name);

        (new SignatureObjectAssembler)->assemble($document, SignatureAppearance::new(), Metadata::new(), fieldName: $name);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableFields(): array
    {
        return ['already signed' => ['Signed'], 'not a signature' => ['Text'], 'unknown' => ['Nope']];
    }

    private function png(): string
    {
        return 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC';
    }
}
