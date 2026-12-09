<?php

namespace Modules\Customer\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Customer\Enums\CustomerSource;
use Modules\Customer\Enums\CustomerStatus;
use Modules\Customer\Enums\CustomerType;
use Modules\Customer\Models\Customer;
use Modules\Media\Models\MediaAsset;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu cập nhật khách hàng (`PUT/PATCH /customers/{id}`).
 * =====================================================================
 *
 * Hỗ trợ cập nhật toàn phần hoặc từng phần (`sometimes`), kiểm tra trùng
 * mã `code` bỏ qua chính bản ghi hiện tại và kiểm tra loại `MediaAsset`
 * khi gắn ảnh đại diện.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép qua sau middleware quyền route.
 * - rules(): luật validate cập nhật khách hàng.
 * - after(): kiểm tra `avatar_media_id` phải là `image`.
 * - messages(): thông báo lỗi tiếng Việt.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP payload `PUT/PATCH /api/v1/admin/customer/customers/{customer}`.
 * - OUTPUT: mảng dữ liệu hợp lệ hoặc `422 ValidationException`.
 * =====================================================================
 */
class UpdateCustomerRequest extends FormRequest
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
     * CHỨC NĂNG: Khai báo luật validate cập nhật hồ sơ khách hàng.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        $customerParam = $this->route('customer');
        $customerId = $customerParam instanceof Customer ? $customerParam->getKey() : (int) $customerParam;

        return [
            'code'              => [
                'sometimes',
                'nullable',
                'string',
                'max:32',
                'regex:/^[A-Za-z0-9_-]+$/',
                Rule::unique('customers', 'code')->ignore($customerId),
            ],
            'customer_type'     => ['sometimes', 'string', Rule::in(CustomerType::values())],
            'name'              => ['sometimes', 'required', 'string', 'max:160'],
            'company_name'      => ['sometimes', 'nullable', 'string', 'max:200'],
            'tax_code'          => ['sometimes', 'nullable', 'string', 'max:32'],
            'phone'             => ['sometimes', 'nullable', 'string', 'max:32'],
            'email'             => ['sometimes', 'nullable', 'email:rfc', 'max:160'],
            'address'           => ['sometimes', 'nullable', 'string', 'max:1000'],
            'city'              => ['sometimes', 'nullable', 'string', 'max:120'],
            'source'            => ['sometimes', 'string', Rule::in(CustomerSource::values())],
            'status'            => ['sometimes', 'string', Rule::in(CustomerStatus::values())],
            'gender'            => ['sometimes', 'nullable', 'string', Rule::in(['male', 'female', 'other'])],
            'birthday'          => ['sometimes', 'nullable', 'date'],
            'assigned_user_id'  => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'channel_group_id'  => ['sometimes', 'nullable', 'integer', 'exists:channel_groups,id'],
            'avatar_media_id'   => ['sometimes', 'nullable', 'integer', 'exists:media_assets,id'],
            'notes'             => ['sometimes', 'nullable', 'string', 'max:5000'],
            'metadata_json'     => ['sometimes', 'nullable', 'array'],
            'last_contacted_at' => ['sometimes', 'nullable', 'date'],
            'category_ids'      => ['sometimes', 'array'],
            'category_ids.*'    => ['integer', 'exists:categories,id'],
            'new_categories'    => ['sometimes', 'array'],
            'new_categories.*'  => ['string', 'max:100'],
            'tag_ids'           => ['sometimes', 'array'],
            'tag_ids.*'         => ['integer', 'exists:tags,id'],
            'new_tags'          => ['sometimes', 'array'],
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
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt cho cập nhật khách hàng.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    public function messages(): array
    {
        return [
            'name.required'          => 'Tên khách hàng không được để trống.',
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
