<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Services\VisualStyleDnaDefinition;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu tạo mới hồ sơ Visual Style.
 * =====================================================================
 *
 * Kiểm tra tên, slug, ảnh tham chiếu (phải là image nếu có), cấu trúc
 * `dna_json` theo `VisualStyleDnaDefinition`, danh sách góc chụp `shots`,
 * negative prompt, trạng thái và taxonomy (`category_ids`, `tag_ids`,
 * `new_tags`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép qua (route middleware kiểm tra permission).
 * - rules(): luật validate các trường tạo mới.
 * - after(): kiểm tra kind ảnh tham chiếu, schema dna_json và mã shot không trùng.
 * - messages(): thông báo lỗi tiếng Việt.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JSON body POST /v1/admin/visual-style/styles.
 * - OUTPUT: mảng dữ liệu đã validate hoặc 422 ValidationException.
 * =====================================================================
 */
class StoreVisualStyleRequest extends FormRequest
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
     * CHỨC NĂNG: Luật validate cho request tạo mới Visual Style.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        $aspectRatios = VisualStyleDnaDefinition::aspectRatios();

        return [
            'name'                             => ['required', 'string', 'max:160'],
            'slug'                             => ['nullable', 'string', 'max:160', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'description'                      => ['nullable', 'string', 'max:2000'],
            'reference_media_id'               => ['nullable', 'integer', 'exists:media_assets,id'],
            'analysis_task_run_id'             => ['nullable', 'uuid'],
            'schema_version'                   => ['nullable', 'string', Rule::in(['1.0', '2.0'])],
            'design_type'                      => ['nullable', 'string', Rule::in(VisualDesignType::values())],
            'field_locks_json'                 => ['nullable', 'array'],
            'dna_json'                         => ['nullable', 'array'],
            'negative_prompt'                  => ['nullable', 'string', 'max:2000'],
            'status'                           => ['nullable', 'string', Rule::in([
                VisualStyleStatus::Draft->value,
                VisualStyleStatus::Analyzed->value,
                VisualStyleStatus::Active->value,
                VisualStyleStatus::Archived->value,
            ])],
            'is_enabled'                       => ['nullable', 'boolean'],
            'category_ids'                     => ['nullable', 'array'],
            'category_ids.*'                   => ['integer', 'exists:categories,id'],
            'new_categories'                   => ['nullable', 'array'],
            'new_categories.*'                 => ['string', 'max:100'],
            'tag_ids'                          => ['nullable', 'array'],
            'tag_ids.*'                        => ['integer', 'exists:tags,id'],
            'new_tags'                         => ['nullable', 'array'],
            'new_tags.*'                       => ['string', 'max:100'],
            'shots'                            => ['nullable', 'array', 'max:20'],
            'shots.*.code'                     => ['required', 'string', 'max:60', 'regex:/^[a-z0-9]+(?:[_-][a-z0-9]+)*$/'],
            'shots.*.name'                     => ['required', 'string', 'max:160'],
            'shots.*.description'              => ['nullable', 'string', 'max:1000'],
            'shots.*.composition_override_json'=> ['nullable', 'array'],
            'shots.*.camera_override_json'     => ['nullable', 'array'],
            'shots.*.prompt_suffix'            => ['nullable', 'string', 'max:1000'],
            'shots.*.suggested_aspect_ratio'   => ['nullable', 'string', Rule::in($aspectRatios)],
            'shots.*.sort_order'               => ['nullable', 'integer', 'min:0', 'max:10000'],
            'shots.*.is_active'                => ['nullable', 'boolean'],
        ];
    }

    /**
     * CHỨC NĂNG: Validate bổ sung cho reference_media_id, dna_json và mã shot duy nhất.
     * INPUT: không. OUTPUT: array<int, callable>.
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $validator->errors()->has('reference_media_id') && $this->filled('reference_media_id')) {
                    $asset = MediaAsset::query()->find((int) $this->input('reference_media_id'));
                    if ($asset !== null && $asset->kind !== MediaAsset::KIND_IMAGE) {
                        $validator->errors()->add('reference_media_id', 'Ảnh tham chiếu phải thuộc loại hình ảnh (image).');
                    }
                }

                $dna = $this->input('dna_json');
                if (is_array($dna) && $dna !== []) {
                    $isV2 = $this->input('schema_version') === '2.0'
                        || $this->filled('design_type')
                        || array_key_exists('typography', $dna)
                        || array_key_exists('illustration', $dna)
                        || array_key_exists('decoration', $dna);

                    $dnaErrors = $isV2
                        ? VisualStyleDnaDefinition::validateDnaV2($dna)
                        : VisualStyleDnaDefinition::validateDna($dna);
                    foreach ($dnaErrors as $err) {
                        $validator->errors()->add('dna_json', $err);
                    }
                }

                if (
                    $this->input('status') === VisualStyleStatus::Active->value
                    && ! VisualStyleDnaDefinition::hasCoreDna(is_array($dna) ? $dna : null)
                ) {
                    $validator->errors()->add(
                        'dna_json',
                        'Không thể kích hoạt hồ sơ Visual Style khi cả 8 nhóm DNA đều đang trống. Hãy giải mã ảnh, thiết lập ít nhất một thông số DNA hoặc lưu dạng nháp.',
                    );
                }

                $shots = $this->input('shots');
                if (is_array($shots)) {
                    $seen = [];
                    foreach ($shots as $idx => $shot) {
                        $code = strtolower(trim((string) ($shot['code'] ?? '')));
                        if ($code === '') {
                            continue;
                        }
                        if (isset($seen[$code])) {
                            $validator->errors()->add("shots.{$idx}.code", "Mã góc chụp '{$code}' bị trùng lặp.");
                        }
                        $seen[$code] = true;
                    }
                }
            },
        ];
    }

    /**
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt cho form tạo Visual Style.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    public function messages(): array
    {
        return [
            'name.required'          => 'Tên hồ sơ Visual Style bắt buộc nhập.',
            'slug.regex'             => 'Slug chỉ được chứa chữ thường không dấu, số và dấu gạch ngang.',
            'shots.*.code.regex'     => 'Mã góc chụp chỉ được chứa chữ thường, số, gạch dưới hoặc gạch ngang.',
        ];
    }
}
