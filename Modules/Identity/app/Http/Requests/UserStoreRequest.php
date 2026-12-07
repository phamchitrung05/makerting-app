<?php

namespace Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate dữ liệu tạo mới tài khoản nhân sự
 * (`UserController::store`).
 * =====================================================================
 *
 * Kiểm tra tên, email duy nhất trên bảng `users`, mật khẩu tối thiểu 6 ký tự,
 * danh sách vai trò (`roles.*`) thuộc guard `admin` và danh sách nhóm kênh (`channel_group_ids.*`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép request đã qua `auth:sanctum` + `permission:users.manage`.
 * - rules(): trả về quy tắc validate dữ liệu tạo mới nhân sự.
 * - messages(): trả về thông báo lỗi tiếng Việt rõ ràng cho UI Admin.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP POST payload tạo tài khoản nhân sự nội bộ.
 * - OUTPUT: bool authorize và mảng rules/messages.
 * =====================================================================
 */
class UserStoreRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Xác nhận quyền gửi request tạo nhân sự (phân quyền qua middleware route).
     * INPUT: không. OUTPUT: bool (true).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Khai báo bộ quy tắc validate khi tạo mới tài khoản nhân sự.
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name'                => ['required', 'string', 'max:120'],
            'email'               => ['required', 'email', 'max:160', 'unique:users,email'],
            'password'            => ['required', 'string', 'min:6', 'max:100'],
            'roles'               => ['nullable', 'array'],
            'roles.*'             => ['string', Rule::exists('roles', 'name')->where('guard_name', 'admin')],
            'channel_group_ids'   => ['nullable', 'array'],
            'channel_group_ids.*' => ['integer', 'exists:channel_groups,id'],
        ];
    }

    /**
     * CHỨC NĂNG: Trả về thông báo lỗi tiếng Việt chuẩn hóa khi validate thất bại.
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required'     => 'Vui lòng nhập họ tên nhân sự.',
            'email.required'    => 'Vui lòng nhập địa chỉ email.',
            'email.email'       => 'Địa chỉ email không hợp lệ.',
            'email.unique'      => 'Email này đã được sử dụng cho tài khoản khác.',
            'password.required' => 'Vui lòng nhập mật khẩu khởi tạo.',
            'password.min'      => 'Mật khẩu phải có ít nhất 6 ký tự.',
        ];
    }
}
