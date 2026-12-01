<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Utils;

use SignerPHP\PdfCore\PdfValue\PDFValue;
use SignerPHP\PdfCore\PdfValue\PDFValueHexString;
use SignerPHP\PdfCore\PdfValue\PDFValueString;

/**
 * Decodes PDF string objects: literal escapes and hexadecimal form (ISO 32000-1, 7.3.4),
 * and text strings in UTF-16BE, UTF-8 or PDFDocEncoding (7.9.2.2) to UTF-8.
 */
final class PdfTextString
{
    /** PDFDocEncoding code points that differ from ISO Latin-1 (ISO 32000-1, Annex D.2). */
    private const PDF_DOC_ENCODING = [
        0x18 => 0x02D8, 0x19 => 0x02C7, 0x1A => 0x02C6, 0x1B => 0x02D9,
        0x1C => 0x02DD, 0x1D => 0x02DB, 0x1E => 0x02DA, 0x1F => 0x02DC,
        0x80 => 0x2022, 0x81 => 0x2020, 0x82 => 0x2021, 0x83 => 0x2026,
        0x84 => 0x2014, 0x85 => 0x2013, 0x86 => 0x0192, 0x87 => 0x2044,
        0x88 => 0x2039, 0x89 => 0x203A, 0x8A => 0x2212, 0x8B => 0x2030,
        0x8C => 0x201E, 0x8D => 0x201C, 0x8E => 0x201D, 0x8F => 0x2018,
        0x90 => 0x2019, 0x91 => 0x201A, 0x92 => 0x2122, 0x93 => 0xFB01,
        0x94 => 0xFB02, 0x95 => 0x0141, 0x96 => 0x0152, 0x97 => 0x0160,
        0x98 => 0x0178, 0x99 => 0x017D, 0x9A => 0x0131, 0x9B => 0x0142,
        0x9C => 0x0153, 0x9D => 0x0161, 0x9E => 0x017E, 0xA0 => 0x20AC,
    ];

    /**
     * The raw bytes of a string object, or null when $value is not a string.
     */
    public static function bytes(?PDFValue $value): ?string
    {
        if ($value instanceof PDFValueHexString) {
            return self::hexBytes((string) $value->val());
        }

        if ($value instanceof PDFValueString) {
            return self::literalBytes((string) $value->val());
        }

        return null;
    }

    /**
     * A text string decoded to UTF-8, or null when $value is not a string.
     */
    public static function text(?PDFValue $value): ?string
    {
        $bytes = self::bytes($value);

        return $bytes === null ? null : self::decodeText($bytes);
    }

    public static function hexBytes(string $hex): string
    {
        $digits = preg_replace('/[^0-9A-Fa-f]/', '', $hex) ?? '';
        if (strlen($digits) % 2 === 1) {
            $digits .= '0';
        }

        return (string) hex2bin($digits);
    }

    public static function literalBytes(string $literal): string
    {
        $bytes = '';
        $length = strlen($literal);
        for ($i = 0; $i < $length; $i++) {
            $char = $literal[$i];
            if ($char === "\r") {
                $bytes .= "\n";
                if (($literal[$i + 1] ?? '') === "\n") {
                    $i++;
                }

                continue;
            }

            if ($char !== '\\' || $i + 1 >= $length) {
                $bytes .= $char;

                continue;
            }

            $next = $literal[++$i];
            if ($next >= '0' && $next <= '7') {
                $octal = $next;
                while (strlen($octal) < 3 && $i + 1 < $length && $literal[$i + 1] >= '0' && $literal[$i + 1] <= '7') {
                    $octal .= $literal[++$i];
                }
                $bytes .= chr(octdec($octal) & 0xFF);

                continue;
            }

            $bytes .= match ($next) {
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                'b' => "\x08",
                'f' => "\f",
                "\n" => '',
                "\r" => self::skipLineFeed($literal, $i),
                default => $next,
            };
        }

        return $bytes;
    }

    public static function decodeText(string $bytes): string
    {
        if (str_starts_with($bytes, "\xFE\xFF")) {
            return self::utf16BigEndianToUtf8(substr($bytes, 2));
        }

        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            return substr($bytes, 3);
        }

        $text = '';
        $length = strlen($bytes);
        for ($i = 0; $i < $length; $i++) {
            $byte = ord($bytes[$i]);
            $text .= self::utf8(self::PDF_DOC_ENCODING[$byte] ?? $byte);
        }

        return $text;
    }

    private static function skipLineFeed(string $literal, int &$i): string
    {
        if (($literal[$i + 1] ?? '') === "\n") {
            $i++;
        }

        return '';
    }

    private static function utf16BigEndianToUtf8(string $bytes): string
    {
        $text = '';
        $length = strlen($bytes) - (strlen($bytes) % 2);
        for ($i = 0; $i < $length; $i += 2) {
            $unit = (ord($bytes[$i]) << 8) | ord($bytes[$i + 1]);
            if ($unit >= 0xD800 && $unit <= 0xDBFF && $i + 3 < $length) {
                $low = (ord($bytes[$i + 2]) << 8) | ord($bytes[$i + 3]);
                if ($low >= 0xDC00 && $low <= 0xDFFF) {
                    $text .= self::utf8(0x10000 + (($unit - 0xD800) << 10) + ($low - 0xDC00));
                    $i += 2;

                    continue;
                }
            }

            $text .= self::utf8(($unit >= 0xD800 && $unit <= 0xDFFF) ? 0xFFFD : $unit);
        }

        return $text;
    }

    private static function utf8(int $codePoint): string
    {
        return match (true) {
            $codePoint < 0x80 => chr($codePoint),
            $codePoint < 0x800 => chr(0xC0 | ($codePoint >> 6)).chr(0x80 | ($codePoint & 0x3F)),
            $codePoint < 0x10000 => chr(0xE0 | ($codePoint >> 12)).chr(0x80 | (($codePoint >> 6) & 0x3F)).chr(0x80 | ($codePoint & 0x3F)),
            default => chr(0xF0 | ($codePoint >> 18)).chr(0x80 | (($codePoint >> 12) & 0x3F)).chr(0x80 | (($codePoint >> 6) & 0x3F)).chr(0x80 | ($codePoint & 0x3F)),
        };
    }
}
