<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Form;

/**
 * The value of a signature field: a signature dictionary (/Type /Sig) or a document
 * timestamp dictionary (/Type /DocTimeStamp), ISO 32000-1 12.8.1 and ISO 32000-2 12.8.5.
 */
final readonly class SignatureDictionary
{
    /**
     * @param  int|null  $oid  null when the dictionary is written inline in the field
     * @param  array{0:int,1:int,2:int,3:int}|null  $byteRange  null when absent or not four non-negative integers
     * @param  string  $contents  the bytes of /Contents (the CMS or timestamp token, zero-padded)
     * @param  list<SignatureReference>  $references
     */
    public function __construct(
        public ?int $oid,
        public ?string $type,
        public ?string $filter,
        public ?string $subFilter,
        public ?array $byteRange,
        public string $contents,
        public array $references = [],
        public ?string $name = null,
        public ?string $reason = null,
        public ?string $location = null,
        public ?string $contactInfo = null,
        public ?string $signingTime = null,
    ) {}

    public function isDocumentTimestamp(): bool
    {
        return $this->type === 'DocTimeStamp' || $this->subFilter === 'ETSI.RFC3161';
    }

    /**
     * End of the signed span (ByteRange[2] + ByteRange[3]), null when it does not fit an integer.
     */
    public function signedSpanEnd(): ?int
    {
        if ($this->byteRange === null || $this->byteRange[3] > PHP_INT_MAX - $this->byteRange[2]) {
            return null;
        }

        return $this->byteRange[2] + $this->byteRange[3];
    }

    public function docMdpPermissions(): ?int
    {
        foreach ($this->references as $reference) {
            if ($reference->transformMethod === 'DocMDP') {
                return $reference->docMdpPermissions;
            }
        }

        return null;
    }

    public function fieldMdpLock(): ?FieldLock
    {
        foreach ($this->references as $reference) {
            if ($reference->transformMethod === 'FieldMDP') {
                return $reference->fieldMdpLock;
            }
        }

        return null;
    }
}
