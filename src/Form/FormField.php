<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Form;

/**
 * A terminal form field (ISO 32000-1, 12.7.3) with its widgets and, for signature fields,
 * the /Lock dictionary and the signature dictionary it holds.
 */
final readonly class FormField
{
    /**
     * @param  int|null  $oid  null when the field dictionary is written inline in /Fields
     * @param  string|null  $fieldType  /FT without the slash, inherited from ancestors
     * @param  list<FieldWidget>  $widgets
     * @param  int|null  $valueOid  object referenced by /V, when /V is an indirect reference
     */
    public function __construct(
        public string $fullName,
        public ?int $oid,
        public ?string $fieldType,
        public int $flags,
        public array $widgets,
        public ?int $valueOid = null,
        public ?FieldLock $lock = null,
        public bool $hasSeedValue = false,
        public ?SignatureDictionary $signature = null,
    ) {}

    public function isSignatureField(): bool
    {
        return $this->fieldType === 'Sig';
    }

    public function isSigned(): bool
    {
        return $this->signature !== null;
    }

    public function isReadOnly(): bool
    {
        return ($this->flags & 1) === 1;
    }
}
