<?php

namespace Modules\WritingStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\WritingStyle\Enums\SampleSourceType;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Services\DnaBlueprintService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu tạo mới hồ sơ Writing Profile.
 * =====================================================================
 *
 * Kiểm tra tên, slug, loại nội dung (`WritingContentType`), ngôn ngữ,
 * danh sách bài mẫu nguồn (`samples`, tối đa `writingstyle.samples.max_count`),
 * dữ liệu `dna_json` theo `DnaBlueprintService::validate()`, `overrides_json`,
 * trạng thái, cờ mặc định (`is_default`) và taxonomy (`category_ids`,
 * `new_categories`, `tag_ids`, `new_tags`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JSON body `POST /api/v1/admin/writing-style/profiles`.
 * - OUTPUT: Mảng dữ liệu đã validate hoặc 422 ValidationException.
 * =====================================================================
 */
class StoreWritingProfileRequest extends FormRequest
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
     * CHỨC NĂNG: Luật validate cho request tạo mới Writing Profile.
     * INPUT: không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxSamples = (int) config('writingstyle.samples.max_count', 5);
        $maxChars = (int) config('writingstyle.samples.max_chars_per_sample', 30000);

        return [
            'name'                   => ['required', 'string', 'max:160'],
            'slug'                   => ['nullable', 'string', 'max:160', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'description'            => ['nullable', 'string', 'max:2000'],
            'content_type'           => ['nullable', 'string', Rule::in(WritingContentType::values())],
            'objective'              => ['nullable', 'string', 'max:120'],
            'language'               => ['nullable', 'string', 'max:12'],
            'analysis_task_run_id'   => ['nullable', 'uuid'],
            'dna_json'               => ['nullable', 'array'],
            'metrics_json'           => ['nullable', 'array'],
            'overrides_json'         => ['nullable', 'array'],
            'compiled_system_prompt' => ['nullable', 'string', 'max:20000'],
            'status'                 => ['nullable', 'string', Rule::in([
                WritingProfileStatus::Draft->value,
                WritingProfileStatus::Analyzed->value,
                WritingProfileStatus::Active->value,
                WritingProfileStatus::Archived->value,
            ])],
            'is_active'              => ['nullable', 'boolean'],
            'is_default'             => ['nullable', 'boolean'],
            'category_ids'           => ['nullable', 'array'],
            'category_ids.*'         => ['integer', 'exists:categories,id'],
            'new_categories'         => ['nullable', 'array'],
            'new_categories.*'       => ['string', 'max:100'],
            'tag_ids'                => ['nullable', 'array'],
            'tag_ids.*'              => ['integer', 'exists:tags,id'],
            'new_tags'               => ['nullable', 'array'],
            'new_tags.*'             => ['string', 'max:100'],
            'samples'                => ['nullable', 'array', "max:{$maxSamples}"],
            'samples.*.source_type'  => ['nullable', 'string', Rule::in(SampleSourceType::values())],
            'samples.*.source_label' => ['nullable', 'string', 'max:255'],
            'samples.*.source_url'   => ['nullable', 'url', 'max:500'],
            'samples.*.raw_content'  => ['required_without:samples.*.source_url', 'nullable', 'string', "max:{$maxChars}"],
            'samples.*.sort_order'   => ['nullable', 'integer', 'min:0', 'max:100'],
        ];
    }

    /**
     * CHỨC NĂNG: Validate cấu trúc `dna_json` (và `dna_json` hợp nhất `overrides_json`) theo Blueprint.
     * INPUT: không. OUTPUT: array<int, callable>. SIDE EFFECT: không.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $dna = $this->input('dna_json');
                if (is_array($dna) && $dna !== []) {
                    $contentType = is_string($this->input('content_type')) ? $this->input('content_type') : null;
                    $errors = app(DnaBlueprintService::class)->validate($dna, $contentType);
                    foreach ($errors as $err) {
                        $validator->errors()->add('dna_json', $err);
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
            'name.required'               => 'Vui lòng nhập tên Writing Profile.',
            'name.max'                    => 'Tên Writing Profile không được vượt quá 160 ký tự.',
            'slug.regex'                  => 'Slug chỉ được chứa chữ thường, số và dấu gạch nối (-).',
            'content_type.in'             => 'Loại nội dung không hợp lệ.',
            'status.in'                   => 'Trạng thái hồ sơ không hợp lệ.',
            'samples.max'                 => 'Mỗi hồ sơ chỉ hỗ trợ tối đa ' . config('writingstyle.samples.max_count', 5) . ' bài mẫu.',
            'samples.*.raw_content.required_without' => 'Bài mẫu cần có nội dung văn bản hoặc đường dẫn URL.',
        ];
    }
}
