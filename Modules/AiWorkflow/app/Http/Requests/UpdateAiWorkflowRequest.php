<?php

namespace Modules\AiWorkflow\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\AiWorkflow\Rules\ValidWorkflowGraphRule;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu cập nhật bản nháp quy trình `AiWorkflow`.
 * CÁC HÀM/METHOD TRONG FILE: authorize(), rules(), messages().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): HTTP cập nhật → dữ liệu hợp lệ hoặc lỗi 422.
 * =====================================================================
 */
class UpdateAiWorkflowRequest extends FormRequest
{
    /** INPUT: Request hiện tại. OUTPUT: true; quyền truy cập do middleware kiểm soát. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * INPUT: Không có. OUTPUT: Rule cập nhật; cột NOT NULL không nhận giá trị rỗng/null khi được gửi lên.
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name'                  => ['sometimes', 'required', 'string', 'max:191'],
            'description'           => ['sometimes', 'nullable', 'string', 'max:2000'],
            'module_scope'          => ['sometimes', 'required', 'string', 'max:50'],
            'trigger_type'          => ['sometimes', 'required', 'string', 'max:50'],
            'trigger_config_json'   => ['sometimes', 'nullable', 'array'],
            'graph_json'            => ['sometimes', 'nullable', 'array', new ValidWorkflowGraphRule(strict: false)],
            'variables_schema_json' => ['sometimes', 'nullable', 'array'],
            'settings_json'         => ['sometimes', 'nullable', 'array'],
            'is_active'             => ['sometimes', 'boolean'],
        ];
    }

    /**
     * INPUT: Không có. OUTPUT: Thông báo kiểm định tiếng Việt.
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Tên quy trình không được để trống.',
            'module_scope.required' => 'Phạm vi module không được để trống.',
            'trigger_type.required' => 'Loại kích hoạt không được để trống.',
        ];
    }
}
