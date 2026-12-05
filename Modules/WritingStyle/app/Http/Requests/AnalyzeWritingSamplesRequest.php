<?php

namespace Modules\WritingStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\WritingStyle\Enums\SampleSourceType;
use Modules\WritingStyle\Enums\WritingContentType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate yêu cầu đẩy Job AI giải mã 7 DNA văn phong.
 * =====================================================================
 *
 * Hỗ trợ 2 kịch bản:
 * 1. Tạo mới (stateless, không có `writing_profile_id`): bắt buộc có `samples` (1–5 mẫu).
 * 2. Phân tích lại hồ sơ đã lưu (`writing_profile_id`): có thể gửi `samples` mới
 *    hoặc bỏ trống `samples` để đọc lại các mẫu đã lưu của hồ sơ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JSON/multipart `POST /api/v1/admin/writing-style/profiles/analyze`.
 * - OUTPUT: Mảng dữ liệu đã validate hoặc 422 ValidationException.
 * =====================================================================
 */
class AnalyzeWritingSamplesRequest extends FormRequest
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
     * CHỨC NĂNG: Luật validate đầu vào chạy AI phân tích văn phong.
     * INPUT: không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxSamples = (int) config('writingstyle.samples.max_count', 5);
        $maxChars = (int) config('writingstyle.samples.max_chars_per_sample', 30000);
        $maxKb = max(1, (int) ceil(((int) config('writingstyle.samples.max_file_bytes', 2 * 1024 * 1024)) / 1024));
        $extensions = implode(',', (array) config('writingstyle.samples.allowed_extensions', ['txt', 'md', 'markdown', 'docx']));

        return [
            'writing_profile_id'     => ['nullable', 'integer', 'exists:writing_profiles,id'],
            'name'                   => ['nullable', 'string', 'max:160'],
            'content_type'           => ['nullable', 'string', Rule::in(WritingContentType::values())],
            'objective'              => ['nullable', 'string', 'max:120'],
            'language'               => ['nullable', 'string', 'max:12'],
            'ai_model_id'            => ['nullable', 'integer', 'exists:ai_models,id'],
            'channel_group_id'       => ['nullable', 'integer', 'min:1'],
            'samples'                => ['required_without:writing_profile_id', 'nullable', 'array', "max:{$maxSamples}"],
            'samples.*.source_type'  => ['nullable', 'string', Rule::in(SampleSourceType::values())],
            'samples.*.source_label' => ['nullable', 'string', 'max:255'],
            'samples.*.source_url'   => ['nullable', 'url', 'max:500'],
            'samples.*.raw_content'  => ['nullable', 'string', "max:{$maxChars}"],
            'samples.*.file'         => ['nullable', 'file', "max:{$maxKb}", "mimes:{$extensions}"],
            'samples.*.sort_order'   => ['nullable', 'integer', 'min:0', 'max:100'],
        ];
    }

    /**
     * CHỨC NĂNG: Kiểm tra từng phần tử mẫu có ít nhất nội dung dán, URL hoặc tệp tải lên.
     * INPUT: không. OUTPUT: array<int, callable>. SIDE EFFECT: không.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $samples = $this->input('samples');
                if (! is_array($samples)) {
                    return;
                }

                $minSamples = (int) config('writingstyle.samples.min_count', 1);
                if (! $this->filled('writing_profile_id') && count($samples) < $minSamples) {
                    $validator->errors()->add('samples', "Cần cung cấp ít nhất {$minSamples} bài viết mẫu để giải mã văn phong.");

                    return;
                }

                foreach (array_values($samples) as $index => $item) {
                    $hasContent = trim((string) ($item['raw_content'] ?? '')) !== '';
                    $hasUrl = trim((string) ($item['source_url'] ?? '')) !== '';
                    $hasFile = $this->hasFile("samples.{$index}.file");

                    if (! $hasContent && ! $hasUrl && ! $hasFile) {
                        $validator->errors()->add(
                            "samples.{$index}.raw_content",
                            'Bài mẫu số ' . ($index + 1) . ' cần có văn bản, URL hoặc tệp đính kèm.',
                        );
                    }
                }
            },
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
            'writing_profile_id.exists'    => 'Hồ sơ Writing Profile cần phân tích lại không tồn tại.',
            'samples.required_without'     => 'Vui lòng cung cấp ít nhất 1 bài viết mẫu để phân tích DNA.',
            'samples.max'                  => 'Chỉ hỗ trợ tối đa ' . config('writingstyle.samples.max_count', 5) . ' bài viết mẫu trong mỗi lần phân tích.',
            'content_type.in'              => 'Loại nội dung không hợp lệ.',
            'ai_model_id.exists'           => 'Model AI được chọn không tồn tại.',
        ];
    }
}
