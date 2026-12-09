<?php

namespace Modules\Customer\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Customer\Enums\CustomerSource;
use Modules\Customer\Enums\CustomerStatus;
use Modules\Customer\Enums\CustomerType;
use Modules\Media\Models\MediaAsset;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu tạo mới hồ sơ khách hàng (`POST /customers`).
 * =====================================================================
 *
 * Kiểm tra mã khách hàng duy nhất, phân loại cá nhân/doanh nghiệp, SĐT,
 * email, nguồn khách, trạng thái CRM, nhân viên/nhóm kênh phụ trách, ảnh
 * đại diện (bắt buộc loại image) và taxonomy (`category_ids`, `tag_ids`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép request đi qua sau middleware kiểm tra quyền.
 * - rules(): luật validate đầu vào tạo mới khách hàng.
 * - after(): kiểm tra loại `MediaAsset` cho `avatar_media_id` và thông tin doanh nghiệp.
 * - messages(): thông báo lỗi tiếng Việt thân thiện.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP payload `POST /api/v1/admin/customer/customers`.
 * - OUTPUT: mảng dữ liệu hợp lệ hoặc `422 ValidationException`.
 * =====================================================================
 */
class StoreCustomerRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép request đi tiếp (quyền đã kiểm tra tại middleware route).
     * INPUT: không. OUTPUT: bool.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Khai báo luật validate cho payload tạo mới khách hàng.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        return [
            'code'              => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/', 'unique:customers,code'],
            'customer_type'     => ['nullable', 'string', Rule::in(CustomerType::values())],
            'name'              => ['required', 'string', 'max:160'],
            'company_name'      => ['nullable', 'string', 'max:200'],
            'tax_code'          => ['nullable', 'string', 'max:32'],
            'phone'             => ['nullable', 'string', 'max:32'],
            'email'             => ['nullable', 'email:rfc', 'max:160'],
            'address'           => ['nullable', 'string', 'max:1000'],
            'city'              => ['nullable', 'string', 'max:120'],
            'source'            => ['nullable', 'string', Rule::in(CustomerSource::values())],
            'status'            => ['nullable', 'string', Rule::in(CustomerStatus::values())],
            'gender'            => ['nullable', 'string', Rule::in(['male', 'female', 'other'])],
            'birthday'          => ['nullable', 'date'],
            'assigned_user_id'  => ['nullable', 'integer', 'exists:users,id'],
            'channel_group_id'  => ['nullable', 'integer', 'exists:channel_groups,id'],
            'avatar_media_id'   => ['nullable', 'integer', 'exists:media_assets,id'],
            'notes'             => ['nullable', 'string', 'max:5000'],
            'metadata_json'     => ['nullable', 'array'],
            'last_contacted_at' => ['nullable', 'date'],
            'category_ids'      => ['nullable', 'array'],
            'category_ids.*'    => ['integer', 'exists:categories,id'],
            'new_categories'    => ['nullable', 'array'],
            'new_categories.*'  => ['string', 'max:100'],
            'tag_ids'           => ['nullable', 'array'],
            'tag_ids.*'         => ['integer', 'exists:tags,id'],
            'new_tags'          => ['nullable', 'array'],
            'new_tags.*'        => ['string', 'max:100'],
        ];
    }

    /**
     * CHỨC NĂNG: Validate bổ sung `avatar_media_id` phải thuộc loại hình ảnh.
     * INPUT: không. OUTPUT: array<int, callable>.
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $validator->errors()->has('avatar_media_id') && $this->filled('avatar_media_id')) {
                    $asset = MediaAsset::query()->find((int) $this->input('avatar_media_id'));
                    if ($asset !== null && $asset->kind !== MediaAsset::KIND_IMAGE) {
                        $validator->errors()->add('avatar_media_id', 'Ảnh đại diện khách hàng phải thuộc loại hình ảnh.');
                    }
                }
            },
        ];
    }

    /**
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt cho các trường dữ liệu khách hàng.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    public function messages(): array
    {
        return [
            'name.required'          => 'Vui lòng nhập tên khách hàng.',
            'code.unique'            => 'Mã khách hàng đã tồn tại trong hệ thống.',
            'code.regex'             => 'Mã khách hàng chỉ được chứa chữ cái, số, dấu gạch ngang hoặc gạch dưới.',
            'email.email'            => 'Địa chỉ email không đúng định dạng.',
            'customer_type.in'       => 'Loại khách hàng không hợp lệ.',
            'source.in'              => 'Nguồn khách hàng không hợp lệ.',
            'status.in'              => 'Trạng thái khách hàng không hợp lệ.',
            'assigned_user_id.exists'=> 'Nhân viên phụ trách không tồn tại.',
            'channel_group_id.exists'=> 'Nhóm kênh không tồn tại.',
            'avatar_media_id.exists' => 'Ảnh đại diện không tồn tại trong thư viện Media.',
        ];
    }
}
