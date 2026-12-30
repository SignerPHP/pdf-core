<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Form;

final readonly class FieldLock
{
    /**
     * @param  list<string>  $fields  fully qualified field names, each covering its descendants; ignored for FieldLockAction::All
     */
    public function __construct(
        public FieldLockAction $action,
        public array $fields = [],
    ) {}

    public function locks(string $fullName): bool
    {
        return match ($this->action) {
            FieldLockAction::All => true,
            FieldLockAction::Include => $this->names($fullName),
            FieldLockAction::Exclude => ! $this->names($fullName),
        };
    }

    private function names(string $fullName): bool
    {
        foreach ($this->fields as $field) {
            if ($fullName === $field || str_starts_with($fullName, $field.'.')) {
                return true;
            }
        }

        return false;
    }
}
