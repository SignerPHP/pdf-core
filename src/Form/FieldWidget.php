<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Form;

final readonly class FieldWidget
{
    /**
     * @param  int|null  $pageIndex  0-based page index, null when the widget is on no page
     * @param  array{0:float,1:float,2:float,3:float}|null  $rect
     */
    public function __construct(
        public int $oid,
        public ?int $pageIndex,
        public ?array $rect,
    ) {}

    /**
     * A signature with a zero-area widget, or none on a page, is invisible.
     */
    public function isVisible(): bool
    {
        if ($this->pageIndex === null || $this->rect === null) {
            return false;
        }

        return abs($this->rect[2] - $this->rect[0]) > 0.0 && abs($this->rect[3] - $this->rect[1]) > 0.0;
    }
}
