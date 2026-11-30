<?php

namespace Modules\AiAgentStudio\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\IntegerType;
use Illuminate\JsonSchema\Types\NumberType;
use Illuminate\JsonSchema\Types\StringType;
use Illuminate\JsonSchema\Types\Type;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuyển `output_schema_json` trong DB thành Laravel JsonSchema.
 * =====================================================================
 *
 * `DynamicStructuredStudioAgent::schema(JsonSchema $schema)` cần trả mảng
 * `array<string, \Illuminate\JsonSchema\Types\Type>`. Builder này hỗ trợ
 * cả 2 định dạng phổ biến:
 * 1. Dạng rút gọn: `['title' => ['type' => 'string', 'required' => true]]`
 * 2. Dạng JSON Schema chuẩn: `['type' => 'object', 'properties' => [...], 'required' => ['title']]`
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - build()     : chuyển mảng định nghĩa thành `array<string, Type>`.
 * - buildType() : đệ quy tạo `StringType`/`IntegerType`/`NumberType`/`BooleanType`/`ArrayType`/`ObjectType`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JsonSchema $schema, array<string, mixed> $definition.
 * - OUTPUT: array<string, Type> tương thích `HasStructuredOutput`.
 * =====================================================================
 */
class DynamicJsonSchemaBuilder
{
    /**
     * CHỨC NĂNG: Chuyển `output_schema_json` sang mảng property `Type`.
     * INPUT: JsonSchema $schema, array<string, mixed> $definition.
     * OUTPUT: array<string, Type>.
     */
    public static function build(JsonSchema $schema, array $definition): array
    {
        $requiredList = [];
        if (isset($definition['properties']) && is_array($definition['properties'])) {
            $properties = $definition['properties'];
            if (is_array($definition['required'] ?? null)) {
                $requiredList = array_values(array_filter($definition['required'], 'is_string'));
            }
        } else {
            $properties = $definition;
        }

        $fields = [];
        foreach ($properties as $name => $spec) {
            if (! is_string($name) || $name === '' || ! is_array($spec)) {
                continue;
            }

            $isRequired = (bool) ($spec['required'] ?? in_array($name, $requiredList, true));
            $fields[$name] = self::buildType($schema, $spec, $isRequired);
        }

        return $fields;
    }

    /**
     * CHỨC NĂNG: Đệ quy dựng 1 node `Illuminate\JsonSchema\Types\Type`.
     * INPUT: JsonSchema $schema, array<string, mixed> $spec, bool $isRequired.
     * OUTPUT: Type.
     */
    protected static function buildType(JsonSchema $schema, array $spec, bool $isRequired = false): Type
    {
        $rawType = $spec['type'] ?? 'string';
        $nullable = (bool) ($spec['nullable'] ?? false);

        if (is_array($rawType)) {
            $nonNull = array_values(array_filter($rawType, static fn ($t): bool => $t !== 'null'));
            if (in_array('null', $rawType, true)) {
                $nullable = true;
            }
            $rawType = $nonNull[0] ?? 'string';
        }

        $type = match (strtolower((string) $rawType)) {
            'integer', 'int' => $schema->integer(),
            'number', 'float', 'double' => $schema->number(),
            'boolean', 'bool' => $schema->boolean(),
            'array' => self::buildArrayType($schema, $spec),
            'object' => self::buildObjectType($schema, $spec),
            default => $schema->string(),
        };

        if (isset($spec['title']) && is_string($spec['title']) && $spec['title'] !== '') {
            $type->title($spec['title']);
        }

        if (isset($spec['description']) && is_string($spec['description']) && $spec['description'] !== '') {
            $type->description($spec['description']);
        }

        if (isset($spec['enum']) && is_array($spec['enum']) && $spec['enum'] !== []) {
            $type->enum($spec['enum']);
        }

        if ($type instanceof StringType) {
            if (isset($spec['minLength']) && is_numeric($spec['minLength'])) {
                $type->min((int) $spec['minLength']);
            }
            if (isset($spec['maxLength']) && is_numeric($spec['maxLength'])) {
                $type->max((int) $spec['maxLength']);
            }
            if (isset($spec['pattern']) && is_string($spec['pattern']) && $spec['pattern'] !== '') {
                $type->pattern($spec['pattern']);
            }
        }

        if ($type instanceof NumberType || $type instanceof IntegerType) {
            if (isset($spec['minimum']) && is_numeric($spec['minimum'])) {
                $type->min($spec['minimum'] + 0);
            }
            if (isset($spec['maximum']) && is_numeric($spec['maximum'])) {
                $type->max($spec['maximum'] + 0);
            }
        }

        if ($nullable) {
            $type->nullable();
        }

        if ($isRequired) {
            $type->required();
        }

        return $type;
    }

    /**
     * CHỨC NĂNG: Dựng `ArrayType` kèm schema phần tử `items`.
     * INPUT: JsonSchema $schema, array<string, mixed> $spec. OUTPUT: Type.
     */
    protected static function buildArrayType(JsonSchema $schema, array $spec): Type
    {
        $arr = $schema->array();

        if (isset($spec['items']) && is_array($spec['items'])) {
            $arr->items(self::buildType($schema, $spec['items']));
        }

        if (isset($spec['minItems']) && is_numeric($spec['minItems'])) {
            $arr->min((int) $spec['minItems']);
        }

        if (isset($spec['maxItems']) && is_numeric($spec['maxItems'])) {
            $arr->max((int) $spec['maxItems']);
        }

        return $arr;
    }

    /**
     * CHỨC NĂNG: Dựng `ObjectType` kèm danh sách `properties` lồng nhau.
     * INPUT: JsonSchema $schema, array<string, mixed> $spec. OUTPUT: Type.
     */
    protected static function buildObjectType(JsonSchema $schema, array $spec): Type
    {
        $props = self::build($schema, $spec);
        $obj = $schema->object($props);

        if (($spec['additionalProperties'] ?? null) === false) {
            $obj->withoutAdditionalProperties();
        }

        return $obj;
    }
}
