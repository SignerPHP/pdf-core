<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Form;

/**
 * Which form fields a /Lock dictionary or a FieldMDP transform locks (ISO 32000-1, 12.7.4.5 and 12.8.2.4).
 */
enum FieldLockAction: string
{
    case All = 'All';
    case Include = 'Include';
    case Exclude = 'Exclude';
}
