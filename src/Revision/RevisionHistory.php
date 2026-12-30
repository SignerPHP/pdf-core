<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Revision;

use SignerPHP\PdfCore\Exception\PdfCoreException;
use SignerPHP\PdfCore\Exception\PdfCoreStructureException;
use SignerPHP\PdfCore\PdfDocument;
use SignerPHP\PdfCore\PDFObject;
use SignerPHP\PdfCore\Service\PdfDocumentPreparer;
use SignerPHP\PdfCore\XrefEntry;

/**
 * The revisions of a PDF file and what changed between them.
 *
 * Each revision can be opened as it was saved ({@see snapshot()}): the file truncated at
 * the end of that revision, parsed like any other PDF. Changes are found by comparing the
 * cross-reference state of two snapshots and then the parsed content of every object whose
 * location differs. The trailer entries that lead to the content are compared too.
 */
final class RevisionHistory
{
    private const TRAILER_ENTRIES = ['Root', 'Info', 'Encrypt'];

    /** @var array<int, PdfDocument> */
    private array $snapshots = [];

    /**
     * @param  list<DocumentRevision>  $revisions
     * @param  \Closure(string): PdfDocument  $parse
     */
    private function __construct(
        private readonly string $pdfContent,
        private readonly array $revisions,
        private readonly \Closure $parse,
    ) {}

    /**
     * @param  (\Closure(string): PdfDocument)|null  $parse  parses one revision prefix; PdfDocumentPreparer by default
     */
    public static function fromContent(string $pdfContent, ?RevisionLocator $locator = null, ?\Closure $parse = null): self
    {
        return new self(
            $pdfContent,
            ($locator ?? new RevisionLocator)->locate($pdfContent),
            $parse ?? (new PdfDocumentPreparer)->prepare(...),
        );
    }

    /**
     * @return list<DocumentRevision>
     */
    public function revisions(): array
    {
        return $this->revisions;
    }

    public function count(): int
    {
        return count($this->revisions);
    }

    public function revision(int $index): DocumentRevision
    {
        return $this->revisions[$index] ?? throw new \OutOfRangeException(sprintf('Revision %d does not exist.', $index));
    }

    public function last(): DocumentRevision
    {
        return $this->revisions[count($this->revisions) - 1];
    }

    /**
     * Bytes after the end of the last revision: data appended without a cross-reference
     * section, which no conforming reader treats as part of the document.
     */
    public function trailingByteCount(): int
    {
        return strlen($this->pdfContent) - $this->last()->endOffset;
    }

    /**
     * The revision a signed span ending at $offset closes (ByteRange[2] + ByteRange[3]),
     * or null when the span ends anywhere else.
     */
    public function revisionEndingAt(int $offset): ?DocumentRevision
    {
        foreach ($this->revisions as $revision) {
            if ($revision->endsAt($offset)) {
                return $revision;
            }
        }

        return null;
    }

    public function revisionContaining(int $offset): ?DocumentRevision
    {
        foreach ($this->revisions as $revision) {
            if ($revision->contains($offset)) {
                return $revision;
            }
        }

        return null;
    }

    /**
     * The document as it was when revision $index was saved.
     *
     * @throws PdfCoreException when that revision cannot be parsed
     */
    public function snapshot(int $index): PdfDocument
    {
        $revision = $this->revision($index);
        if (! isset($this->snapshots[$index])) {
            try {
                $this->snapshots[$index] = ($this->parse)(substr($this->pdfContent, 0, $revision->endOffset));
            } catch (PdfCoreException $exception) {
                throw $exception;
            } catch (\Throwable $throwable) {
                throw new PdfCoreStructureException(
                    sprintf('Revision %d could not be parsed: %s', $index, $throwable->getMessage()),
                    previous: $throwable,
                );
            }
        }

        return $this->snapshots[$index];
    }

    /**
     * Changes made by the save that produced revision $index.
     */
    public function changesIn(int $index): RevisionChanges
    {
        if ($index < 1) {
            throw new \OutOfRangeException('The first revision has no previous revision to compare with.');
        }

        return $this->changesBetween($index - 1, $index);
    }

    /**
     * Everything that changed after revision $index, up to the last revision.
     */
    public function changesAfter(int $index): RevisionChanges
    {
        return $this->changesBetween($index, $this->last()->index);
    }

    public function changesBetween(int $from, int $to): RevisionChanges
    {
        if ($from > $to) {
            throw new \OutOfRangeException('Revisions must be compared from the older to the newer one.');
        }

        $this->revision($to);
        if ($from === $to) {
            $this->revision($from);

            return new RevisionChanges($from, $to, []);
        }

        $before = $this->snapshot($from);
        $after = $this->snapshot($to);
        $beforeEntries = $before->getXrefEntries();
        $afterEntries = $after->getXrefEntries();
        $oids = array_unique(array_merge(array_keys($beforeEntries), array_keys($afterEntries)));
        sort($oids);

        $containerStreams = $this->containerStreams($from, $to);
        $changes = [];
        $identical = [];
        $containers = [];
        foreach ($oids as $oid) {
            if ($oid === 0) {
                continue;
            }

            $beforeLive = self::isLive($beforeEntries[$oid] ?? null);
            $afterLive = self::isLive($afterEntries[$oid] ?? null);
            if (! $beforeLive && ! $afterLive) {
                continue;
            }

            if ($beforeLive && $afterLive && self::sameLocation($oid, $beforeEntries, $afterEntries)) {
                continue;
            }

            $beforeLive = $beforeLive && ! self::isContainer($oid, $beforeEntries[$oid], $containerStreams);
            $afterLive = $afterLive && ! self::isContainer($oid, $afterEntries[$oid], $containerStreams);
            if (! $beforeLive && ! $afterLive) {
                $containers[] = $oid;

                continue;
            }

            $old = $beforeLive ? self::load($before, $oid) : null;
            $new = $afterLive ? self::load($after, $oid) : null;

            if (! $beforeLive) {
                $changes[] = new ObjectChange($oid, ObjectChangeKind::Added, null, $new, $new === null);

                continue;
            }

            if (! $afterLive) {
                $changes[] = new ObjectChange($oid, ObjectChangeKind::Deleted, $old, null, $old === null);

                continue;
            }

            if ($old !== null && $new !== null && self::canonical($old) === self::canonical($new)) {
                $identical[] = $oid;

                continue;
            }

            $changes[] = new ObjectChange($oid, ObjectChangeKind::Modified, $old, $new, $old === null || $new === null);
        }

        return new RevisionChanges($from, $to, $changes, $identical, self::trailerChanges($before, $after), $containers);
    }

    private static function isLive(?XrefEntry $entry): bool
    {
        return $entry !== null && ! $entry->isFree();
    }

    /**
     * Bytes of earlier revisions never change, so an object found at the same offset, or in
     * the same slot of an object stream found at the same offset, is the same object.
     *
     * @param  array<int, XrefEntry>  $beforeEntries
     * @param  array<int, XrefEntry>  $afterEntries
     */
    private static function sameLocation(int $oid, array $beforeEntries, array $afterEntries): bool
    {
        $before = $beforeEntries[$oid];
        $after = $afterEntries[$oid];
        if ($before->isDirectOffset() && $after->isDirectOffset()) {
            return $before->offset() === $after->offset();
        }

        if (! $before->isObjectStreamReference() || ! $after->isObjectStreamReference()
            || $before->objectStreamId() !== $after->objectStreamId()
            || $before->objectStreamPosition() !== $after->objectStreamPosition()) {
            return false;
        }

        $stream = (int) $before->objectStreamId();
        $beforeStream = $beforeEntries[$stream] ?? null;
        $afterStream = $afterEntries[$stream] ?? null;

        return $beforeStream !== null && $afterStream !== null
            && $beforeStream->isDirectOffset() && $afterStream->isDirectOffset()
            && $beforeStream->offset() === $afterStream->offset();
    }

    private static function load(PdfDocument $document, int $oid): ?PDFObject
    {
        try {
            return $document->findObject($oid);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private static function trailerChanges(PdfDocument $before, PdfDocument $after): array
    {
        $old = $before->getTrailerObject();
        $new = $after->getTrailerObject();

        return array_values(array_filter(
            self::TRAILER_ENTRIES,
            static fn (string $key): bool => serialize($old[$key]) !== serialize($new[$key]),
        ));
    }

    /**
     * The streams that revisions $from to $to use to store cross-reference data or other
     * objects. The role comes from how the file uses a stream, never from its /Type: a page
     * content stream may declare /Type /XRef and is still drawn.
     *
     * @return array{offsets:array<int, true>, objectStreams:array<int, true>}
     */
    private function containerStreams(int $from, int $to): array
    {
        $offsets = [];
        foreach ($this->revisions as $revision) {
            if ($revision->startxref !== null) {
                $offsets[$revision->startxref] = true;
            }
        }

        $objectStreams = [];
        for ($index = $from; $index <= $to; $index++) {
            try {
                $snapshot = $this->snapshot($index);
            } catch (PdfCoreException) {
                // Its containers are then reported as changes, which hides nothing.
                continue;
            }

            $hybridStream = $snapshot->getTrailerObject()['XRefStm']?->asIntOrNull();
            if ($hybridStream !== null) {
                $offsets[$hybridStream] = true;
            }

            foreach ($snapshot->getXrefEntries() as $entry) {
                if ($entry->isObjectStreamReference()) {
                    $objectStreams[(int) $entry->objectStreamId()] = true;
                }
            }
        }

        return ['offsets' => $offsets, 'objectStreams' => $objectStreams];
    }

    /**
     * @param  array{offsets:array<int, true>, objectStreams:array<int, true>}  $containerStreams
     */
    private static function isContainer(int $oid, XrefEntry $entry, array $containerStreams): bool
    {
        return isset($containerStreams['objectStreams'][$oid])
            || ($entry->isDirectOffset() && isset($containerStreams['offsets'][(int) $entry->offset()]));
    }

    /**
     * Everything that makes two objects equal: value kinds and exact strings included.
     */
    private static function canonical(PDFObject $object): string
    {
        return serialize([
            $object->getListValue() ?? $object->getScalarValue() ?? $object->getValue(),
            $object->hasStream() ? $object->getStream() : null,
        ]);
    }
}
