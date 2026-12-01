<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Form;

final readonly class FieldLock
{
    /**
     * @param  list<string>  $fields  fully qualified field names; ignored for FieldLockAction::All
     */
    public function __construct(
        public FieldLockAction $action,
        public array $fields = [],
    ) {}

    public function locks(string $fullName): bool
    {
        return match ($this->action) {
            FieldLockAction::All => true,
            FieldLockAction::Include => in_array($fullName, $this->fields, true),
            FieldLockAction::Exclude => ! in_array($fullName, $this->fields, true),
        };
    }
}
