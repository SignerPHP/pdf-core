<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Tests\Support;

/**
 * Builds PDF files revision by revision, the way incremental saves do: every revision
 * appends objects and a cross-reference section (table or stream) whose /Prev points to
 * the previous one. Objects can be placed in an object stream and earlier objects freed.
 */
final class IncrementalPdfBuilder
{
    private string $pdf;

    private int $size = 1;

    private ?int $lastXref = null;

    private string $eol = "\n";

    private int $revisions = 0;

    private string $trailerEntries = '';

    /** Cross-reference and object streams get numbers far above the content objects. */
    private const CONTAINER_BASE = 900;

    private function __construct(private readonly int $root, string $header)
    {
        $this->pdf = $header;
    }

    public static function create(int $root = 1, string $header = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n"): self
    {
        return new self($root, $header);
    }

    /**
     * A one-page document: 1 catalog, 2 pages, 3 page, 4 content stream.
     *
     * @param  array<int, string>  $extra  additional objects, or overrides of the four above
     */
    public static function onePage(array $extra = [], string $catalogExtra = '', string $mode = 'table'): self
    {
        $content = "BT /F1 12 Tf 72 72 Td (Hello) Tj ET\n";
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R '.$catalogExtra.'>>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 144] /Contents 4 0 R >>',
            4 => '<< /Length '.strlen($content)." >>\nstream\n".$content.'endstream',
        ];

        return self::create()->revision($extra + $objects, mode: $mode);
    }

    /**
     * Extra entries written in the trailer of every later cross-reference table.
     */
    public function withTrailerEntries(string $entries): self
    {
        $this->trailerEntries = ' '.trim($entries);

        return $this;
    }

    public function withEndOfLine(string $eol): self
    {
        $this->eol = $eol;

        return $this;
    }

    /**
     * Appends one revision.
     *
     * @param  array<int, string>  $objects  object number => object body
     * @param  list<int>  $free  object numbers to mark free
     * @param  'table'|'stream'  $mode
     * @param  list<int>  $inObjectStream  objects of $objects to write inside a new object stream
     */
    public function revision(array $objects, array $free = [], string $mode = 'table', array $inObjectStream = []): self
    {
        ksort($objects);
        $entries = [];
        foreach ($objects as $oid => $body) {
            if (in_array($oid, $inObjectStream, true)) {
                continue;
            }

            $entries[$oid] = [1, strlen($this->pdf), 0];
            $this->pdf .= $oid." 0 obj\n".$body."\nendobj\n";
            $this->size = max($this->size, $oid + 1);
        }

        if ($inObjectStream !== []) {
            $streamOid = self::CONTAINER_BASE + 2 * $this->revisions;
            $header = '';
            $bodies = '';
            foreach ($inObjectStream as $index => $oid) {
                $header .= $oid.' '.strlen($bodies).' ';
                $bodies .= $objects[$oid]."\n";
                $entries[$oid] = [2, $streamOid, $index];
                $this->size = max($this->size, $oid + 1);
            }

            $data = $header.$bodies;
            $entries[$streamOid] = [1, strlen($this->pdf), 0];
            $this->pdf .= $streamOid.' 0 obj
<< /Type /ObjStm /N '.count($inObjectStream).' /First '.strlen($header).' /Length '.strlen($data)." >>\nstream\n".$data."\nendstream\nendobj\n";
            $this->size = max($this->size, $streamOid + 1);
        }

        foreach ($free as $oid) {
            $entries[$oid] = [0, 0, 1];
        }

        if ($this->lastXref === null) {
            $entries[0] = [0, 0, 65535];
        }

        ksort($entries);
        $mode === 'stream' ? $this->xrefStream($entries) : $this->xrefTable($entries);
        $this->revisions++;

        return $this;
    }

    public function appendRaw(string $bytes): self
    {
        $this->pdf .= $bytes;

        return $this;
    }

    public function pdf(): string
    {
        return $this->pdf;
    }

    /**
     * @param  array<int, array{0:int,1:int,2:int}>  $entries
     */
    private function xrefTable(array $entries): void
    {
        $offset = strlen($this->pdf);
        $this->pdf .= "xref\n";
        foreach ($entries as $oid => [$type, $field2, $field3]) {
            $this->pdf .= $oid." 1\n".sprintf('%010d %05d %s', $type === 1 ? $field2 : 0, $type === 1 ? 0 : $field3, $type === 1 ? 'n' : 'f')." \n";
        }

        $this->pdf .= 'trailer
<< /Size '.$this->size.' /Root '.$this->root.' 0 R'.$this->trailerEntries.($this->lastXref === null ? '' : ' /Prev '.$this->lastXref)." >>\n";
        $this->finish($offset);
    }

    /**
     * @param  array<int, array{0:int,1:int,2:int}>  $entries
     */
    private function xrefStream(array $entries): void
    {
        $offset = strlen($this->pdf);
        $oid = self::CONTAINER_BASE + 2 * $this->revisions + 1;
        $this->size = max($this->size, $oid + 1);
        $entries[$oid] = [1, $offset, 0];
        ksort($entries);

        $index = '';
        $data = '';
        foreach ($entries as $entryOid => [$type, $field2, $field3]) {
            $index .= $entryOid.' 1 ';
            $data .= chr($type).pack('N', $field2).pack('n', $field3);
        }

        $this->pdf .= $oid.' 0 obj
<< /Type /XRef /Size '.$this->size.' /Root '.$this->root.' 0 R /W [1 4 2] /Index ['.trim($index).']'
            .($this->lastXref === null ? '' : ' /Prev '.$this->lastXref).' /Length '.strlen($data)." >>\nstream\n".$data."\nendstream\nendobj\n";
        $this->finish($offset);
    }

    private function finish(int $xrefOffset): void
    {
        $this->pdf .= "startxref\n".$xrefOffset."\n%%EOF".$this->eol;
        $this->lastXref = $xrefOffset;
    }
}
