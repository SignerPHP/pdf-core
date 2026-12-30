<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SignerPHP\PdfCore\SignatureObject;

final class SignatureObjectTest extends TestCase
{
    public function test_optional_metadata_fields_are_not_set_when_empty(): void
    {
        $signature = new SignatureObject(10);
        $signature
            ->withLocation('')
            ->withContactInfo('')
            ->withName('')
            ->withReason('');

        self::assertNull($signature['Location']);
        self::assertNull($signature['ContactInfo']);
        self::assertNull($signature['Name']);
        self::assertNull($signature['Reason']);
    }

    public function test_to_pdf_entry_builds_byte_range_and_marker_offset(): void
    {
        $signature = new SignatureObject(11);
        $signature->withSizes(100, 200);
        $entry = $signature->toPdfEntry();

        self::assertStringContainsString('/ByteRange', $entry);
        self::assertGreaterThan(0, $signature->getSignatureMarkerOffset());
    }

    public function test_optional_metadata_fields_are_set_when_present(): void
    {
        $signature = new SignatureObject(12);
        $signature
            ->withLocation('BR')
            ->withContactInfo('contact@example.com');

        self::assertSame('(BR)', (string) $signature['Location']);
        self::assertSame('(contact@example.com)', (string) $signature['ContactInfo']);
    }

    public function test_byte_range_follows_a_smaller_reserved_contents(): void
    {
        $signature = (new SignatureObject(13))->withReservedContentsLength(16384);
        $signature->withSizes(100, 200);
        $entry = $signature->toPdfEntry();

        preg_match('/\/ByteRange\s*\[\s*0\s+(\d+)\s+(\d+)\s/', $entry, $range);

        self::assertSame(16384, $signature->getReservedContentsLength());
        // The second range starts right after "<" + 16384 hex characters + ">".
        self::assertSame((int) $range[1] + 16384 + 2, (int) $range[2]);
        self::assertStringContainsString('<'.str_repeat('0', 16384).'>', $entry);
    }

    public function test_default_reserved_contents_is_unchanged(): void
    {
        $signature = new SignatureObject(14);

        self::assertSame(SignatureObject::SIGNATURE_MAX_LENGTH, $signature->getReservedContentsLength());
    }

    #[DataProvider('invalidReservedContentsLengths')]
    public function test_invalid_reserved_contents_length_is_rejected(int $hexLength): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new SignatureObject(15))->withReservedContentsLength($hexLength);
    }

    /** @return array<string, array{int}> */
    public static function invalidReservedContentsLengths(): array
    {
        return [
            'negative' => [-2],
            'zero' => [0],
            'below the minimum' => [1],
            'odd' => [1001],
        ];
    }

    public function test_smallest_reserved_contents_length_is_accepted(): void
    {
        $signature = (new SignatureObject(16))->withReservedContentsLength(2);

        self::assertSame(2, $signature->getReservedContentsLength());
        self::assertSame('<00>', (string) $signature['Contents']);
    }
}
