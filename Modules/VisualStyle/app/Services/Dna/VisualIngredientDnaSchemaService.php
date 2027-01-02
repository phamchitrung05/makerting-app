<?php

namespace Modules\VisualStyle\Services\Dna;

use InvalidArgumentException;
use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đọc danh mục DNA riêng theo từng ngăn chất liệu
 * (`config('visualstyle.ingredient_dna.<ngăn>')`), dựng JSON Schema
 * strict cho ngăn dùng AI và chuẩn hóa cả dữ liệu đo trực tiếp.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - supports(): kiểm tra ngăn chất liệu có danh mục `fields` khác rỗng không.
 * - requiresReanalysis(): kiểm tra kết quả giải mã của ngăn cũ có cần giải mã lại cho ngăn hiện tại không.
 * - catalog(): trả toàn bộ mảng config của ngăn chất liệu (rỗng nếu chưa có).
 * - fields(): trả mảng định nghĩa trường của ngăn chất liệu.
 * - schema(): dựng JSON Schema strict (additionalProperties=false) cho ngăn.
 * - normalize(): làm sạch dữ liệu đo hoặc kết quả AI, giữ giới hạn text theo từng trường, không ném lỗi.
 * - isMeasured(): nhận biết ngăn đo trực tiếp.
 * - cleanColors(): lọc danh sách mã hoặc vai trò theo danh mục.
 * - buildFieldSchema(), normalizeFieldValue(), cleanEnumList(), objectSchema(),
 *   cleanString(), cleanStringList(), cleanConfidence(), cleanContentExclusions(): hàm trợ giúp nội bộ.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mã ngăn và dữ liệu thô.
 * - OUTPUT: Danh mục, schema AI hoặc DNA chuẩn hóa.
 * =====================================================================
 */
class VisualIngredientDnaSchemaService
{
    private const DEFAULT_SCHEMA_VERSION = '1.0';
    private const DEFAULT_MAX_LIST_ITEMS = 12;
    private const MAX_TEXT_CHARS = 300;
    private const MAX_SUMMARY_CHARS = 500;
    private const MAX_TAG_SUGGESTIONS = 5;
    private const MAX_EXCLUSION_ITEMS = 10;
    private const MAX_SAMPLE_TEXT_ITEMS = 20;

    /**
     * CHỨC NĂNG: Kiểm tra ngăn chất liệu có danh mục `fields` khác rỗng hay không.
     */
    public function supports(?string $category): bool
    {
        return $category !== null && $category !== '' && $this->fields($category) !== [];
    }

    /** CHỨC NĂNG: Nhận biết ngăn đo trực tiếp. INPUT: Mã ngăn. OUTPUT: Đúng nếu cấu hình chọn measured. */
    public function isMeasured(?string $category): bool
    {
        return ($this->catalog($category ?? '')['analysis_mode'] ?? null) === 'measured';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra kết quả giải mã của ngăn cũ có cần giải mã lại
     *            cho ngăn hiện tại hay không.
     * =====================================================================
     * INPUT : ?string $analyzedCategory — ngăn lúc giải mã (null với dữ liệu cũ);
     *         string $currentCategory — ngăn hiện tại của chất liệu.
     * OUTPUT: bool (`true` khi khác ngăn và ít nhất một ngăn có danh mục riêng).
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function requiresReanalysis(?string $analyzedCategory, string $currentCategory): bool
    {
        if ($analyzedCategory === null || $analyzedCategory === '' || $analyzedCategory === $currentCategory) {
            return false;
        }

        return $this->supports($analyzedCategory) || $this->supports($currentCategory);
    }

    /**
     * CHỨC NĂNG: Lấy toàn bộ mảng cấu hình danh mục DNA của một ngăn; [] nếu không có.
     *
     * @return array<string, mixed>
     */
    public function catalog(string $category): array
    {
        $all = config('visualstyle.ingredient_dna', []);
        if (! is_array($all) || $category === '' || ! isset($all[$category]) || ! is_array($all[$category])) {
            return [];
        }

        return $all[$category];
    }

    /**
     * CHỨC NĂNG: Lấy mảng định nghĩa các trường (`fields`) của một ngăn; [] nếu không có.
     *
     * @return array<string, array<string, mixed>>
     */
    public function fields(string $category): array
    {
        $fields = $this->catalog($category)['fields'] ?? [];

        return is_array($fields) ? $fields : [];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng JSON Schema strict gửi cho AI phân tích ảnh theo ngăn.
     * =====================================================================
     * INPUT : string $category — mã ngăn chất liệu đã có danh mục.
     * OUTPUT: array<string, mixed> — JSON Schema strict với mọi khóa trong `required`.
     * SIDE EFFECT: Không.
     * EXCEPTION/TRANSACTION: Ném InvalidArgumentException khi ngăn đo trực tiếp hoặc chưa có danh mục.
     * =====================================================================
     */
    public function schema(string $category): array
    {
        if ($this->isMeasured($category)) {
            throw new InvalidArgumentException("Ngăn '{$category}' được đo trực tiếp, không có schema gửi AI.");
        }

        if (! $this->supports($category)) {
            throw new InvalidArgumentException("Ngăn chất liệu '{$category}' chưa có danh mục DNA riêng.");
        }

        $fieldProps = [];
        foreach ($this->fields($category) as $name => $meta) {
            if (is_array($meta)) {
                $fieldProps[(string) $name] = $this->buildFieldSchema($meta);
            }
        }

        return $this->objectSchema([
            'fields'            => $this->objectSchema($fieldProps),
            'style_summary'     => ['type' => 'string'],
            'style_constraints' => ['type' => 'string'],
            'tag_suggestions'   => [
                'type'        => 'array',
                'items'       => ['type' => 'string'],
                'description' => 'Tối đa 5 thẻ tiếng Việt tự đặt theo những gì nhìn thấy; không đoán ngành hàng.',
            ],
            'confidence'         => ['type' => 'number'],
            'content_exclusions' => $this->objectSchema([
                'brand_names'           => ['type' => 'array', 'items' => ['type' => 'string']],
                'product_names'         => ['type' => 'array', 'items' => ['type' => 'string']],
                'contact_info'          => ['type' => 'array', 'items' => ['type' => 'string']],
                'characters_or_mascots' => ['type' => 'array', 'items' => ['type' => 'string']],
                'sample_text'           => ['type' => 'array', 'items' => ['type' => 'string']],
            ]),
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa dữ liệu DNA đo trực tiếp hoặc do AI trả về.
     * =====================================================================
     * INPUT : string $category — mã ngăn; array<string, mixed> $raw — dữ liệu thô.
     * OUTPUT: array<string, mixed> — mảng chuẩn gồm đủ 8 khóa quy định; không ném lỗi.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function normalize(string $category, array $raw): array
    {
        $catalog = $this->catalog($category);
        $rawVersion = $catalog['schema_version'] ?? null;
        $schemaVersion = is_string($rawVersion) && $rawVersion !== '' ? $rawVersion : self::DEFAULT_SCHEMA_VERSION;

        $rawFields = is_array($raw['fields'] ?? null) ? $raw['fields'] : [];
        $normalizedFields = [];

        foreach ($this->fields($category) as $fieldName => $meta) {
            if (! is_array($meta) || ! array_key_exists($fieldName, $rawFields) || $rawFields[$fieldName] === null) {
                continue;
            }
            $normalized = $this->normalizeFieldValue($meta, $rawFields[$fieldName]);
            if ($normalized !== null) {
                $normalizedFields[$fieldName] = $normalized;
            }
        }

        return [
            'schema_version'     => $schemaVersion,
            'category'           => $category,
            'fields'             => $normalizedFields,
            'style_summary'      => $this->cleanString($raw['style_summary'] ?? null, self::MAX_SUMMARY_CHARS),
            'style_constraints'  => $this->cleanString($raw['style_constraints'] ?? null, self::MAX_SUMMARY_CHARS),
            'tag_suggestions'    => $this->cleanStringList($raw['tag_suggestions'] ?? [], self::MAX_TAG_SUGGESTIONS),
            'confidence'         => $this->cleanConfidence($raw['confidence'] ?? null),
            'content_exclusions' => $this->cleanContentExclusions($raw['content_exclusions'] ?? null),
        ];
    }

    /** CHỨC NĂNG: Dựng JSON Schema cho một trường dựa theo `type`, `values`, `hint`. */
    private function buildFieldSchema(array $meta): array
    {
        $type = (string) ($meta['type'] ?? 'text');
        $values = array_values(array_unique(array_filter(
            (array) ($meta['values'] ?? []),
            static fn (mixed $v): bool => is_string($v) && $v !== '',
        )));

        $fieldSchema = match ($type) {
            'enum'        => ['type' => ['string', 'null'], 'enum' => [...$values, null]],
            'enum_list'   => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'enum' => $values]],
            'string_list' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
            'boolean'     => ['type' => ['boolean', 'null']],
            default       => ['type' => ['string', 'null']],
        };

        $hint = trim((string) ($meta['hint'] ?? ''));
        if ($hint !== '') {
            $fieldSchema['description'] = $hint;
        }

        return $fieldSchema;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa theo kiểu và max_chars riêng; text mặc định tối đa 300 ký tự.
     * INPUT: Metadata trường và giá trị thô. OUTPUT: Giá trị chuẩn hoặc null khi không hợp lệ.
     */
    private function normalizeFieldValue(array $meta, mixed $value): mixed
    {
        $type = (string) ($meta['type'] ?? 'text');
        $allowed = array_values(array_filter(
            (array) ($meta['values'] ?? []),
            static fn (mixed $v): bool => is_string($v) && $v !== '',
        ));
        $maxItems = is_int($meta['max_items'] ?? null) && $meta['max_items'] > 0
            ? $meta['max_items']
            : self::DEFAULT_MAX_LIST_ITEMS;
        $maxChars = (is_int($meta['max_chars'] ?? null) && $meta['max_chars'] > 0)
            ? $meta['max_chars']
            : self::MAX_TEXT_CHARS;

        return match ($type) {
            'hex_list'    => $this->cleanColors($value, $maxItems),
            'color_roles' => $this->cleanColors($value, 8, $meta['roles'] ?? []),
            'enum'        => is_string($value) && in_array($value, $allowed, true) ? $value : null,
            'enum_list'   => $this->cleanEnumList($value, $allowed, $maxItems),
            'string_list' => ($list = $this->cleanStringList($value, $maxItems)) === [] ? null : $list,
            'text'        => ($text = $this->cleanString($value, $maxChars)) === '' ? null : $text,
            'boolean'     => is_bool($value) ? $value : null,
            default       => null,
        };
    }

    /** CHỨC NĂNG: Lọc mã hoặc vai trò. INPUT: Dữ liệu thô, giới hạn và vai trò cho phép. OUTPUT: Danh sách chuẩn hoặc null. */
    private function cleanColors(mixed $items, int $limit, ?array $roles = null): ?array
    {
        $metrics = new VisualColorMetrics();
        $out = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if ($roles !== null && ! is_array($item)) {
                continue;
            }
            $hex = $metrics->normalizeHex($roles === null ? $item : ($item['hex'] ?? null));
            if ($hex === null) {
                continue;
            }
            if ($roles === null) {
                $out[$hex] = $hex;
            } else {
                $role = $item['role'] ?? null;
                $ratio = $item['ratio'] ?? null;
                $item += ['locked' => false, 'allow_override' => true];
                if (! in_array($role, $roles, true)
                    || ($ratio !== null && (! is_numeric($ratio) || ! is_finite((float) $ratio) || $ratio < 0 || $ratio > 1))
                    || ! is_bool($item['locked']) || ! is_bool($item['allow_override'])) {
                    continue;
                }
                $out[] = [
                    'role' => $role, 'hex' => $hex, 'ratio' => $ratio === null ? null : (float) $ratio,
                    'locked' => $item['locked'], 'allow_override' => $item['allow_override'],
                ];
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out === [] ? null : array_values($out);
    }

    /** CHỨC NĂNG: Lọc danh sách enum hợp lệ, bỏ trùng và cắt theo giới hạn; rỗng trả null. */
    private function cleanEnumList(mixed $items, array $allowed, int $limit): ?array
    {
        if (! is_array($items)) {
            return null;
        }

        $out = [];
        foreach ($items as $item) {
            if (! is_string($item) || ! in_array($item, $allowed, true) || in_array($item, $out, true)) {
                continue;
            }
            $out[] = $item;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out === [] ? null : $out;
    }

    /** CHỨC NĂNG: Bọc danh sách properties thành JSON Schema object strict. */
    private function objectSchema(array $properties): array
    {
        return [
            'type'                 => 'object',
            'properties'           => $properties,
            'required'             => array_keys($properties),
            'additionalProperties' => false,
        ];
    }

    /** CHỨC NĂNG: Cắt khoảng trắng hai đầu và giới hạn độ dài chuỗi UTF-8. */
    private function cleanString(mixed $value, int $maxLength): string
    {
        if (! is_string($value)) {
            return '';
        }

        $trimmed = trim($value);

        return $trimmed === '' ? '' : mb_substr($trimmed, 0, $maxLength, 'UTF-8');
    }

    /** CHỨC NĂNG: Lọc mảng chuỗi hợp lệ, cắt khoảng trắng, bỏ trùng và giới hạn số mục. */
    private function cleanStringList(mixed $items, int $limit): array
    {
        $out = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (! is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            if ($trimmed === '' || in_array($trimmed, $out, true)) {
                continue;
            }
            $out[] = $trimmed;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** CHỨC NĂNG: Chuẩn hóa điểm tin cậy về đoạn [0, 1], làm tròn 3 chữ số. */
    private function cleanConfidence(mixed $value): ?float
    {
        if (! is_int($value) && ! is_float($value) && ! is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        return is_finite($number) ? round(max(0.0, min(1.0, $number)), 3) : null;
    }

    /** CHỨC NĂNG: Chuẩn hóa đủ 5 mảng `content_exclusions` theo giới hạn từng khóa. */
    private function cleanContentExclusions(mixed $raw): array
    {
        $source = is_array($raw) ? $raw : [];

        return [
            'brand_names'           => $this->cleanStringList($source['brand_names'] ?? [], self::MAX_EXCLUSION_ITEMS),
            'product_names'         => $this->cleanStringList($source['product_names'] ?? [], self::MAX_EXCLUSION_ITEMS),
            'contact_info'          => $this->cleanStringList($source['contact_info'] ?? [], self::MAX_EXCLUSION_ITEMS),
            'characters_or_mascots' => $this->cleanStringList($source['characters_or_mascots'] ?? [], self::MAX_EXCLUSION_ITEMS),
            'sample_text'           => $this->cleanStringList($source['sample_text'] ?? [], self::MAX_SAMPLE_TEXT_ITEMS),
        ];
    }
}
