<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\VisualStyle\Enums\VisualDesignType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra dữ liệu đầu vào khi tạo Style nháp từ chất liệu.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE: authorize(), rules().
 * =====================================================================
 */
class CreateVisualDraftStyleRequest extends FormRequest
{
    /** CHỨC NĂNG: Luôn cho qua vì quyền đã được middleware của route kiểm tra. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Trả bộ luật kiểm tra dữ liệu.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name'        => ['nullable', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:2000'],
            'design_type' => ['nullable', 'string', 'in:' . implode(',', VisualDesignType::values())],
        ];
    }
}
