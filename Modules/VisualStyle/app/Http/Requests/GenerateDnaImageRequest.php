<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleShot;
use Modules\VisualStyle\Services\VisualStyleDnaDefinition;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate yêu cầu xem trước Prompt 7 lớp hoặc sinh ảnh thử DNA.
 * =====================================================================
 *
 * Dùng chung cho 2 endpoint của Phòng thử DNA:
 * - POST /v1/admin/visual-style/styles/{visual_style}/preview-prompt
 * - POST /v1/admin/visual-style/styles/{visual_style}/generate
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): Cho phép qua (route middleware đã kiểm tra quyền).
 * - rules(): Validate subject, shot_id, aspect_ratio, instructions, purpose.
 * - after(): Kiểm tra hồ sơ có usable và shot_id thuộc đúng visual_style.
 * - messages(): Thông báo lỗi tiếng Việt.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JSON body từ Phòng thử DNA.
 * - OUTPUT: Mảng dữ liệu hợp lệ hoặc 422 ValidationException.
 * =====================================================================
 */
class GenerateDnaImageRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép request đi tiếp sau middleware phân quyền.
     * INPUT: không. OUTPUT: bool.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Khai báo luật validate đầu vào Phòng thử DNA.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        return [
            'subject'      => ['required', 'string', 'min:3', 'max:1000'],
            'shot_id'      => ['nullable', 'integer', 'exists:visual_style_shots,id'],
            'aspect_ratio' => ['nullable', 'string', Rule::in(VisualStyleDnaDefinition::aspectRatios())],
            'instructions' => ['nullable', 'string', 'max:500'],
            'purpose'      => ['nullable', 'string', Rule::in(['thumbnail', 'hero', 'b_roll', 'portrait'])],
        ];
    }

    /**
     * CHỨC NĂNG: Kiểm tra trạng thái usable của hồ sơ và shot_id thuộc đúng hồ sơ.
     * INPUT: không. OUTPUT: array<int, callable>.
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $style = $this->route('visual_style');
                if ($style instanceof VisualStyle && ! $style->isUsable()) {
                    $validator->errors()->add(
                        'visual_style',
                        'Hồ sơ Visual Style cần ở trạng thái Đã giải mã hoặc Hoạt động (và đang bật) mới có thể chạy Phòng thử DNA.',
                    );
                }

                if (
                    $style instanceof VisualStyle
                    && ! $validator->errors()->has('shot_id')
                    && $this->filled('shot_id')
                ) {
                    $belongs = VisualStyleShot::query()
                        ->where('visual_style_id', $style->id)
                        ->whereKey((int) $this->input('shot_id'))
                        ->exists();

                    if (! $belongs) {
                        $validator->errors()->add('shot_id', 'Định dạng kênh không thuộc hồ sơ Visual Style này.');
                    }
                }
            },
        ];
    }

    /**
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt cho form Phòng thử DNA.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    public function messages(): array
    {
        return [
            'subject.required' => 'Vui lòng nhập mô tả chủ thể cần thử nghiệm.',
            'subject.min'      => 'Mô tả chủ thể cần ít nhất 3 ký tự.',
            'aspect_ratio.in'  => 'Tỷ lệ khung hình không nằm trong danh sách hỗ trợ.',
        ];
    }
}
