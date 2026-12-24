<?php

namespace Modules\AiWorkflow\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphValidator;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: ValidationRule kiểm tra cấu trúc `graph_json` khi lưu/cập nhật workflow.
 * =====================================================================
 */
class ValidWorkflowGraphRule implements ValidationRule
{
    public function __construct(
        private readonly bool $strict = false,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            if ($this->strict) {
                $fail('Sơ đồ quy trình (`graph_json`) không được để trống khi xuất bản.');
            }

            return;
        }

        if (! is_array($value)) {
            $fail('Trường `graph_json` phải là đối tượng JSON hợp lệ.');

            return;
        }

        $validator = app(WorkflowGraphValidator::class);
        $errors = $this->strict
            ? $validator->validateForPublish($value)
            : $validator->validateForDraft($value);

        foreach ($errors as $error) {
            $prefix = $error['node_id'] !== null ? "[{$error['node_id']}] " : '';
            $fail($prefix . $error['message']);
        }
    }
}
