<?php

namespace Modules\WritingStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\WritingStyle\Enums\WritingContentType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu chạy Phòng thử Văn phong (`POST /profiles/{profile}/dna-lab`).
 * =====================================================================
 *
 * Kiểm tra Brief thử nghiệm (`topic`, `platform`, `provided_facts`, `cta`,
 * `length`, `instructions`, `ai_model_id`, `channel_group_id`) trước khi chuyển
 * sang `WritingStyleLabService::dispatch()`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JSON body `POST /api/v1/admin/writing-style/profiles/{id}/dna-lab`.
 * - OUTPUT: Mảng dữ liệu đã validate hoặc 422 ValidationException.
 * =====================================================================
 */
class RunWritingLabRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép request đi tiếp sau khi route middleware kiểm tra quyền.
     * INPUT: không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Ép `length` dạng số (ví dụ 180 từ) về string trước khi validate.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: chuẩn hóa input `length`.
     */
    protected function prepareForValidation(): void
    {
        if (is_int($this->input('length')) || is_float($this->input('length'))) {
            $this->merge([
                'length' => (string) $this->input('length'),
            ]);
        }
    }

    /**
     * CHỨC NĂNG: Luật validate đầu vào Phòng thử Văn phong.
     * INPUT: không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'topic'            => ['required', 'string', 'min:3', 'max:1500'],
            'platform'         => ['nullable', 'string', Rule::in(WritingContentType::values())],
            'provided_facts'   => ['nullable'],
            'cta'              => ['nullable', 'string', 'max:400'],
            'length'           => ['nullable', 'string', 'max:80'],
            'instructions'     => ['nullable', 'string', 'max:1000'],
            'ai_model_id'      => ['nullable', 'integer', 'exists:ai_models,id'],
            'channel_group_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt cho Frontend.
     * INPUT: không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'topic.required'     => 'Vui lòng nhập chủ đề cần viết thử trong Phòng thử Văn phong.',
            'topic.min'          => 'Chủ đề viết thử cần ít nhất 3 ký tự.',
            'topic.max'          => 'Chủ đề viết thử không được vượt quá 1500 ký tự.',
            'platform.in'        => 'Kênh / loại nội dung viết thử không hợp lệ.',
            'cta.max'            => 'Lời kêu gọi hành động (CTA) không được vượt quá 400 ký tự.',
            'instructions.max'   => 'Chỉ dẫn bổ sung không được vượt quá 1000 ký tự.',
            'ai_model_id.exists' => 'Model AI sinh văn bản được chọn không tồn tại.',
        ];
    }
}
