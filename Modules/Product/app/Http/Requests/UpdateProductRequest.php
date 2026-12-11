<?php

namespace Modules\Product\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Media\Models\MediaAsset;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu đầu vào khi cập nhật sản phẩm.
 * =====================================================================
 *
 * Hỗ trợ cập nhật từng phần (`sometimes`) và bỏ qua bản ghi hiện tại khi
 * kiểm tra trùng mã `sku`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép khi user đã đăng nhập.
 * - rules(): quy tắc validate cập nhật sản phẩm.
 * - messages(): thông báo lỗi tiếng Việt đồng bộ với StoreProductRequest.
 * =====================================================================
 */
class UpdateProductRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Kiểm tra user đã xác thực.
     * INPUT: không. OUTPUT: bool.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * CHỨC NĂNG: Khai báo rule validate cho API cập nhật sản phẩm.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        $routeProduct = $this->route('product');
        $productId = $routeProduct instanceof Product ? $routeProduct->id : $routeProduct;

        return [
            'name'                => ['sometimes', 'required', 'string', 'max:191'],
            'slug'                => ['sometimes', 'nullable', 'string', 'max:191'],
            'sku'                 => [
                'sometimes',
                'nullable',
                'string',
                'max:80',
                Rule::unique('products', 'sku')
                    ->whereNull('deleted_at')
                    ->ignore($productId),
            ],
            'short_description'   => ['sometimes', 'nullable', 'string', 'max:2000'],
            'description'         => ['sometimes', 'nullable', 'string', 'max:50000'],
            'consultation_notes'  => ['sometimes', 'nullable', 'string', 'max:10000'],
            'specifications'      => ['sometimes', 'nullable', 'array', 'max:30'],
            'specifications.*.label' => ['nullable', 'string', 'max:120'],
            'specifications.*.value' => ['nullable', 'string', 'max:500'],
            'price'               => ['sometimes', 'required', 'numeric', 'min:0'],
            'compare_at_price'    => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'unit'                => ['sometimes', 'nullable', 'string', 'max:50'],
            'min_order_qty'       => ['sometimes', 'integer', 'min:1'],
            'stock_qty'           => ['sometimes', 'nullable', 'integer', 'min:0'],
            'status'              => ['sometimes', Rule::in(array_column(ProductStatus::cases(), 'value'))],
            'has_variants'        => ['sometimes', 'boolean'],
            'is_featured'         => ['sometimes', 'boolean'],
            'sort_order'          => ['sometimes', 'integer'],
            'variants'            => [
                'sometimes',
                'nullable',
                'array',
                'max:50',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($this->boolean('has_variants') && (! is_array($value) || count($value) === 0)) {
                        $fail('Vui lòng thêm ít nhất 1 biến thể khi bật chế độ sản phẩm có biến thể.');
                    }
                },
            ],
            'variants.*.id'               => ['nullable', 'integer'],
            'variants.*.name'             => ['required', 'string', 'max:191'],
            'variants.*.sku'              => [
                'nullable',
                'string',
                'max:80',
                'distinct',
                Rule::unique('product_variants', 'sku')->where(fn ($q) => $q->where('product_id', '!=', $productId)),
            ],
            'variants.*.price'            => ['required', 'numeric', 'min:0'],
            'variants.*.compare_at_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.min_order_qty'    => ['sometimes', 'integer', 'min:1'],
            'variants.*.stock_qty'        => ['nullable', 'integer', 'min:0'],
            'variants.*.is_default'       => ['sometimes', 'boolean'],
            'variants.*.is_active'        => ['sometimes', 'boolean'],
            'categories'          => ['sometimes', 'array'],
            'categories.*'        => ['integer'],
            'new_categories'      => ['sometimes', 'array'],
            'new_categories.*'    => ['string', 'max:160'],
            'tags'                => ['sometimes', 'array'],
            'tags.*'              => ['integer'],
            'new_tags'            => ['sometimes', 'array'],
            'new_tags.*'          => ['string', 'max:120'],
            'thumbnail_media_id'  => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('media_assets', 'id')->where(fn ($q) => $q
                    ->where('kind', MediaAsset::KIND_IMAGE)
                    ->where('visibility', MediaAsset::VISIBILITY_PUBLIC)
                    ->whereNull('deleted_at')),
            ],
            'gallery_media_ids'   => ['sometimes', 'array', 'max:12'],
            'gallery_media_ids.*' => [
                'integer',
                Rule::exists('media_assets', 'id')->where(fn ($q) => $q
                    ->whereIn('kind', [MediaAsset::KIND_IMAGE, MediaAsset::KIND_VIDEO])
                    ->where('visibility', MediaAsset::VISIBILITY_PUBLIC)
                    ->whereNull('deleted_at')),
            ],
            'seo'                 => ['sometimes', 'array'],
            'seo.focus_keyword'   => ['nullable', 'string', 'max:160'],
            'seo.seo_title'       => ['nullable', 'string', 'max:255'],
            'seo.seo_description' => ['nullable', 'string', 'max:500'],
            'seo.canonical_url'   => ['nullable', 'url:http,https', 'max:2048'],
            'seo.robots_index'    => ['sometimes', 'boolean'],
            'seo.robots_follow'   => ['sometimes', 'boolean'],
            'seo.og_title'        => ['nullable', 'string', 'max:255'],
            'seo.og_description'  => ['nullable', 'string', 'max:500'],
            'seo.og_image_id'     => [
                'nullable',
                'integer',
                Rule::exists('media_assets', 'id')->where(fn ($q) => $q
                    ->where('kind', MediaAsset::KIND_IMAGE)
                    ->where('visibility', MediaAsset::VISIBILITY_PUBLIC)
                    ->whereNull('deleted_at')),
            ],
            'seo.schema_org_json' => ['nullable', 'array'],
        ];
    }

    /**
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt cho form cập nhật sản phẩm.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    public function messages(): array
    {
        return [
            'name.required'              => 'Vui lòng nhập tên sản phẩm.',
            'name.max'                   => 'Tên sản phẩm tối đa 191 ký tự.',
            'sku.unique'                 => 'Mã SKU này đã tồn tại trong hệ thống.',
            'sku.max'                    => 'Mã SKU tối đa 80 ký tự.',
            'price.numeric'              => 'Giá bán phải là số hợp lệ.',
            'price.min'                  => 'Giá bán không được âm.',
            'min_order_qty.min'           => 'Số lượng đặt tối thiểu ít nhất là 1.',
            'variants.*.name.required'    => 'Vui lòng nhập tên cho tất cả biến thể.',
            'variants.*.sku.distinct'     => 'Mã SKU giữa các biến thể không được trùng nhau.',
            'variants.*.sku.unique'       => 'Mã SKU biến thể đã tồn tại trong hệ thống.',
            'variants.*.price.required'   => 'Vui lòng nhập giá bán cho từng biến thể.',
            'thumbnail_media_id.exists'   => 'Ảnh đại diện không tồn tại hoặc không phải ảnh công khai.',
            'gallery_media_ids.max'      => 'Thư viện ảnh sản phẩm tối đa 12 tệp.',
            'gallery_media_ids.*.exists' => 'Tệp thư viện không tồn tại hoặc không phải media công khai.',
        ];
    }
}
