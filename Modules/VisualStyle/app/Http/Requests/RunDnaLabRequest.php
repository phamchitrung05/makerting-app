<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Media\Support\MediaMetadataHelper;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu chạy Phòng thử DNA (`POST /styles/{id}/dna-lab`).
 * =====================================================================
 *
 * Kiểm tra chủ thể thử nghiệm, tỷ lệ khung hình chuẩn từ `MediaMetadataHelper`,
 * tùy chọn model sinh ảnh (`ai_model_id`), cờ giữ ảnh tham chiếu (`use_reference`),
 * góc chụp (`shot_code`) và chỉ dẫn bổ sung.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JSON body POST /api/v1/admin/visual-style/styles/{id}/dna-lab.
 * - OUTPUT: Mảng dữ liệu hợp lệ hoặc 422 ValidationException.
 * =====================================================================
 */
class RunDnaLabRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép request đi tiếp sau khi route middleware kiểm tra quyền.
     * INPUT: không. OUTPUT: bool.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Luật validate cho đầu vào Phòng thử DNA.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        $aspectRatios = MediaMetadataHelper::aspectRatioValues();

        return [
            'subject'          => ['required', 'string', 'min:3', 'max:1500'],
            'aspect_ratio'     => ['nullable', 'string', Rule::in($aspectRatios)],
            'instructions'     => ['nullable', 'string', 'max:1000'],
            'use_reference'    => ['nullable', 'boolean'],
            'shot_code'        => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9]+(?:[_-][a-z0-9]+)*$/'],
            'ai_model_id'      => ['nullable', 'integer', 'exists:ai_models,id'],
            'channel_group_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * CHỨC NĂNG: Thông báo lỗi validate tiếng Việt cho Frontend.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    public function messages(): array
    {
        return [
            'subject.required'     => 'Vui lòng nhập chủ thể muốn tạo ảnh thử DNA.',
            'subject.min'          => 'Mô tả chủ thể cần ít nhất 3 ký tự.',
            'subject.max'          => 'Mô tả chủ thể không được vượt quá 1500 ký tự.',
            'aspect_ratio.in'      => 'Tỷ lệ khung hình không nằm trong danh sách được module Media hỗ trợ.',
            'instructions.max'     => 'Chỉ dẫn bổ sung không được vượt quá 1000 ký tự.',
            'ai_model_id.exists'   => 'Model AI sinh ảnh được chọn không tồn tại.',
            'shot_code.regex'      => 'Mã góc chụp chỉ được chứa chữ thường, số, gạch dưới hoặc gạch ngang.',
        ];
    }
}
