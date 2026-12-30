<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SignerPHP\PdfCore\Exception\PdfCoreStructureException;
use SignerPHP\PdfCore\PdfDocument;
use SignerPHP\PdfCore\Revision\ObjectChange;
use SignerPHP\PdfCore\Revision\ObjectChangeKind;
use SignerPHP\PdfCore\Revision\RevisionHistory;
use SignerPHP\PdfCore\Tests\Support\IncrementalPdfBuilder;

final class RevisionHistoryTest extends TestCase
{
    public function test_snapshots_show_each_revision_as_it_was_saved(): void
    {
        $pdf = IncrementalPdfBuilder::onePage([5 => '<< /Producer (first) >>'])
            ->revision([5 => '<< /Producer (second) >>'])
            ->pdf();

        $history = RevisionHistory::fromContent($pdf);

        self::assertSame(2, $history->count());
        self::assertSame('first', $history->snapshot(0)->getObject(5)?->getField('Producer')?->val());
        self::assertSame('second', $history->snapshot(1)->getObject(5)?->getField('Producer')?->val());
        self::assertSame($history->snapshot(1), $history->snapshot(1));
        self::assertSame($history->revision(1), $history->last());
        self::assertSame($history->revisions()[0], $history->revision(0));
    }

    public function test_changes_in_a_revision_are_added_modified_and_deleted_objects(): void
    {
        $pdf = IncrementalPdfBuilder::onePage([5 => '<< /Producer (first) >>', 6 => '<< /Type /Annot /Subtype /Text >>'])
            ->revision([3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 144] /Contents 4 0 R /Rotate 90 >>', 7 => '<< /Type /Sig >>'], free: [6])
            ->pdf();

        $changes = RevisionHistory::fromContent($pdf)->changesIn(1);

        self::assertSame([0, 1], [$changes->fromRevision, $changes->toRevision]);
        self::assertFalse($changes->isEmpty());
        self::assertSame([[3, 'modified', 'Page'], [6, 'deleted', 'Annot'], [7, 'added', 'Sig']], $this->summary($changes->changes));
        self::assertSame(['Page'], array_map(static fn (ObjectChange $change): ?string => $change->type(), $changes->ofKind(ObjectChangeKind::Modified)));
        self::assertNull($changes->change(6)?->after);
        self::assertNull($changes->change(7)?->before);
        self::assertSame('90', (string) $changes->change(3)?->after?->getField('Rotate')?->val());
        self::assertNull($changes->change(42));
    }

    public function test_objects_rewritten_with_identical_content_are_not_changes(): void
    {
        $pdf = IncrementalPdfBuilder::onePage()
            ->revision([1 => '<<   /Type /Catalog    /Pages 2 0 R >>', 5 => '<< /Producer (x) >>'])
            ->pdf();

        $changes = RevisionHistory::fromContent($pdf)->changesIn(1);

        self::assertSame([[5, 'added', null]], $this->summary($changes->changes));
        self::assertSame([1], $changes->identicalRewrites);
    }

    public function test_stream_content_counts_as_content(): void
    {
        $pdf = IncrementalPdfBuilder::onePage()
            ->revision([4 => "<< /Length 6 >>\nstream\nHello!\nendstream"])
            ->revision([4 => "<< /Length 6 >>\nstream\nWorld!\nendstream"])
            ->pdf();

        self::assertSame([[4, 'modified', null]], $this->summary(RevisionHistory::fromContent($pdf)->changesIn(2)->changes));
    }

    #[DataProvider('differentContents')]
    public function test_contents_that_only_look_alike_are_changes(string $before, string $after): void
    {
        $pdf = IncrementalPdfBuilder::onePage([5 => $before])->revision([5 => $after])->pdf();

        self::assertSame([5], array_column(RevisionHistory::fromContent($pdf)->changesIn(1)->changes, 'oid'));
    }

    /**
     * @return iterable<string, array{0:string, 1:string}>
     */
    public static function differentContents(): iterable
    {
        yield 'dictionary and empty stream' => ['<< /Length 0 >>', "<< /Length 0 >>\nstream\n\nendstream"];
        yield 'array and scalar' => ['[42]', '42'];
        yield 'name and string' => ['/Yes', '(Yes)'];
        yield 'spaces around a string' => ['<< /V (10) >>', '<< /V ( 10 ) >>'];
        yield 'page content declared as a cross-reference stream' => [
            "<< /Type /XRef /Length 6 >>\nstream\nHello!\nendstream",
            "<< /Type /XRef /Length 6 >>\nstream\nWorld!\nendstream",
        ];
        yield 'page content declared as an object stream' => [
            "<< /Type /ObjStm /Length 6 >>\nstream\nHello!\nendstream",
            "<< /Type /ObjStm /Length 6 >>\nstream\nWorld!\nendstream",
        ];
    }

    #[DataProvider('crossReferenceModes')]
    public function test_pointing_the_trailer_at_another_catalog_is_a_change(string $mode): void
    {
        $base = IncrementalPdfBuilder::onePage([5 => '<< /Type /Catalog /Pages 2 0 R >>'], mode: $mode)->revision([], mode: $mode)->pdf();
        $pdf = substr_replace($base, '/Root 5 0 R', (int) strrpos($base, '/Root 1 0 R'), strlen('/Root 1 0 R'));

        $changes = RevisionHistory::fromContent($pdf)->changesAfter(0);

        self::assertSame([], $changes->changes);
        self::assertSame(['Root'], $changes->trailerChanges);
        self::assertFalse($changes->isEmpty());
        self::assertTrue(RevisionHistory::fromContent($base)->changesAfter(0)->isEmpty());
    }

    /**
     * @return iterable<string, array{0:string}>
     */
    public static function crossReferenceModes(): iterable
    {
        yield 'table' => ['table'];
        yield 'stream' => ['stream'];
    }

    public function test_changes_after_a_revision_span_every_later_save(): void
    {
        $pdf = IncrementalPdfBuilder::onePage()
            ->revision([5 => '<< /Type /Sig >>'])
            ->revision([6 => '<< /Type /DSS >>'])
            ->revision([7 => '<< /Type /DocTimeStamp >>', 6 => '<< /Type /DSS /VRI 8 0 R >>'])
            ->pdf();

        $history = RevisionHistory::fromContent($pdf);

        self::assertSame([[6, 'added', 'DSS'], [7, 'added', 'DocTimeStamp']], $this->summary($history->changesAfter(1)->changes));
        self::assertSame([[6, 'modified', 'DSS'], [7, 'added', 'DocTimeStamp']], $this->summary($history->changesIn(3)->changes));
        self::assertTrue($history->changesAfter(3)->isEmpty());
        self::assertSame([[5, 'added', 'Sig'], [6, 'added', 'DSS'], [7, 'added', 'DocTimeStamp']], $this->summary($history->changesBetween(0, 3)->changes));
    }

    public function test_cross_reference_streams_and_object_streams_are_containers_not_changes(): void
    {
        $pdf = IncrementalPdfBuilder::onePage(mode: 'stream')
            ->revision([5 => '<< /Type /Sig >>', 6 => '<< /Type /Annot >>', 1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm << >> >>'], mode: 'stream', inObjectStream: [6, 1])
            ->pdf();

        $changes = RevisionHistory::fromContent($pdf)->changesIn(1);

        self::assertSame([[1, 'modified', 'Catalog'], [5, 'added', 'Sig'], [6, 'added', 'Annot']], $this->summary($changes->changes));
        self::assertSame([902, 903], $changes->containers);
    }

    public function test_object_streams_replaced_by_a_later_save_are_still_containers(): void
    {
        $pdf = IncrementalPdfBuilder::onePage(mode: 'stream')
            ->revision([5 => '<< /Producer (a) >>'], mode: 'stream', inObjectStream: [5])
            ->revision([5 => '<< /Producer (b) >>'], mode: 'stream')
            ->pdf();

        self::assertSame([[5, 'added', null]], $this->summary(RevisionHistory::fromContent($pdf)->changesAfter(0)->changes));
    }

    public function test_objects_left_in_an_unchanged_object_stream_are_unchanged(): void
    {
        $pdf = IncrementalPdfBuilder::onePage([5 => '<< /Producer (a) >>', 6 => '<< /Producer (b) >>'], mode: 'stream')
            ->revision([5 => '<< /Producer (a) >>', 6 => '<< /Producer (b) >>'], mode: 'stream', inObjectStream: [5, 6])
            ->revision([7 => '<< /Producer (c) >>'], mode: 'stream')
            ->pdf();

        $history = RevisionHistory::fromContent($pdf);

        self::assertSame([[7, 'added', null]], $this->summary($history->changesIn(2)->changes));
        self::assertSame([5, 6], $history->changesIn(1)->identicalRewrites);
    }

    public function test_object_moved_to_another_slot_of_an_object_stream_is_compared_by_content(): void
    {
        $pdf = IncrementalPdfBuilder::onePage([5 => '<< /Producer (a) >>', 6 => '<< /Producer (b) >>'], mode: 'stream')
            ->revision([5 => '<< /Producer (a) >>', 6 => '<< /Producer (b) >>'], mode: 'stream', inObjectStream: [5, 6])
            ->revision([5 => '<< /Producer (a) >>', 6 => '<< /Producer (B) >>'], mode: 'stream', inObjectStream: [6, 5])
            ->pdf();

        $changes = RevisionHistory::fromContent($pdf)->changesIn(2);

        self::assertSame([[6, 'modified', null]], $this->summary($changes->changes));
        self::assertSame([5], $changes->identicalRewrites);
    }

    public function test_objects_free_on_both_sides_are_not_changes(): void
    {
        $pdf = IncrementalPdfBuilder::onePage([6 => '<< /Producer (x) >>'])
            ->revision([], free: [6])
            ->revision([7 => '<< /Producer (y) >>'], free: [6])
            ->pdf();

        self::assertSame([[7, 'added', null]], $this->summary(RevisionHistory::fromContent($pdf)->changesIn(2)->changes));
    }

    public function test_a_container_slot_reused_by_a_content_object_is_an_addition(): void
    {
        $pdf = IncrementalPdfBuilder::onePage(mode: 'stream')
            ->revision([901 => '<< /Type /Annot >>'])
            ->pdf();

        self::assertSame([[901, 'added', 'Annot']], $this->summary(RevisionHistory::fromContent($pdf)->changesIn(1)->changes));
    }

    public function test_unreadable_objects_are_reported_as_changes(): void
    {
        $base = IncrementalPdfBuilder::onePage()->pdf();
        $broken = "5 0 obj\n<< /Producer (x) \nendobj\n";
        $offset = strlen($base);
        $pdf = $base.$broken;
        $xref = strlen($pdf);
        $pdf .= "xref\n5 1\n".sprintf('%010d 00000 n ', $offset)."\ntrailer\n<< /Size 6 /Root 1 0 R /Prev ".(int) RevisionHistory::fromContent($base)->last()->startxref." >>\nstartxref\n".$xref."\n%%EOF\n";

        $change = RevisionHistory::fromContent($pdf)->changesIn(1)->change(5);

        self::assertNotNull($change);
        self::assertSame(ObjectChangeKind::Added, $change->kind);
        self::assertTrue($change->unreadable);
        self::assertNull($change->type());
    }

    public function test_maps_signed_spans_and_offsets_to_revisions(): void
    {
        $base = IncrementalPdfBuilder::onePage();
        $first = strlen($base->pdf());
        $pdf = $base->revision([5 => '<< >>'])->pdf();
        $history = RevisionHistory::fromContent($pdf);

        self::assertSame(0, $history->revisionEndingAt($first)?->index);
        self::assertSame(0, $history->revisionEndingAt($first - 1)?->index);
        self::assertSame(1, $history->revisionEndingAt(strlen($pdf))?->index);
        self::assertNull($history->revisionEndingAt($first - 2));
        self::assertSame(0, $history->revisionContaining(0)?->index);
        self::assertSame(1, $history->revisionContaining($first)?->index);
        self::assertNull($history->revisionContaining(strlen($pdf)));
        self::assertTrue($history->revision(1)->contains($first));
        self::assertSame(0, $history->trailingByteCount());
    }

    public function test_counts_bytes_appended_after_the_last_revision(): void
    {
        $pdf = IncrementalPdfBuilder::onePage()->appendRaw('appended garbage')->pdf();

        $history = RevisionHistory::fromContent($pdf);

        self::assertSame(16, $history->trailingByteCount());
        self::assertSame(1, $history->count());
        self::assertSame(1, $history->snapshot(0)->getObject(1)?->getOid());
    }

    public function test_rejects_unknown_revisions_and_reversed_comparisons(): void
    {
        $history = RevisionHistory::fromContent(IncrementalPdfBuilder::onePage()->revision([5 => '<< >>'])->pdf());

        self::assertTrue($history->changesBetween(1, 1)->isEmpty());
        foreach ([
            fn () => $history->revision(2),
            fn () => $history->changesIn(0),
            fn () => $history->changesBetween(1, 0),
            fn () => $history->changesBetween(0, 5),
            fn () => $history->changesBetween(-1, -1),
        ] as $call) {
            try {
                $call();
                self::fail('Expected OutOfRangeException.');
            } catch (\OutOfRangeException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_wraps_parser_failures_in_a_structure_exception(): void
    {
        $failing = new \RuntimeException('boom');

        try {
            RevisionHistory::fromContent('%PDF-1.4', parse: static fn (): PdfDocument => throw $failing)->snapshot(0);
            self::fail('Expected PdfCoreStructureException.');
        } catch (PdfCoreStructureException $exception) {
            self::assertStringContainsString('Revision 0 could not be parsed', $exception->getMessage());
            self::assertSame($failing, $exception->getPrevious());
        }

        $structure = new PdfCoreStructureException('kept');
        try {
            RevisionHistory::fromContent('%PDF-1.4', parse: static fn (): PdfDocument => throw $structure)->snapshot(0);
            self::fail('Expected PdfCoreStructureException.');
        } catch (PdfCoreStructureException $exception) {
            self::assertSame($structure, $exception);
        }
    }

    /**
     * @param  list<ObjectChange>  $changes
     * @return list<array{0:int,1:string,2:?string}>
     */
    private function summary(array $changes): array
    {
        return array_map(static fn (ObjectChange $change): array => [$change->oid, $change->kind->value, $change->type()], $changes);
    }
}
