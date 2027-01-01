<?php

declare(strict_types=1);

namespace Modules\Core\Traits;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dùng chung schema trường Tool cho SDK và kiểm định Workflow.
 * =====================================================================
 * Dành cho Tool cài đặt WorkflowCallableToolContract, không phụ thuộc tầng trên.
 * CÁC HÀM/METHOD TRONG FILE:
 * - workflowFieldsSchema(): Nhận khai báo trường từ Tool.
 * - buildSdkSchemaFromWorkflowFields(): Dựng các thuộc tính JsonSchema.
 * - validateWorkflowToolArguments(): Kiểm tra tham số tĩnh của Tool.
 * - isInterpolatedWorkflowValue(): Nhận diện chuỗi nội suy động.
 * - workflowOptionValues(): Trích giá trị lựa chọn từ hai dạng options.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT: Schema trường, bộ dựng SDK và tham số Workflow.
 * - OUTPUT: Thuộc tính SDK hoặc danh sách lỗi kiểm định; không ghi dữ liệu.
 * =====================================================================
 */
trait ExposesWorkflowToolSchema
{
    /**
     * CHỨC NĂNG: Yêu cầu Tool cung cấp schema trường dùng chung.
     * INPUT: Không có.
     * OUTPUT: Danh sách trường theo WorkflowCallableToolContract.
     * SIDE EFFECT: Không có.
     *
     * @return array<int, array<string, mixed>>
     */
    abstract public function workflowFieldsSchema(): array;

    /**
     * CHỨC NĂNG: Chuyển khai báo trường thành thuộc tính SDK với default đúng kiểu.
     * INPUT: $schema là bộ dựng JsonSchema của Laravel.
     * OUTPUT: Mảng thuộc tính SDK theo khóa trường.
     * SIDE EFFECT: Tạo và cấu hình các thuộc tính schema mới.
     *
     * @return array<string, Type>
     */
    public function buildSdkSchemaFromWorkflowFields(JsonSchema $schema): array
    {
        $properties = [];
        foreach ($this->workflowFieldsSchema() as $field) {
            $key = trim((string) ($field['key'] ?? ''));
            if ($key === '') {
                continue;
            }

            $type = $field['type'] ?? 'text';
            $allowedValues = $type === 'select' ? $this->workflowOptionValues($field) : [];
            $sdkType = $type === 'select'
                ? ($allowedValues !== [] && count(array_filter($allowedValues, 'is_int')) === count($allowedValues) ? 'integer' : 'text')
                : $type;
            $prop = match ($sdkType) {
                'integer' => $schema->integer(),
                'number' => $schema->number(),
                'boolean' => $schema->boolean(),
                'tags' => $schema->array()->items($schema->string()),
                default => $schema->string(),
            };
            if ($allowedValues !== []) {
                $prop->enum($allowedValues);
            }

            $default = $field['default'] ?? null;
            if ($type === 'json' && is_array($default)) {
                $default = json_encode($default, JSON_UNESCAPED_UNICODE);
            }
            $hasValidDefault = match ($sdkType) {
                'integer' => is_int($default),
                'number' => is_int($default) || is_float($default),
                'boolean' => is_bool($default),
                'tags' => is_array($default),
                default => is_string($default),
            };
            if ($hasValidDefault) {
                $prop->default($sdkType === 'tags' ? array_values($default) : $default);
            }

            $label = trim((string) ($field['label'] ?? ''));
            $description = trim((string) ($field['description'] ?? ''));
            $description = $description !== '' ? $description : $label;
            if ($label !== '') {
                $prop->title($label);
            }
            if ($description !== '') {
                $prop->description($description);
            }
            if (! empty($field['required'])) {
                $prop->required();
            }
            $properties[$key] = $prop;
        }

        return $properties;
    }

    /**
     * CHỨC NĂNG: Kiểm tra trường bắt buộc, lựa chọn và cú pháp JSON của tham số.
     * INPUT: $arguments là tham số; $strict bật kiểm tra thiếu trường bắt buộc.
     * OUTPUT: Danh sách lỗi; bỏ qua kiểm tra giá trị chuỗi nội suy động.
     * SIDE EFFECT: json_decode cập nhật trạng thái lỗi JSON của PHP.
     *
     * @param  array<string, mixed>  $arguments
     * @return list<array{code: string, message: string}>
     */
    public function validateWorkflowToolArguments(array $arguments, bool $strict = true): array
    {
        $errors = [];
        foreach ($this->workflowFieldsSchema() as $field) {
            $key = trim((string) ($field['key'] ?? ''));
            if ($key === '') {
                continue;
            }

            $label = trim((string) ($field['label'] ?? ''));
            $label = $label !== '' ? $label : $key;
            $value = $arguments[$key] ?? null;
            $missing = $value === null
                || (is_string($value) && trim($value) === '')
                || (is_array($value) && $value === []);
            if ($missing) {
                if ($strict && ! empty($field['required'])) {
                    $errors[] = [
                        'code' => 'MISSING_TOOL_ARGUMENT',
                        'message' => sprintf('Thiếu tham số bắt buộc "%s" (%s).', $label, $key),
                    ];
                }
                continue;
            }
            if ($this->isInterpolatedWorkflowValue($value)) {
                continue;
            }

            $type = $field['type'] ?? 'text';
            if ($type === 'select') {
                $allowedValues = $this->workflowOptionValues($field);
                $valid = in_array($value, $allowedValues, true);
                if (! $valid && (is_int($value) || is_string($value))) {
                    foreach ($allowedValues as $allowedValue) {
                        if ((is_int($allowedValue) || is_string($allowedValue)) && (string) $value === (string) $allowedValue) {
                            $valid = true;
                            break;
                        }
                    }
                }
                if ($allowedValues !== [] && ! $valid) {
                    $errors[] = [
                        'code' => 'INVALID_TOOL_ARGUMENT',
                        'message' => sprintf('Tham số "%s" (%s) không thuộc danh sách lựa chọn hợp lệ.', $label, $key),
                    ];
                }
            }
            if ($type === 'json' && is_string($value)) {
                json_decode($value, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $errors[] = [
                        'code' => 'INVALID_TOOL_ARGUMENT',
                        'message' => sprintf('Tham số "%s" (%s) có cú pháp JSON không hợp lệ.', $label, $key),
                    ];
                }
            }
        }

        return $errors;
    }

    /**
     * CHỨC NĂNG: Nhận diện giá trị cần nội suy khi Workflow thực thi.
     * INPUT: $value là giá trị tham số bất kỳ.
     * OUTPUT: true nếu chuỗi chứa cả '{{' và '}}'.
     * SIDE EFFECT: Không có.
     */
    private function isInterpolatedWorkflowValue(mixed $value): bool
    {
        return is_string($value) && str_contains($value, '{{') && str_contains($value, '}}');
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa options dạng giá trị phẳng hoặc cặp value/label.
     * INPUT: $field là khai báo trường, có thể chứa options.
     * OUTPUT: Danh sách giá trị scalar, loại bỏ null và chuỗi trắng.
     * SIDE EFFECT: Không có.
     *
     * @param  array<string, mixed>  $field
     * @return list<string|int|float|bool>
     */
    private function workflowOptionValues(array $field): array
    {
        $values = [];
        $options = $field['options'] ?? [];
        foreach (is_array($options) ? $options : [] as $option) {
            $value = is_array($option) ? ($option['value'] ?? null) : $option;
            if (is_scalar($value) && (! is_string($value) || trim($value) !== '')) {
                $values[] = $value;
            }
        }

        return $values;
    }
}
