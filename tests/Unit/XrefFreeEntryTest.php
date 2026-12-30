<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SignerPHP\PdfCore\Service\PdfDocumentPreparer;
use SignerPHP\PdfCore\Tests\Support\IncrementalPdfBuilder;

final class XrefFreeEntryTest extends TestCase
{
    public function test_free_entry_in_a_later_table_deletes_the_object(): void
    {
        $pdf = IncrementalPdfBuilder::onePage([5 => '<< /Producer (kept) >>', 6 => '<< /Producer (deleted) >>'])
            ->revision([7 => '<< /Producer (new) >>'], free: [6])
            ->pdf();

        $document = (new PdfDocumentPreparer)->prepare($pdf);

        self::assertNull($document->getObject(6));
        self::assertTrue($document->getXrefEntries()[6]->isFree());
        self::assertSame('kept', $document->getObject(5)?->getField('Producer')?->val());
        self::assertSame('new', $document->getObject(7)?->getField('Producer')?->val());
    }

    public function test_free_entry_in_a_later_stream_deletes_the_object(): void
    {
        $pdf = IncrementalPdfBuilder::onePage([6 => '<< /Producer (deleted) >>'], mode: 'stream')
            ->revision([7 => '<< /Producer (new) >>'], free: [6], mode: 'stream')
            ->pdf();

        self::assertNull((new PdfDocumentPreparer)->prepare($pdf)->getObject(6));
    }

    public function test_object_freed_then_reused_resolves_to_the_newest_definition(): void
    {
        $pdf = IncrementalPdfBuilder::onePage([6 => '<< /Producer (first) >>'])
            ->revision([], free: [6])
            ->revision([6 => '<< /Producer (reused) >>'])
            ->pdf();

        self::assertSame('reused', (new PdfDocumentPreparer)->prepare($pdf)->getObject(6)?->getField('Producer')?->val());
    }
}
