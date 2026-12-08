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
 * CHỨC NĂNG FILE: Validate dữ liệu cập nhật hồ sơ Writing Profile.
 * =====================================================================
 *
 * Cho phép cập nhật từng phần (`sometimes`) thông tin hồ sơ, tinh chỉnh
 * `overrides_json`, `dna_json`, trạng thái, taxonomy và danh sách mẫu nguồn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JSON body `PUT /api/v1/admin/writing-style/profiles/{id}`.
 * - OUTPUT: Mảng dữ liệu đã validate hoặc 422 ValidationException.
 * =====================================================================
 */
class UpdateWritingProfileRequest extends FormRequest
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
     * CHỨC NĂNG: Luật validate cho request cập nhật Writing Profile.
     * INPUT: không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxSamples = (int) config('writingstyle.samples.max_count', 5);
        $maxChars = (int) config('writingstyle.samples.max_chars_per_sample', 30000);

        return [
            'name'                   => ['sometimes', 'required', 'string', 'max:160'],
            'slug'                   => ['sometimes', 'nullable', 'string', 'max:160', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'description'            => ['sometimes', 'nullable', 'string', 'max:2000'],
            'content_type'           => ['sometimes', 'nullable', 'string', Rule::in(WritingContentType::values())],
            'objective'              => ['sometimes', 'nullable', 'string', 'max:120'],
            'language'               => ['sometimes', 'nullable', 'string', 'max:12'],
            'dna_json'               => ['sometimes', 'nullable', 'array'],
            'metrics_json'           => ['sometimes', 'nullable', 'array'],
            'overrides_json'         => ['sometimes', 'nullable', 'array'],
            'compiled_system_prompt' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'status'                 => ['sometimes', 'required', 'string', Rule::in([
                WritingProfileStatus::Draft->value,
                WritingProfileStatus::Analyzed->value,
                WritingProfileStatus::Active->value,
                WritingProfileStatus::Archived->value,
            ])],
            'is_active'              => ['sometimes', 'boolean'],
            'is_default'             => ['sometimes', 'boolean'],
            'category_ids'           => ['sometimes', 'nullable', 'array'],
            'category_ids.*'         => ['integer', 'exists:categories,id'],
            'new_categories'         => ['sometimes', 'nullable', 'array'],
            'new_categories.*'       => ['string', 'max:100'],
            'tag_ids'                => ['sometimes', 'nullable', 'array'],
            'tag_ids.*'              => ['integer', 'exists:tags,id'],
            'new_tags'               => ['sometimes', 'nullable', 'array'],
            'new_tags.*'             => ['string', 'max:100'],
            'samples'                => ['sometimes', 'nullable', 'array', "max:{$maxSamples}"],
            'samples.*.source_type'  => ['nullable', 'string', Rule::in(SampleSourceType::values())],
            'samples.*.source_label' => ['nullable', 'string', 'max:255'],
            'samples.*.source_url'   => ['nullable', 'url', 'max:500'],
            'samples.*.raw_content'  => ['required_without:samples.*.source_url', 'nullable', 'string', "max:{$maxChars}"],
            'samples.*.sort_order'   => ['nullable', 'integer', 'min:0', 'max:100'],
        ];
    }

    /**
     * CHỨC NĂNG: Validate `dna_json` (nếu truyền) khớp schema từ DnaBlueprintService.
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
                    $routeProfile = $this->route('profile');
                    $fallbackType = is_object($routeProfile) ? ($routeProfile->content_type ?? null) : null;
                    $contentType = is_string($this->input('content_type')) ? $this->input('content_type') : $fallbackType;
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
            'name.required'   => 'Tên Writing Profile không được để trống.',
            'name.max'        => 'Tên Writing Profile không được vượt quá 160 ký tự.',
            'slug.regex'      => 'Slug chỉ được chứa chữ thường, số và dấu gạch nối (-).',
            'content_type.in' => 'Loại nội dung không hợp lệ.',
            'status.in'       => 'Trạng thái cập nhật không hợp lệ.',
        ];
    }
}
