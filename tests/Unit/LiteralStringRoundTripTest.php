<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SignerPHP\PdfCore\PdfDocument;
use SignerPHP\PdfCore\PDFObject;
use SignerPHP\PdfCore\Service\IncrementalUpdateWriter;
use SignerPHP\PdfCore\Service\PdfDocumentPreparer;
use SignerPHP\PdfCore\Tests\Support\PdfFixtureFactory;

final class LiteralStringRoundTripTest extends TestCase
{
    /**
     * Literal strings exercising balanced parentheses, escaped parentheses
     * and trailing escaped backslashes, keyed by Info entry.
     */
    private const LITERALS = [
        'Title' => '(Contrato (v2))',
        'Subject' => '(nested ((deep)) and \\) escaped \\( parens)',
        'Author' => '(C:\\\\docs\\\\)',
        'Keywords' => '(odd \\\\\\) run)',
    ];

    public function test_info_literal_strings_survive_an_incremental_update_unchanged(): void
    {
        $info = '<< ';
        foreach (self::LITERALS as $key => $literal) {
            $info .= '/'.$key.' '.$literal.' ';
        }
        $info .= '/Producer (SignerPHP Tests) >>';

        $original = PdfFixtureFactory::minimalPdf($info);
        $document = (new PdfDocumentPreparer)->prepare($original);

        self::assertTrue($document->updateModifyDate());
        $output = (new IncrementalUpdateWriter)->write($document)->raw();

        self::assertStringStartsWith($original, $output);

        $appended = substr($output, strlen($original));
        self::assertStringContainsString('/ModDate', $appended);
        foreach (self::LITERALS as $key => $literal) {
            self::assertStringContainsString('/'.$key.$literal, $appended);
        }

        $reparsed = (new PdfDocumentPreparer)->prepare($output);
        $reparsedInfo = $this->infoObject($reparsed);
        foreach (self::LITERALS as $key => $literal) {
            self::assertSame(substr($literal, 1, -1), $reparsedInfo[$key]->val(), $key);
            self::assertSame($literal, (string) $reparsedInfo[$key], $key);
        }
    }

    private function infoObject(PdfDocument $document): PDFObject
    {
        $infoOid = $document->getTrailerObject()['Info']->asObjectReferenceOrNull();
        self::assertIsInt($infoOid);

        $info = $document->getObject($infoOid);
        self::assertNotNull($info);

        return $info;
    }
}
