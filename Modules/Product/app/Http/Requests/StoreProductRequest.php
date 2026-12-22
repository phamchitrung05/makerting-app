<?php

namespace Modules\Product\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Media\Models\MediaAsset;
use Modules\Product\Models\ProductPriceTier;
use Modules\Product\Enums\ProductStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu đầu vào khi tạo mới sản phẩm.
 * =====================================================================
 *
 * Kiểm tra thông tin sản phẩm (`name`, `sku`, `short_description`,
 * `description`, `consultation_notes`, `specifications`, `price`,
 * `compare_at_price`, `unit`, `min_order_qty`, `stock_qty`, `status`,
 * `is_featured`), danh mục/thẻ (`categories`, `tags`, `new_tags`),
 * ảnh đại diện/gallery (`thumbnail_media_id`, `gallery_media_ids`) và `seo`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép khi user đã đăng nhập.
 * - rules(): quy tắc validate tạo mới sản phẩm.
 * - messages(): thông báo lỗi tiếng Việt thân thiện.
 * =====================================================================
 */
class StoreProductRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Kiểm tra user đã xác thực (quyền chi tiết kiểm tra qua middleware).
     * INPUT: không. OUTPUT: bool.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa khoảng trắng mã SKU trước khi kiểm tra bắt buộc.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('sku')) {
            $trimmedSku = trim((string) $this->input('sku'));
            $this->merge(['sku' => $trimmedSku === '' ? null : $trimmedSku]);
        }

        $variants = $this->input('variants');
        if (is_array($variants)) {
            $cleaned = [];
            foreach ($variants as $idx => $row) {
                if (is_array($row) && array_key_exists('sku', $row)) {
                    $row['sku'] = trim((string) ($row['sku'] ?? ''));
                }
                $cleaned[$idx] = $row;
            }
            $this->merge(['variants' => $cleaned]);
        }
    }

    /**
     * CHỨC NĂNG: Khai báo rule validate cho API tạo sản phẩm mới.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        $hasVariants = $this->boolean('has_variants');

        return [
            'name'                => ['required', 'string', 'max:191'],
            'slug'                => ['nullable', 'string', 'max:191'],
            'sku'                 => [
                Rule::requiredIf(! $hasVariants),
                'nullable',
                'string',
                'max:80',
                Rule::unique('products', 'sku')->whereNull('deleted_at'),
                Rule::unique('product_variants', 'sku'),
            ],
            'short_description'   => ['nullable', 'string', 'max:2000'],
            'description'         => ['nullable', 'string', 'max:50000'],
            'consultation_notes'  => ['nullable', 'string', 'max:10000'],
            'specifications'      => ['nullable', 'array', 'max:30'],
            'specifications.*.label' => ['nullable', 'string', 'max:120'],
            'specifications.*.value' => ['nullable', 'string', 'max:500'],
            'price'               => ['required', 'numeric', 'min:0'],
            'compare_at_price'    => ['nullable', 'numeric', 'min:0'],
            'unit'                => ['nullable', 'string', 'max:50'],
            'min_order_qty'       => ['sometimes', 'integer', 'min:1'],
            'stock_qty'           => ['nullable', 'integer', 'min:0'],
            'status'              => ['sometimes', Rule::in(array_column(ProductStatus::cases(), 'value'))],
            'has_variants'        => ['sometimes', 'boolean'],
            'is_featured'         => ['sometimes', 'boolean'],
            'sort_order'          => ['sometimes', 'integer'],
            'variants'            => [
                'nullable',
                'array',
                'max:50',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($this->boolean('has_variants') && (! is_array($value) || count($value) === 0)) {
                        $fail('Vui lòng thêm ít nhất 1 biến thể khi bật chế độ sản phẩm có biến thể.');
                    }
                },
            ],
            'variants.*.name'             => ['required', 'string', 'max:191'],
            'variants.*.sku'              => [
                'required',
                'string',
                'max:80',
                'distinct',
                Rule::unique('product_variants', 'sku'),
                Rule::unique('products', 'sku')->whereNull('deleted_at'),
            ],
            'variants.*.price'            => ['required', 'numeric', 'min:0'],
            'variants.*.compare_at_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.unit'             => ['nullable', 'string', 'max:50'],
            'variants.*.min_order_qty'    => ['sometimes', 'integer', 'min:1'],
            'variants.*.stock_qty'        => ['nullable', 'integer', 'min:0'],
            'variants.*.is_default'       => ['sometimes', 'boolean'],
            'variants.*.is_active'        => ['sometimes', 'boolean'],
            'variants.*.price_tiers'      => ['nullable', 'array', 'max:20'],
            'variants.*.price_tiers.*.min_qty' => ['required', 'integer', 'min:1'],
            'variants.*.price_tiers.*.max_qty' => ['nullable', 'integer', 'min:1'],
            'variants.*.price_tiers.*.price'   => ['required', 'numeric', 'min:0'],
            'variants.*.price_tiers.*.note'    => ['nullable', 'string', 'max:191'],
            'price_tiers'                 => ['nullable', 'array', 'max:20'],
            'price_tiers.*.min_qty'       => ['required', 'integer', 'min:1'],
            'price_tiers.*.max_qty'       => ['nullable', 'integer', 'min:1'],
            'price_tiers.*.price'         => ['required', 'numeric', 'min:0'],
            'price_tiers.*.note'          => ['nullable', 'string', 'max:191'],
            'categories'          => ['sometimes', 'array'],
            'categories.*'        => ['integer'],
            'new_categories'      => ['sometimes', 'array'],
            'new_categories.*'    => ['string', 'max:160'],
            'tags'                => ['sometimes', 'array'],
            'tags.*'              => ['integer'],
            'new_tags'            => ['sometimes', 'array'],
            'new_tags.*'          => ['string', 'max:120'],
            'thumbnail_media_id'  => [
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
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt cho form tạo sản phẩm.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    public function messages(): array
    {
        return [
            'name.required'              => 'Vui lòng nhập tên sản phẩm.',
            'name.max'                   => 'Tên sản phẩm tối đa 191 ký tự.',
            'sku.required'               => 'Vui lòng nhập mã SKU mặc định cho sản phẩm.',
            'sku.unique'                 => 'Mã SKU này đã tồn tại trong hệ thống.',
            'sku.max'                    => 'Mã SKU tối đa 80 ký tự.',
            'price.required'             => 'Vui lòng nhập giá bán sản phẩm.',
            'price.numeric'              => 'Giá bán phải là số hợp lệ.',
            'price.min'                  => 'Giá bán không được âm.',
            'min_order_qty.min'          => 'Số lượng đặt tối thiểu ít nhất là 1.',
            'variants.*.name.required'   => 'Vui lòng nhập tên cho tất cả biến thể.',
            'variants.*.sku.required'    => 'Vui lòng nhập mã SKU cho tất cả biến thể.',
            'variants.*.sku.distinct'    => 'Mã SKU giữa các biến thể không được trùng nhau.',
            'variants.*.sku.unique'      => 'Mã SKU biến thể đã tồn tại trong hệ thống.',
            'variants.*.price.required'  => 'Vui lòng nhập giá bán cho từng biến thể.',
            'price_tiers.*.min_qty.required' => 'Vui lòng nhập số lượng bắt đầu.',
            'price_tiers.*.min_qty.min'      => 'Số lượng bắt đầu phải từ 1 trở lên.',
            'price_tiers.*.max_qty.integer'  => 'Số lượng kết thúc phải là số nguyên.',
            'price_tiers.*.max_qty.min'      => 'Số lượng kết thúc phải từ 1 trở lên.',
            'price_tiers.*.price.required'   => 'Vui lòng nhập đơn giá cho từng khoảng số lượng.',
            'price_tiers.*.price.min'        => 'Đơn giá không được âm.',
            'variants.*.price_tiers.*.min_qty.required' => 'Vui lòng nhập số lượng bắt đầu cho SKU.',
            'variants.*.price_tiers.*.min_qty.min'      => 'Số lượng bắt đầu cho SKU phải từ 1 trở lên.',
            'variants.*.price_tiers.*.max_qty.integer'  => 'Số lượng kết thúc cho SKU phải là số nguyên.',
            'variants.*.price_tiers.*.max_qty.min'      => 'Số lượng kết thúc cho SKU phải từ 1 trở lên.',
            'variants.*.price_tiers.*.price.required'   => 'Vui lòng nhập đơn giá cho từng khoảng số lượng của SKU.',
            'variants.*.price_tiers.*.price.min'        => 'Đơn giá không được âm.',
            'thumbnail_media_id.exists'  => 'Ảnh đại diện không tồn tại hoặc không phải ảnh công khai.',
            'gallery_media_ids.max'      => 'Thư viện ảnh sản phẩm tối đa 12 tệp.',
            'gallery_media_ids.*.exists' => 'Tệp thư viện không tồn tại hoặc không phải media công khai.',
        ];
    }

    /**
     * CHỨC NĂNG: Chặn trùng giữa SKU biến thể và SKU mặc định của chính sản phẩm đang tạo.
     */
    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $validator->after(function (\Illuminate\Validation\Validator $v): void {
            // Kiểm tra `max_qty >= min_qty` và chặn chồng khoảng cho sản phẩm đơn lẻ.
            $productTiers = $this->input('price_tiers');
            if (is_array($productTiers)) {
                foreach (ProductPriceTier::findRangeOverlapErrors($productTiers) as $err) {
                    $v->errors()->add("price_tiers.{$err['index']}.{$err['field']}", $err['message']);
                }
            }

            $defaultSku = trim((string) $this->input('sku', ''));
            $variants = $this->input('variants');
            if (! is_array($variants)) {
                return;
            }

            foreach ($variants as $idx => $row) {
                $varSku = trim((string) ($row['sku'] ?? ''));
                if ($defaultSku !== '' && $varSku !== '' && strcasecmp($varSku, $defaultSku) === 0) {
                    $v->errors()->add("variants.{$idx}.sku", 'Mã SKU biến thể không được trùng với mã SKU mặc định của sản phẩm.');
                }

                // Kiểm tra `max_qty >= min_qty` và chặn chồng khoảng riêng trong từng biến thể SKU.
                $tiers = $row['price_tiers'] ?? null;
                if (is_array($tiers)) {
                    foreach (ProductPriceTier::findRangeOverlapErrors($tiers) as $err) {
                        $v->errors()->add("variants.{$idx}.price_tiers.{$err['index']}.{$err['field']}", $err['message']);
                    }
                }
            }
        });
    }
}
