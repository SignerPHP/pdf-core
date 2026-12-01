<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Revision;

/**
 * Splits a PDF file into revisions at its `startxref <offset> %%EOF` markers.
 *
 * A marker only ends a revision when its offset points back into the bytes before it at
 * a cross-reference table (`xref`) or a cross-reference stream object (`N G obj`). That
 * rejects `%%EOF` text inside streams and the placeholder `startxref 0` that linearized
 * files often carry. The first-page section of a linearized file (ISO 32000-1, Annex F)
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

        $boundaries = [];
        foreach ($matches as $match) {
            $markerOffset = $match[0][1];
            $eofMarkerEnd = $markerOffset + strlen($match[0][0]);
            $startxref = $this->offsetOrNull($match[1][0]);
            if ($startxref === null || $startxref >= $markerOffset || ! $this->pointsAtCrossReference($pdfContent, $startxref)) {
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

        return str_starts_with($head, 'xref') || preg_match('/^\d+\s+\d+\s+obj\b/', $head) === 1;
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

        if (preg_match('/\/E\s+(\d{1,18})\b/', $parameters, $match) !== 1) {
            return array_slice($boundaries, 1);
        }

        $firstPageEnd = (int) $match[1];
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
    private function linearizationParameters(string $pdfContent): ?string
    {
        $head = substr($pdfContent, 0, 2048);
        if (preg_match('/\d+\s+\d+\s+obj\s*<<(.*?)>>/s', $head, $match) !== 1) {
            return null;
        }

        return preg_match('/\/Linearized\b/', $match[1]) === 1 ? $match[1] : null;
    }
}
