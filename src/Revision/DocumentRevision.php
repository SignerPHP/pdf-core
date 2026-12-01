<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Revision;

/**
 * One revision of a PDF file: the bytes written by one save, from the end of the
 * previous revision through this revision's `%%EOF` marker (ISO 32000-1, 7.5.6).
 */
final readonly class DocumentRevision
{
    /**
     * @param  int  $startOffset  first byte of the revision
     * @param  int  $endOffset  exclusive end, including one end-of-line marker after `%%EOF`
     * @param  int  $eofMarkerEnd  exclusive end of the `%%EOF` marker itself
     * @param  int|null  $startxref  offset declared by `startxref`; null when the file has no usable marker
     */
    public function __construct(
        public int $index,
        public int $startOffset,
        public int $endOffset,
        public int $eofMarkerEnd,
        public ?int $startxref,
    ) {}

    public function length(): int
    {
        return $this->endOffset - $this->startOffset;
    }

    /**
     * Whether a signed span ending at $offset (ByteRange[2] + ByteRange[3]) ends this
     * revision. Writers differ on whether the end-of-line after `%%EOF` is signed, so
     * both ends are accepted.
     */
    public function endsAt(int $offset): bool
    {
        return $offset === $this->endOffset || $offset === $this->eofMarkerEnd;
    }

    public function contains(int $offset): bool
    {
        return $offset >= $this->startOffset && $offset < $this->endOffset;
    }
}
