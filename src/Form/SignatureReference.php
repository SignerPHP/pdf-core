<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Form;

/**
 * A signature reference dictionary (ISO 32000-1, 12.8.1, table 253): the transform a
 * signature declares, with the parameters that matter for modification detection.
 */
final readonly class SignatureReference
{
    /**
     * @param  string|null  $transformMethod  DocMDP, FieldMDP, UR3 or Identity, without the slash
     * @param  int|null  $docMdpPermissions  /P of a DocMDP transform (1, 2 or 3; 2 when absent)
     * @param  FieldLock|null  $fieldMdpLock  /Action and /Fields of a FieldMDP transform
     */
    public function __construct(
        public ?string $transformMethod,
        public ?int $docMdpPermissions = null,
        public ?FieldLock $fieldMdpLock = null,
        public ?int $dataOid = null,
    ) {}
}
