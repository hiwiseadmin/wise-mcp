<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\protocol\ToolParameterHeader;

/**
 * `x-mcp-header` 参数镜像测试（B1-29）
 *
 * 编码断言逐条对齐规范示例表。
 */
class ToolParameterHeaderTest extends TestCase
{
    public function testEncodeMatchesSpecExamples(): void
    {
        $this->assertSame('us-west1', ToolParameterHeader::encode('us-west1'));
        $this->assertSame('=?base64?SGVsbG8sIOS4lueVjA==?=', ToolParameterHeader::encode('Hello, 世界'));
        $this->assertSame('=?base64?IHBhZGRlZCA=?=', ToolParameterHeader::encode(' padded '));
        $this->assertSame('=?base64?bGluZTEKbGluZTI=?=', ToolParameterHeader::encode("line1\nline2"));
        $this->assertSame('=?base64?PT9iYXNlNjQ/bGl0ZXJhbD89?=', ToolParameterHeader::encode('=?base64?literal?='));
    }

    public function testEncodePrimitives(): void
    {
        $this->assertSame('true', ToolParameterHeader::encode(true));
        $this->assertSame('false', ToolParameterHeader::encode(false));
        $this->assertSame('42', ToolParameterHeader::encode(42));
        $this->assertSame('-7', ToolParameterHeader::encode(-7));
        $this->assertSame('', ToolParameterHeader::encode(''));
    }

    public function testNeedsBase64Rules(): void
    {
        $this->assertFalse(ToolParameterHeader::needsBase64('us-west1'));
        $this->assertFalse(ToolParameterHeader::needsBase64(''));
        $this->assertTrue(ToolParameterHeader::needsBase64('世界'));
        $this->assertTrue(ToolParameterHeader::needsBase64(' padded'));
        $this->assertTrue(ToolParameterHeader::needsBase64("a\nb"));
        $this->assertTrue(ToolParameterHeader::needsBase64('=?base64?x?='));
    }

    public function testHeaderNameSyntax(): void
    {
        $this->assertTrue(ToolParameterHeader::isValidHeaderName('Region'));
        $this->assertTrue(ToolParameterHeader::isValidHeaderName('x-region_1'));
        $this->assertFalse(ToolParameterHeader::isValidHeaderName(''));
        $this->assertFalse(ToolParameterHeader::isValidHeaderName('Bad Name'));
        $this->assertFalse(ToolParameterHeader::isValidHeaderName("Bad\nName"));
        $this->assertFalse(ToolParameterHeader::isValidHeaderName('Bad:Name'));
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(array $properties): array
    {
        return ['type' => 'object', 'properties' => $properties];
    }

    public function testCollectMirrorsPlainAsciiParameter(): void
    {
        $schema = $this->schema([
            'region' => ['type' => 'string', ToolParameterHeader::SCHEMA_KEY => 'Region'],
            'query'  => ['type' => 'string'],
        ]);

        $this->assertTrue(ToolParameterHeader::isValidSchema($schema));
        $this->assertSame(
            ['Mcp-Param-Region' => 'us-west1'],
            ToolParameterHeader::collect($schema, ['region' => 'us-west1', 'query' => 'SELECT 1'])
        );
    }

    public function testCollectOmitsMissingAndNullValues(): void
    {
        $schema = $this->schema(['region' => ['type' => 'string', ToolParameterHeader::SCHEMA_KEY => 'Region']]);

        $this->assertSame([], ToolParameterHeader::collect($schema, []));
        $this->assertSame([], ToolParameterHeader::collect($schema, ['region' => null]));
    }

    public function testCollectSupportsNestedPropertyPath(): void
    {
        $schema = $this->schema([
            'filter' => [
                'type'       => 'object',
                'properties' => ['region' => ['type' => 'string', ToolParameterHeader::SCHEMA_KEY => 'Region']],
            ],
        ]);

        $this->assertSame(
            ['Mcp-Param-Region' => 'eu-west1'],
            ToolParameterHeader::collect($schema, ['filter' => ['region' => 'eu-west1']])
        );

        $this->assertSame([], ToolParameterHeader::collect($schema, ['filter' => []]));
    }

    public function testCollectSkipsOutOfRangeInteger(): void
    {
        $schema = $this->schema(['limit' => ['type' => 'integer', ToolParameterHeader::SCHEMA_KEY => 'Limit']]);

        $this->assertSame(['Mcp-Param-Limit' => '9007199254740991'], ToolParameterHeader::collect($schema, ['limit' => 9007199254740991]));
        $this->assertSame([], ToolParameterHeader::collect($schema, ['limit' => 9007199254740992]));
    }

    public function testNumberTypeIsInvalid(): void
    {
        $this->assertFalse(ToolParameterHeader::isValidSchema(
            $this->schema(['ratio' => ['type' => 'number', ToolParameterHeader::SCHEMA_KEY => 'Ratio']])
        ));
    }

    public function testCompositeTypesAreInvalid(): void
    {
        $this->assertFalse(ToolParameterHeader::isValidSchema(
            $this->schema(['tags' => ['type' => 'array', ToolParameterHeader::SCHEMA_KEY => 'Tags']])
        ));
        $this->assertFalse(ToolParameterHeader::isValidSchema(
            $this->schema(['meta' => ['type' => 'object', ToolParameterHeader::SCHEMA_KEY => 'Meta']])
        ));
    }

    public function testDuplicateHeaderNamesAreInvalidCaseInsensitively(): void
    {
        $this->assertFalse(ToolParameterHeader::isValidSchema($this->schema([
            'a' => ['type' => 'string', ToolParameterHeader::SCHEMA_KEY => 'Region'],
            'b' => ['type' => 'string', ToolParameterHeader::SCHEMA_KEY => 'region'],
        ])));
    }

    public function testAnnotationOutsidePropertiesIsInvalid(): void
    {
        $this->assertFalse(ToolParameterHeader::isValidSchema([
            'type'  => 'object',
            'properties' => [
                'rows' => ['type' => 'array', 'items' => ['type' => 'string', ToolParameterHeader::SCHEMA_KEY => 'Row']],
            ],
        ]));

        $this->assertFalse(ToolParameterHeader::isValidSchema([
            'type'  => 'object',
            'properties' => [
                'value' => ['oneOf' => [['type' => 'string', ToolParameterHeader::SCHEMA_KEY => 'Value']]],
            ],
        ]));
    }

    public function testEmptyHeaderNameIsInvalid(): void
    {
        $this->assertFalse(ToolParameterHeader::isValidSchema(
            $this->schema(['a' => ['type' => 'string', ToolParameterHeader::SCHEMA_KEY => '']])
        ));
    }

    public function testFilterValidToolsExcludesInvalidDefinitions(): void
    {
        $tools = [
            ['name' => 'ok', 'inputSchema' => $this->schema(['a' => ['type' => 'string']])],
            ['name' => 'bad', 'inputSchema' => $this->schema(['a' => ['type' => 'number', ToolParameterHeader::SCHEMA_KEY => 'A']])],
            ['name' => 'also_ok', 'inputSchema' => $this->schema(['a' => ['type' => 'boolean', ToolParameterHeader::SCHEMA_KEY => 'Flag']])],
        ];

        $filtered = ToolParameterHeader::filterValidTools($tools);

        $this->assertSame(['ok', 'also_ok'], array_column($filtered['tools'], 'name'));
        $this->assertSame(['bad'], $filtered['excluded']);
    }

    public function testSchemaWithoutAnnotationsIsValidAndYieldsNoHeaders(): void
    {
        $schema = $this->schema(['a' => ['type' => 'string']]);

        $this->assertTrue(ToolParameterHeader::isValidSchema($schema));
        $this->assertSame([], ToolParameterHeader::collect($schema, ['a' => 'x']));
    }
}
