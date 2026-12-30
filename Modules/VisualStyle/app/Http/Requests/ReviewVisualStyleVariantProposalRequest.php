<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\VisualStyle\Enums\VisualDesignType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest duyệt hoặc từ chối Phiếu Đề xuất tách
 * Biến thể Visual Style mới (`approve` / `reject` — Task 3.4).
 * =====================================================================
 */
class ReviewVisualStyleVariantProposalRequest extends FormRequest
{
    /** CHỨC NĂNG: Luôn cho qua vì quyền đã được middleware của route kiểm tra. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'proposed_name' => ['nullable', 'string', 'max:160'],
            'design_type'   => ['nullable', 'string', Rule::in(VisualDesignType::values())],
            'description'   => ['nullable', 'string', 'max:1000'],
            'review_note'   => ['nullable', 'string', 'max:1000'],
        ];
    }
}
