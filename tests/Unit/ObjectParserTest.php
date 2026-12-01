<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Tests\Unit;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SignerPHP\PdfCore\Exception\PdfCoreParsingException;
use SignerPHP\PdfCore\ObjectParser;
use SignerPHP\PdfCore\PdfValue\PDFValueHexString;
use SignerPHP\PdfCore\PdfValue\PDFValueList;
use SignerPHP\PdfCore\PdfValue\PDFValueObject;
use SignerPHP\PdfCore\PdfValue\PDFValueString;
use SignerPHP\PdfCore\PdfValue\PDFValueType;

final class ObjectParserTest extends TestCase
{
    public function test_parser_builds_pdf_value_object_tree(): void
    {
        $parser = new ObjectParser;

        $parsed = $parser->parseString('<< /Type /Sig /Name (John) /Flags [1 2 3] /Data <4142> >>');

        self::assertInstanceOf(PDFValueObject::class, $parsed);
        self::assertInstanceOf(PDFValueType::class, $parsed['Type']);
        self::assertInstanceOf(PDFValueString::class, $parsed['Name']);
        self::assertInstanceOf(PDFValueList::class, $parsed['Flags']);
        self::assertInstanceOf(PDFValueHexString::class, $parsed['Data']);
        self::assertSame('Sig', $parsed['Type']->val());
        self::assertSame('John', $parsed['Name']->val());
    }

    public function test_parser_keeps_nested_parentheses_and_escaped_backslashes_in_literal_strings(): void
    {
        $parser = new ObjectParser;

        $parsed = $parser->parseString('<< /T (a(b)c) /Path (C:\\\\dir\\\\) /Esc (x\\)y) /Next 1 >>');

        self::assertInstanceOf(PDFValueObject::class, $parsed);
        self::assertSame('a(b)c', $parsed['T']->val());
        self::assertSame('C:\\\\dir\\\\', $parsed['Path']->val());
        self::assertSame('x\\)y', $parsed['Esc']->val());
        self::assertSame('1', $parsed['Next']->val());

        self::assertSame('(a(b)c)', (string) $parsed['T']);
        self::assertSame('(C:\\\\dir\\\\)', (string) $parsed['Path']);
        self::assertSame('(x\\)y)', (string) $parsed['Esc']);
    }

    public function test_parser_round_trips_dictionary_with_nested_literal_strings(): void
    {
        $parser = new ObjectParser;

        $first = $parser->parseString('<< /Title (Contrato (v2)) /Subject (a\\\\) /Kids [(x(y)) (z\\))] >>');
        $second = $parser->parseString((string) $first);

        self::assertSame((string) $first, (string) $second);
        self::assertSame('Contrato (v2)', $second['Title']->val());
        self::assertSame('a\\\\', $second['Subject']->val());
        self::assertStringContainsString('(x(y))', (string) $second['Kids']);
        self::assertStringContainsString('(z\\))', (string) $second['Kids']);
    }

    #[DataProvider('duplicateDictionaryKeyProvider')]
    public function test_parser_rejects_duplicate_dictionary_keys(string $dictionary): void
    {
        $this->expectException(PdfCoreParsingException::class);
        $this->expectExceptionMessage('Duplicate PDF dictionary key');

        (new ObjectParser)->parseString($dictionary);
    }

    /** @return array<string, array{string}> */
    public static function duplicateDictionaryKeyProvider(): array
    {
        return [
            'conflicting permissions ascending' => ['<< /P 1 /P 3 >>'],
            'conflicting permissions descending' => ['<< /P 3 /P 1 >>'],
            'repeated signature references' => ['<< /Reference [1] /Reference [2] >>'],
            'duplicates in nested dictionary' => ['<< /TransformParams << /P 1 /P 3 >> >>'],
            'duplicate with identical value' => ['<< /Type /Sig /Type /Sig >>'],
        ];
    }

    public function test_parser_preserves_unique_dictionary_keys(): void
    {
        $parsed = (new ObjectParser)->parseString('<< /Type /Sig /Reference [1] /TransformParams << /P 2 >> >>');

        self::assertInstanceOf(PDFValueObject::class, $parsed);
        self::assertSame('Sig', $parsed['Type']->val());
        self::assertInstanceOf(PDFValueObject::class, $parsed['TransformParams']);
    }

    public function test_parser_throws_on_empty_input(): void
    {
        $parser = new ObjectParser;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Empty or invalid object content');

        $parser->parseString('');
    }

    public function test_parser_throws_on_unexpected_end_of_list(): void
    {
        $parser = new ObjectParser;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Unexpected end of list definition');

        $parser->parseString('[1 2 3');
    }

    public function test_parser_parses_simple_sequence_as_single_value(): void
    {
        $parser = new ObjectParser;
        $parsed = $parser->parseString('10 0 R');

        self::assertNotNull($parsed);
        self::assertSame('10 0 R', (string) $parsed);
    }

    public function test_parser_returns_null_for_endobj_and_stream_keyword_boundaries(): void
    {
        $parser = new ObjectParser;

        self::assertNull($parser->parseString('endobj'));
        self::assertNull($parser->parseString('stream'));
    }

    public function test_parser_throws_for_invalid_keyword_token(): void
    {
        $parser = new ObjectParser;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid keyword');

        $parser->parseString('obj');
    }

    public function test_parser_throws_for_invalid_dict_value_after_field(): void
    {
        $parser = new ObjectParser;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid null object value for field Type');

        $parser->parseString('<< /Type stream >>');
    }

    public function test_parser_throws_for_invalid_token_inside_dictionary(): void
    {
        $parser = new ObjectParser;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid token:');

        $parser->parseString('<< 1 >>');
    }

    public function test_parser_throws_for_invalid_keyword_inside_list(): void
    {
        $parser = new ObjectParser;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid list definition');

        $parser->parseString('[obj]');
    }

    public function test_parser_recovers_from_unclosed_array_when_dict_end_is_encountered(): void
    {
        // Simulates poppler-937-0-fuzzed.pdf: a list that never closes with `]`
        // and the outer dict's `>>` is encountered inside it.
        $parser = new ObjectParser;

        $parsed = $parser->parseString('<< /Type /Pages /MediaBox [0 0 612 792 /Count 1 >>');

        self::assertInstanceOf(PDFValueObject::class, $parsed);
        self::assertSame('Pages', $parsed['Type']->val());
        self::assertNotNull($parsed['MediaBox']);
    }

    public function test_parser_throws_when_only_comment_is_present(): void
    {
        $parser = new ObjectParser;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Unexpected end while parsing value');

        $parser->parseString("% comment\n");
    }

    public function test_parser_throws_on_unexpected_end_of_object_definition(): void
    {
        $parser = new ObjectParser;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Unexpected end of object definition');

        $parser->parseString('<< /Type /Catalog');
    }

    public function test_private_parse_object_and_list_guards_and_default_token_path(): void
    {
        $parser = new ObjectParser;
        $this->setParserTokenState($parser, 'x', ObjectParser::T_SIMPLE);

        $parseObject = new \ReflectionMethod($parser, 'parseObject');
        $parseObject->setAccessible(true);
        try {
            $parseObject->invoke($parser);
            self::fail('Expected exception not thrown for parseObject guard.');
        } catch (\ReflectionException|\Throwable $e) {
            self::assertStringContainsString('Invalid object definition', $e->getMessage());
        }

        $parseList = new \ReflectionMethod($parser, 'parseList');
        $parseList->setAccessible(true);
        try {
            $parseList->invoke($parser);
            self::fail('Expected exception not thrown for parseList guard.');
        } catch (\ReflectionException|\Throwable $e) {
            self::assertStringContainsString('Invalid list definition', $e->getMessage());
        }

        $this->setParserTokenState($parser, 'x', 999);
        $parseValue = new \ReflectionMethod($parser, 'parseValue');
        $parseValue->setAccessible(true);
        try {
            $parseValue->invoke($parser);
            self::fail('Expected exception not thrown for parseValue default token.');
        } catch (\ReflectionException|\Throwable $e) {
            self::assertStringContainsString('Invalid token:', $e->getMessage());
        }
    }

    private function setParserTokenState(ObjectParser $parser, string|false $value, int|false $type): void
    {
        $valueProp = new \ReflectionProperty($parser, 'currentTokenValue');
        $valueProp->setAccessible(true);
        $valueProp->setValue($parser, $value);

        $typeProp = new \ReflectionProperty($parser, 'currentTokenType');
        $typeProp->setAccessible(true);
        $typeProp->setValue($parser, $type);
    }
}
