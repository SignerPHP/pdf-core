<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SignerPHP\PdfCore\Revision\DocumentRevision;
use SignerPHP\PdfCore\Revision\RevisionLocator;
use SignerPHP\PdfCore\Tests\Support\IncrementalPdfBuilder;

final class RevisionLocatorTest extends TestCase
{
    public function test_splits_incremental_saves_at_each_eof_marker(): void
    {
        $base = IncrementalPdfBuilder::onePage();
        $first = $base->pdf();
        $pdf = $base->revision([5 => '<< /Producer (update) >>'])->pdf();

        $revisions = (new RevisionLocator)->locate($pdf);

        self::assertCount(2, $revisions);
        self::assertSame([0, 0, strlen($first)], [$revisions[0]->index, $revisions[0]->startOffset, $revisions[0]->endOffset]);
        self::assertSame(strlen($first) - 1, $revisions[0]->eofMarkerEnd);
        self::assertSame([1, strlen($first), strlen($pdf)], [$revisions[1]->index, $revisions[1]->startOffset, $revisions[1]->endOffset]);
        self::assertSame(strrpos($pdf, "\nxref\n") + 1, $revisions[1]->startxref);
        self::assertSame(strlen($pdf) - strlen($first), $revisions[1]->length());
    }

    public function test_end_of_line_after_eof_belongs_to_the_revision(): void
    {
        foreach (["\r\n" => 2, "\r" => 1, '' => 0] as $eol => $length) {
            $pdf = IncrementalPdfBuilder::create()->withEndOfLine($eol)->revision([1 => '<< /Type /Catalog >>'])->pdf();

            $revision = (new RevisionLocator)->locate($pdf)[0];

            self::assertSame(strlen($pdf), $revision->endOffset);
            self::assertSame(strlen($pdf) - $length, $revision->eofMarkerEnd);
            self::assertTrue($revision->endsAt($revision->endOffset));
            self::assertTrue($revision->endsAt($revision->eofMarkerEnd));
            self::assertFalse($revision->endsAt($revision->endOffset + 1));
        }
    }

    public function test_ignores_markers_that_do_not_point_at_a_cross_reference_section(): void
    {
        $stream = "startxref\n0\n%%EOF\nstartxref\n9\n%%EOF\n";
        $pdf = IncrementalPdfBuilder::onePage([
            5 => '<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream',
        ])->pdf();

        $revisions = (new RevisionLocator)->locate($pdf);

        self::assertCount(1, $revisions);
        self::assertSame(strlen($pdf), $revisions[0]->endOffset);
    }

    #[DataProvider('markersInsideStreams')]
    public function test_markers_inside_streams_do_not_end_revisions(string $target, string $before, string $lengthObject): void
    {
        $base = IncrementalPdfBuilder::onePage();
        $first = $base->pdf();
        $data = $before."startxref\n".strpos($first, $target)."\n%%EOF\n";
        $length = $lengthObject === '' ? (string) strlen($data) : '6 0 R';
        $pdf = $base->revision([
            5 => '<< /Length '.$length." >>\nstream\n".$data."\nendstream",
            6 => (string) strlen($data),
        ])->pdf();

        $revisions = (new RevisionLocator)->locate($pdf);

        self::assertSame([strlen($first), strlen($pdf)], array_column($revisions, 'endOffset'));
    }

    /**
     * @return iterable<string, array{0:string, 1:string, 2:string}>
     */
    public static function markersInsideStreams(): iterable
    {
        yield 'pointing at a real table' => ["xref\n", '', ''];
        yield 'pointing at an ordinary object' => ['1 0 obj', '', ''];
        yield 'after the word endstream in the data' => ["xref\n", "endstream\n", ''];
        yield 'with the length in another object' => ["xref\n", '', 'indirect'];
        yield 'after the word endstream, with the length in another object' => ["xref\n", "endstream\n", 'indirect'];
    }

    public function test_ignores_markers_pointing_at_an_ordinary_object(): void
    {
        $pdf = IncrementalPdfBuilder::onePage()->pdf();
        $tampered = $pdf."startxref\n".strpos($pdf, '1 0 obj')."\n%%EOF\n";

        self::assertCount(1, (new RevisionLocator)->locate($tampered));
    }

    public function test_the_word_linearized_in_a_string_does_not_hide_a_revision(): void
    {
        $pdf = IncrementalPdfBuilder::onePage(catalogExtra: '/Note (/Linearized 1) ')
            ->revision([5 => '<< /Producer (update) >>'])
            ->pdf();

        self::assertCount(2, (new RevisionLocator)->locate($pdf));
    }

    public function test_ignores_markers_pointing_forward_or_with_absurd_offsets(): void
    {
        $pdf = IncrementalPdfBuilder::onePage()->pdf();
        $tampered = $pdf."startxref\n".(strlen($pdf) + 100)."\n%%EOF\nstartxref\n9999999999999999999\n%%EOF\n";

        self::assertCount(1, (new RevisionLocator)->locate($tampered));
    }

    public function test_cross_reference_streams_end_revisions(): void
    {
        $pdf = IncrementalPdfBuilder::onePage(mode: 'stream')
            ->revision([5 => '<< /Producer (update) >>'], mode: 'stream')
            ->pdf();

        $revisions = (new RevisionLocator)->locate($pdf);

        self::assertCount(2, $revisions);
        self::assertMatchesRegularExpression('/^\d+ 0 obj/', substr($pdf, (int) $revisions[1]->startxref, 12));
    }

    public function test_file_without_markers_is_one_revision_without_startxref(): void
    {
        $revisions = (new RevisionLocator)->locate("%PDF-1.4\n1 0 obj\n<< >>\nendobj\n");

        self::assertEquals([new DocumentRevision(0, 0, 30, 30, null)], $revisions);
    }

    public function test_first_page_section_of_a_linearized_file_is_not_a_revision(): void
    {
        $pdf = $this->linearized(firstPageStartxref: true);
        $end = strpos($pdf, 'FIRST-PAGE-END');

        $revisions = (new RevisionLocator)->locate($pdf);

        self::assertCount(2, $revisions);
        self::assertSame(0, $revisions[0]->startOffset);
        self::assertGreaterThan($end, $revisions[0]->endOffset);
        self::assertSame($revisions[0]->endOffset, $revisions[1]->startOffset);
    }

    public function test_linearized_placeholder_startxref_zero_is_ignored(): void
    {
        $revisions = (new RevisionLocator)->locate($this->linearized(firstPageStartxref: false));

        self::assertCount(2, $revisions);
    }

    public function test_linearized_file_without_first_page_end_drops_only_the_first_marker(): void
    {
        $pdf = str_replace('/E 999', '/X 999', $this->linearized(firstPageStartxref: true));

        self::assertCount(2, (new RevisionLocator)->locate($pdf));
    }

    public function test_files_with_no_object_near_the_start_are_not_linearized(): void
    {
        $pdf = IncrementalPdfBuilder::create(header: "%PDF-1.7\n%".str_repeat('x', 3000)."\n")
            ->revision([1 => '<< /Type /Catalog >>'])
            ->revision([2 => '<< >>'])
            ->pdf();

        self::assertCount(2, (new RevisionLocator)->locate($pdf));
    }

    public function test_linearization_dictionary_must_be_the_first_object(): void
    {
        $pdf = IncrementalPdfBuilder::onePage([9 => '<< /Linearized 1 /E 5 >>'])
            ->revision([5 => '<< /Producer (update) >>'])
            ->pdf();

        self::assertCount(2, (new RevisionLocator)->locate($pdf));
    }

    public function test_all_markers_are_kept_when_every_one_precedes_the_first_page_end(): void
    {
        $pdf = $this->linearized(firstPageStartxref: true, firstPageEnd: 99999999);

        self::assertCount(3, (new RevisionLocator)->locate($pdf));
    }

    /**
     * A linearized layout (ISO 32000-1, Annex F) followed by one incremental update: the
     * first-page cross-reference section has its own startxref/%%EOF, and the final
     * startxref points back to it.
     */
    private function linearized(bool $firstPageStartxref, int $firstPageEnd = 999): string
    {
        $pdf = "%PDF-1.7\n";
        $linearization = strlen($pdf);
        $pdf .= "9 0 obj\n<< /Linearized 1 /L 0 /E ".$firstPageEnd." /N 1 /T 0 /H [0 0] /O 3 >>\nendobj\n";
        $firstXref = strlen($pdf);
        $pdf .= "xref\n9 1\n".sprintf('%010d 00000 n ', $linearization)."\ntrailer\n<< /Size 10 /Root 1 0 R /Prev MAINXREF >>\n";
        $pdf .= 'startxref
'.($firstPageStartxref ? $firstXref : 0)."\n%%EOF\n";
        $pdf .= "% FIRST-PAGE-END\n";
        $pdf = str_pad($pdf, 1000, ' ')."\n";
        $offsets = [];
        foreach ([1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', 3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 10 10] >>'] as $oid => $body) {
            $offsets[$oid] = strlen($pdf);
            $pdf .= $oid." 0 obj\n".$body."\nendobj\n";
        }

        $mainXref = strlen($pdf);
        $pdf .= "xref\n0 4\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf('%010d 00000 n ', $offset)."\n";
        }

        $pdf .= "trailer\n<< /Size 4 >>\nstartxref\n".$firstXref."\n%%EOF\n";
        $pdf = str_replace('MAINXREF', str_pad((string) $mainXref, 8, ' '), $pdf);
        $updateXref = strlen($pdf) + strlen("5 0 obj\n<< >>\nendobj\n");
        $pdf .= "5 0 obj\n<< >>\nendobj\nxref\n5 1\n".sprintf('%010d 00000 n ', $updateXref - strlen("5 0 obj\n<< >>\nendobj\n"))."\ntrailer\n<< /Size 10 /Root 1 0 R /Prev ".$firstXref." >>\nstartxref\n".$updateXref."\n%%EOF\n";

        return $pdf;
    }
}
