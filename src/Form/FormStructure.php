<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Form;

/**
 * The interactive form of a document: its terminal fields and the document-level entries
 * that govern signatures.
 */
final readonly class FormStructure
{
    /**
     * @param  list<FormField>  $fields
     * @param  int|null  $docMdpSignatureOid  signature referenced by /Perms /DocMDP in the catalog
     * @param  list<string>  $warnings  structural problems skipped while reading (cycles, dangling references)
     * @param  bool  $encrypted  the trailer has /Encrypt: text strings are only meaningful when a decryptor was passed
     */
    public function __construct(
        public array $fields,
        public ?int $sigFlags = null,
        public ?int $docMdpSignatureOid = null,
        public array $warnings = [],
        public bool $encrypted = false,
    ) {}

    public function field(string $fullName): ?FormField
    {
        foreach ($this->fields as $field) {
            if ($field->fullName === $fullName) {
                return $field;
            }
        }

        return null;
    }

    /**
     * @return list<FormField>
     */
    public function signatureFields(): array
    {
        return array_values(array_filter($this->fields, static fn (FormField $field): bool => $field->isSignatureField()));
    }

    public function fieldHoldingSignature(int $signatureOid): ?FormField
    {
        foreach ($this->fields as $field) {
            if ($field->signature !== null && $field->signature->oid === $signatureOid) {
                return $field;
            }
        }

        return null;
    }
}
