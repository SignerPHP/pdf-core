<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Revision;

use SignerPHP\PdfCore\PDFObject;

/**
 * One indirect object whose content differs between two revisions. $before and $after
 * are null when the object does not exist on that side, or when it exists but could not
 * be parsed ($unreadable).
 */
final readonly class ObjectChange
{
    public function __construct(
        public int $oid,
        public ObjectChangeKind $kind,
        public ?PDFObject $before,
        public ?PDFObject $after,
        public bool $unreadable = false,
    ) {}

    /**
     * The /Type name of the object (without the slash), taken from the newer side when present.
     */
    public function type(): ?string
    {
        return self::typeOf($this->after) ?? self::typeOf($this->before);
    }

    private static function typeOf(?PDFObject $object): ?string
    {
        if ($object === null || ! $object->hasDictionaryValue()) {
            return null;
        }

        $type = $object->getField('Type');

        return $type === null ? null : ltrim(trim((string) $type->val()), '/');
    }
}
