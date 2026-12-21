<?php

namespace Modules\Customer\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Media\Models\MediaAsset;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu đầu vào khi cập nhật khách hàng.
 * =====================================================================
 *
 * Cho phép cập nhật từng phần hoặc toàn bộ các trường của bảng `customers`:
 * `name`, `phone`, `address`, `note`, `is_active`, `last_order`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép khi user đã đăng nhập.
 * - rules(): quy tắc validate tương thích cập nhật từng phần (`sometimes`).
 * - messages(): thông báo lỗi tiếng Việt đồng bộ với StoreCustomerRequest.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP PUT/PATCH payload cập nhật khách hàng.
 * - OUTPUT: Mảng dữ liệu đã validate qua `$request->validated()`.
 * =====================================================================
 */
class UpdateCustomerRequest extends FormRequest
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra quyền gửi request (ủy quyền chi tiết ở middleware).
     * =====================================================================
     *
     * INPUT: không. OUTPUT: bool. SIDE EFFECT: không.
     * =====================================================================
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo rule validate cập nhật thông tin khách hàng.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     * =====================================================================
     */
    public function rules(): array
    {
        return [
            'name'            => ['sometimes', 'required', 'string', 'max:191'],
            'brand_name'      => ['sometimes', 'nullable', 'string', 'max:191'],
            'phone'           => ['sometimes', 'nullable', 'string', 'max:30'],
            'address'    => ['sometimes', 'nullable', 'string', 'max:5000'],
            'note'       => ['sometimes', 'nullable', 'string', 'max:10000'],
            'is_active'       => ['sometimes', 'boolean'],
            'last_order'      => ['sometimes', 'nullable', 'date'],
            'avatar_media_id' => ['sometimes', 'nullable', 'integer', Rule::exists('media_assets', 'id')->where('kind', MediaAsset::KIND_IMAGE)],
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt cho form cập nhật khách hàng.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     * =====================================================================
     */
    public function messages(): array
    {
        return [
            'name.required'           => 'Vui lòng nhập tên khách hàng.',
            'name.max'                => 'Tên khách hàng không được vượt quá 191 ký tự.',
            'brand_name.max'          => 'Thương hiệu / tên quán không được vượt quá 191 ký tự.',
            'phone.max'               => 'Số điện thoại không được vượt quá 30 ký tự.',
            'address.max'       => 'Địa chỉ không được vượt quá 5000 ký tự.',
            'note.max'          => 'Ghi chú không được vượt quá 10000 ký tự.',
            'is_active.boolean'       => 'Trạng thái hoạt động không hợp lệ.',
            'last_order.date'         => 'Thời gian đơn hàng gần nhất không đúng định dạng ngày giờ.',
            'avatar_media_id.integer' => 'Mã ảnh đại diện không hợp lệ.',
            'avatar_media_id.exists'  => 'Ảnh đại diện không tồn tại hoặc không phải tệp hình ảnh.',
        ];
    }
}
