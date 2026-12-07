<?php

namespace Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate dữ liệu cập nhật tài khoản nhân sự
 * (`UserController::update`).
 * =====================================================================
 *
 * Hỗ trợ cập nhật từng phần (`sometimes`) họ tên, email (bỏ qua chính bản ghi hiện tại),
 * mật khẩu tùy chọn (để trống nếu giữ nguyên), vai trò (`roles.*`) và nhóm kênh (`channel_group_ids.*`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép request đã qua `auth:sanctum` + `permission:users.manage`.
 * - rules(): trả về quy tắc validate dữ liệu cập nhật nhân sự.
 * - messages(): thông báo lỗi tiếng Việt.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP PUT/PATCH payload cập nhật nhân sự theo route parameter `user`.
 * - OUTPUT: bool authorize và mảng rules/messages.
 * =====================================================================
 */
class UserUpdateRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Xác nhận quyền gửi request cập nhật nhân sự.
     * INPUT: không. OUTPUT: bool (true).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Khai báo bộ quy tắc validate cập nhật thông tin nhân sự.
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $routeUser = $this->route('user');
        $userId = is_object($routeUser) ? $routeUser->id : (int) $routeUser;

        return [
            'name'                => ['sometimes', 'required', 'string', 'max:120'],
            'email'               => ['sometimes', 'required', 'email', 'max:160', Rule::unique('users', 'email')->ignore($userId)],
            'password'            => ['nullable', 'string', 'min:6', 'max:100'],
            'roles'               => ['sometimes', 'array'],
            'roles.*'             => ['string', Rule::exists('roles', 'name')->where('guard_name', 'admin')],
            'channel_group_ids'   => ['sometimes', 'array'],
            'channel_group_ids.*' => ['integer', 'exists:channel_groups,id'],
        ];
    }

    /**
     * CHỨC NĂNG: Trả về thông báo lỗi tiếng Việt khi cập nhật nhân sự thất bại.
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Họ tên không được để trống.',
            'email.email'   => 'Địa chỉ email không hợp lệ.',
            'email.unique'  => 'Email này đã thuộc về tài khoản khác.',
            'password.min'  => 'Mật khẩu mới phải có ít nhất 6 ký tự.',
        ];
    }
}
