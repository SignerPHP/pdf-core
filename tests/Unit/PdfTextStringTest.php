<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SignerPHP\PdfCore\PdfValue\PDFValueHexString;
use SignerPHP\PdfCore\PdfValue\PDFValueSimple;
use SignerPHP\PdfCore\PdfValue\PDFValueString;
use SignerPHP\PdfCore\Utils\PdfTextString;

final class PdfTextStringTest extends TestCase
{
    public function test_unescapes_literal_strings(): void
    {
        self::assertSame("a\nb\rc\td\x08e\x0Cf(g)h\\i", PdfTextString::literalBytes('a\\nb\\rc\\td\\be\\ff\\(g\\)h\\\\i'));
        self::assertSame("A\x08\x007z", PdfTextString::literalBytes('\\101\\10\\0007z'), 'one to three octal digits');
        self::assertSame("\xFF", PdfTextString::literalBytes('\\777'), 'octal overflow keeps the low byte');
        self::assertSame('ab', PdfTextString::literalBytes("a\\\nb"), 'backslash-newline continues the line');
        self::assertSame('ab', PdfTextString::literalBytes("a\\\r\nb"));
        self::assertSame('ab', PdfTextString::literalBytes("a\\\rb"));
        self::assertSame("a\nb\nc", PdfTextString::literalBytes("a\r\nb\rc"), 'end-of-line markers read as a line feed');
        self::assertSame('q', PdfTextString::literalBytes('\\q'), 'unknown escapes drop the backslash');
        self::assertSame('end\\', PdfTextString::literalBytes('end\\'));
    }

    public function test_decodes_hexadecimal_strings(): void
    {
        self::assertSame("\x01\xAB", PdfTextString::hexBytes('01 ab'));
        self::assertSame("\xA0", PdfTextString::hexBytes('a'), 'an odd final digit is followed by 0');
        self::assertSame('', PdfTextString::hexBytes(''));
    }

    public function test_decodes_text_strings_to_utf8(): void
    {
        self::assertSame('Ação 😀', PdfTextString::decodeText("\xFE\xFF\x00A\x00\xE7\x00\xE3\x00o\x00 \xD8\x3D\xDE\x00"));
        self::assertSame("\u{FFFD}x", PdfTextString::decodeText("\xFE\xFF\xD8\x3D\x00x"), 'a lone surrogate becomes U+FFFD');
        self::assertSame('a', PdfTextString::decodeText("\xFE\xFF\x00a\x00"), 'a trailing odd byte is dropped');
        self::assertSame('ação', PdfTextString::decodeText("\xEF\xBB\xBFação"));
        self::assertSame('é€•˘', PdfTextString::decodeText("\xE9\xA0\x80\x18"), 'PDFDocEncoding');
    }

    public function test_reads_pdf_values(): void
    {
        self::assertSame('Maria (Silva)', PdfTextString::text(new PDFValueString('Maria \\(Silva\\)')));
        self::assertSame('é', PdfTextString::text(new PDFValueHexString('FEFF00E9')));
        self::assertSame("\xFE\xFF\x00\xE9", PdfTextString::bytes(new PDFValueHexString('FEFF00E9')));
        self::assertNull(PdfTextString::text(new PDFValueSimple(12)));
        self::assertNull(PdfTextString::bytes(null));
    }
}
