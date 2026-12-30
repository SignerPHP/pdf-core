<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Revision;

use SignerPHP\PdfCore\Exception\PdfCoreException;
use SignerPHP\PdfCore\PdfValue\PDFValue;
use SignerPHP\PdfCore\PdfValue\PDFValueObject;
use SignerPHP\PdfCore\PdfValue\PDFValueType;
use SignerPHP\PdfCore\Service\PdfObjectReader;

/**
 * Splits a PDF file into revisions at its `startxref <offset> %%EOF` markers.
 *
 * A marker only ends a revision when its offset points back into the bytes before it at
 * a cross-reference table (`xref`) or a cross-reference stream (`N G obj` with /Type /XRef),
 * and when it is not part of the data of a stream. That rejects `%%EOF` text inside streams
 * and the placeholder `startxref 0` that linearized files often carry. The first-page section of a linearized file (ISO 32000-1, Annex F)
 * is not a save of its own, so its marker is merged into the next revision.
 */
final class RevisionLocator
{
    /**
     * @return list<DocumentRevision>
     */
    public function locate(string $pdfContent): array
    {
        $boundaries = $this->withoutLinearizationSection($pdfContent, $this->boundaries($pdfContent));

        if ($boundaries === []) {
            $length = strlen($pdfContent);

            return [new DocumentRevision(0, 0, $length, $length, null)];
        }

        $revisions = [];
        $start = 0;
        foreach ($boundaries as $index => [$eofMarkerEnd, $endOffset, $startxref]) {
            $revisions[] = new DocumentRevision($index, $start, $endOffset, $eofMarkerEnd, $startxref);
            $start = $endOffset;
        }

        return $revisions;
    }

    /**
     * @return list<array{0:int,1:int,2:int}> [eofMarkerEnd, endOffset, startxref]
     */
    private function boundaries(string $pdfContent): array
    {
        if (preg_match_all('/startxref\s+(\d{1,19})\s+%%EOF/', $pdfContent, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        $streams = $matches === [] ? [] : $this->streamBodies($pdfContent);
        $boundaries = [];
        foreach ($matches as $match) {
            $markerOffset = $match[0][1];
            $eofMarkerEnd = $markerOffset + strlen($match[0][0]);
            $startxref = $this->offsetOrNull($match[1][0]);
            if ($startxref === null || $startxref >= $markerOffset || ! $this->pointsAtCrossReference($pdfContent, $startxref)
                || $this->isInside($streams, $markerOffset)) {
                continue;
            }

            $boundaries[] = [$eofMarkerEnd, $this->consumeEndOfLine($pdfContent, $eofMarkerEnd), $startxref];
        }

        return $boundaries;
    }

    private function offsetOrNull(string $digits): ?int
    {
        if (strlen($digits) > 18) {
            return null;
        }

        return (int) $digits;
    }

    private function pointsAtCrossReference(string $pdfContent, int $offset): bool
    {
        $head = ltrim(substr($pdfContent, $offset, 64), "\x00\t\n\f\r ");

        if (str_starts_with($head, 'xref')) {
            return true;
        }

        return preg_match('/^\d+\s+\d+\s+obj\b/', $head) === 1
            && $this->name($this->dictionaryAt($pdfContent, $offset)?->get('Type')) === 'XRef';
    }

    /**
     * The data of every stream in the file, in order. The end comes from /Length when
     * `endstream` follows it, so that data containing the word `endstream` does not end early;
     * otherwise the data ends at the next `endstream`.
     *
     * @return list<array{0:int,1:int}> [start, exclusive end]
     */
    private function streamBodies(string $pdfContent): array
    {
        $integers = $this->integerObjects($pdfContent);
        $bodies = [];
        $position = 0;
        while (preg_match('/>>\s*+stream(?:\r\n|\n|\r)/', $pdfContent, $match, PREG_OFFSET_CAPTURE, $position) === 1) {
            $start = $match[0][1] + strlen($match[0][0]);
            $end = $this->declaredStreamEnd($pdfContent, $integers, $position, $match[0][1], $start)
                ?? strpos($pdfContent, 'endstream', $start);
            if ($end === false) {
                break;
            }

            $bodies[] = [$start, $end];
            $position = $end;
        }

        return $bodies;
    }

    /**
     * Every value written for each object that holds only an integer, as an indirect /Length does.
     *
     * @return array<int, list<int>>
     */
    private function integerObjects(string $pdfContent): array
    {
        $integers = [];
        preg_match_all('/\b(\d{1,10})\s+\d{1,5}\s+obj\s*+(\d{1,18})\s*+endobj\b/', $pdfContent, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $integers[(int) $match[1]][] = (int) $match[2];
        }

        return $integers;
    }

    /**
     * @param  array<int, list<int>>  $integers
     */
    private function declaredStreamEnd(string $pdfContent, array $integers, int $from, int $dictionaryEnd, int $start): ?int
    {
        $header = substr($pdfContent, $from, $dictionaryEnd - $from);
        $object = strrpos($header, ' obj');
        if ($object === false
            || preg_match_all('/\/Length\s+(\d{1,18})\b(\s+\d+\s+R\b)?/', $header, $matches, PREG_SET_ORDER, $object) === false) {
            return null;
        }

        $lengths = array_merge(...array_map(
            static fn (array $match): array => isset($match[2]) ? $integers[(int) $match[1]] ?? [] : [(int) $match[1]],
            $matches,
        ));
        foreach ($lengths as $length) {
            $end = $start + $length;
            if ($end <= strlen($pdfContent) && preg_match('/\G\s*+endstream\b/', $pdfContent, $match, 0, $end) === 1) {
                return $end;
            }
        }

        return null;
    }

    /**
     * @param  list<array{0:int,1:int}>  $ranges  in ascending order
     */
    private function isInside(array $ranges, int $offset): bool
    {
        $low = 0;
        $high = count($ranges) - 1;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            if ($offset < $ranges[$middle][0]) {
                $high = $middle - 1;
            } elseif ($offset >= $ranges[$middle][1]) {
                $low = $middle + 1;
            } else {
                return true;
            }
        }

        return false;
    }

    private function dictionaryAt(string $pdfContent, int $offset): ?PDFValueObject
    {
        try {
            $object = (new PdfObjectReader)->objectFromBuffer($pdfContent, null, $offset);
        } catch (PdfCoreException) {
            return null;
        }

        return $object->hasDictionaryValue() ? $object->getValue() : null;
    }

    private function name(?PDFValue $value): ?string
    {
        return $value instanceof PDFValueType ? ltrim(trim((string) $value->val()), '/') : null;
    }

    private function consumeEndOfLine(string $pdfContent, int $offset): int
    {
        if (substr($pdfContent, $offset, 2) === "\r\n") {
            return $offset + 2;
        }

        $next = $pdfContent[$offset] ?? '';

        return ($next === "\n" || $next === "\r") ? $offset + 1 : $offset;
    }

    /**
     * Drops the marker of the first-page section of a linearized file. That section ends
     * before the end of the first page (/E of the linearization parameter dictionary,
     * ISO 32000-1, F.2); when /E is unreadable, the first of several markers is dropped.
     *
     * @param  list<array{0:int,1:int,2:int}>  $boundaries
     * @return list<array{0:int,1:int,2:int}>
     */
    private function withoutLinearizationSection(string $pdfContent, array $boundaries): array
    {
        if (count($boundaries) < 2) {
            return $boundaries;
        }

        $parameters = $this->linearizationParameters($pdfContent);
        if ($parameters === null) {
            return $boundaries;
        }

        $firstPageEnd = $parameters->get('E')?->asIntOrNull();
        if ($firstPageEnd === null) {
            return array_slice($boundaries, 1);
        }

        $kept = array_values(array_filter(
            $boundaries,
            static fn (array $boundary): bool => $boundary[0] > $firstPageEnd,
        ));

        return $kept === [] ? $boundaries : $kept;
    }

    /**
     * A linearized file starts with the linearization parameter dictionary as its first
     * indirect object (ISO 32000-1, F.2).
     */
    private function linearizationParameters(string $pdfContent): ?PDFValueObject
    {
        if (preg_match('/\d+\s+\d+\s+obj\b/', substr($pdfContent, 0, 2048), $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $dictionary = $this->dictionaryAt($pdfContent, $match[0][1]);

        return $dictionary?->has('Linearized') === true ? $dictionary : null;
    }
}
