<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Revision;

enum ObjectChangeKind: string
{
    case Added = 'added';
    case Modified = 'modified';
    case Deleted = 'deleted';
}
