<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Enums\VisualDesignType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate yêu cầu giải mã DNA từ ảnh tham chiếu.
 * =====================================================================
 *
 * Kiểm tra `reference_media_id` tồn tại và phải là ảnh (`kind = image`),
 * cùng các thông tin tùy chọn khi khởi tạo/tái giải mã bản nháp trên
 * trang Tạo Visual Style (`name`, `slug`, `description`, `style_id`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép qua (middleware permission đảm nhiệm quyền).
 * - rules(): luật validate các trường đầu vào.
 * - after(): xác nhận media_asset là loại image.
 * - messages(): thông báo lỗi tiếng Việt.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JSON body POST /v1/admin/visual-style/styles/analyze.
 * - OUTPUT: mảng dữ liệu đã validate hoặc 422 ValidationException.
 * =====================================================================
 */
class AnalyzeImageRequest extends FormRequest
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
     * CHỨC NĂNG: Định nghĩa luật validate đầu vào giải mã DNA ảnh.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        return [
            'reference_media_id' => ['required', 'integer', 'exists:media_assets,id'],
            'style_id'           => ['nullable', 'integer', 'exists:visual_styles,id'],
            'design_type'        => ['nullable', 'string', Rule::in(VisualDesignType::values())],
            'schema_version'     => ['nullable', 'string', Rule::in(['1.0', '2.0'])],
            'name'               => ['nullable', 'string', 'max:160'],
            'slug'               => ['nullable', 'string', 'max:160', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'description'        => ['nullable', 'string', 'max:2000'],
            'channel_group_id'   => ['nullable', 'integer'],
        ];
    }

    /**
     * CHỨC NĂNG: Kiểm tra media tham chiếu bắt buộc thuộc loại ảnh (image).
     * INPUT: không. OUTPUT: array<int, callable>.
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('reference_media_id')) {
                    return;
                }

                $assetId = (int) $this->input('reference_media_id');
                $asset = MediaAsset::query()->find($assetId);

                if ($asset !== null && $asset->kind !== MediaAsset::KIND_IMAGE) {
                    $validator->errors()->add(
                        'reference_media_id',
                        'Tệp tham chiếu phải là hình ảnh để Vision AI giải mã DNA.',
                    );
                }
            },
        ];
    }

    /**
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt cho form giải mã DNA ảnh.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    public function messages(): array
    {
        return [
            'reference_media_id.required' => 'Vui lòng chọn hoặc tải lên một ảnh tham chiếu trước khi giải mã.',
            'reference_media_id.exists'   => 'Ảnh tham chiếu không tồn tại trong thư viện Media.',
            'slug.regex'                  => 'Slug chỉ được chứa chữ thường không dấu, số và dấu gạch ngang.',
        ];
    }
}
