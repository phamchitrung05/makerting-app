<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\VisualStyle\Enums\VisualMatchFeedbackReason;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest xác thực phản hồi vận hành của nhân viên
 * cho một lượt tìm Style (`POST /visual-matches/{visualMatch}/feedback`).
 * =====================================================================
 */
class SubmitVisualMatchFeedbackRequest extends FormRequest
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
            'feedback_reason'        => ['nullable', 'string', Rule::in(VisualMatchFeedbackReason::values())],
            'feedback_note'          => ['nullable', 'string', 'max:1000'],
            'selected_style_id'      => ['nullable', 'integer', 'exists:visual_styles,id'],
            'selected_style_version' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** CHỨC NĂNG: Bắt buộc có ít nhất 1 lý do phản hồi hoặc 1 Style được chọn. */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $hasReason = trim((string) $this->input('feedback_reason', '')) !== '';
            $hasStyle = $this->filled('selected_style_id');

            if (! $hasReason && ! $hasStyle) {
                $validator->errors()->add(
                    'feedback_reason',
                    'Cần chọn ít nhất một lý do phản hồi hoặc Style được chốt chọn.',
                );
            }
        });
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'feedback_reason.in'       => 'Lý do phản hồi không hợp lệ (chỉ chấp nhận wrong_style, wrong_content, text_error, layout_error, customer_changed_mind).',
            'feedback_note.max'        => 'Ghi chú phản hồi tối đa 1.000 ký tự.',
            'selected_style_id.exists' => 'Visual Style được chọn không tồn tại trong kho.',
        ];
    }
}
