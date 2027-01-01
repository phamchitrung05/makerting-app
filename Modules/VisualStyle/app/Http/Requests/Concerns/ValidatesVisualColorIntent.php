<?php

namespace Modules\VisualStyle\Http\Requests\Concerns;

use Illuminate\Validation\Rule;
use Modules\VisualStyle\DTOs\VisualColorIntentDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dùng chung quy tắc kiểm tra màu nhân viên xác nhận.
 * CÁC HÀM/METHOD TRONG FILE:
 * - colorIntentRules(): giới hạn các danh sách, vai trò và mã.
 * - messages(): báo lỗi bằng tiếng Việt.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ghi đè gửi từ API và phạm vi của từng endpoint.
 * - OUTPUT: Quy tắc và thông báo xác thực.
 * =====================================================================
 */
trait ValidatesVisualColorIntent
{
    /** CHỨC NĂNG: Giữ khóa cũ khi phối và tìm mẫu. INPUT: Có giới hạn riêng màu không. OUTPUT: Rules. */
    private function colorIntentRules(bool $onlyIntent = false): array
    {
        $key = 'overrides.color_intent';
        $hex = ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/D'];
        $role = Rule::in(VisualColorIntentDto::ROLES);
        $name = ['nullable', 'string', 'max:40'];

        return [
            'overrides' => ['nullable', $onlyIntent ? 'array:color_intent' : 'array'],
            ...($onlyIntent ? [] : ['overrides.*' => ['nullable']]),
            $key => ['array:roles,avoid,questions,source'],
            "$key.source" => ['string', 'in:keywords,ai,staff'],
            "$key.roles" => ['array', 'list', 'max:8'],
            "$key.roles.*" => ['array:role,hex,name'],
            "$key.roles.*.role" => ['bail', 'required', 'string', $role, function ($attribute, $value, $fail, $validator) {
                // Kiểm tra riêng vì distinct không cho lặp cả màu nhấn. Đọc từ validator vì tool AI dùng rules() ngoài HTTP.
                $roles = array_column((array) data_get($validator->getData(), 'overrides.color_intent.roles'), 'role');
                if ($value !== 'accent' && count(array_keys($roles, $value, true)) > 1) {
                    $fail('Chỉ vai trò màu nhấn được lặp lại.');
                }
            }],
            "$key.roles.*.hex" => $hex,
            "$key.roles.*.name" => $name,
            "$key.avoid" => ['array', 'list', 'max:8'],
            "$key.avoid.*" => ['array:role,hex,name'],
            "$key.avoid.*.role" => ['nullable', 'string', $role],
            "$key.avoid.*.hex" => $hex,
            "$key.avoid.*.name" => $name,
            "$key.questions" => ['array', 'list', 'max:5'],
            "$key.questions.*" => ['required', 'string', 'max:200'],
        ];
    }

    /** CHỨC NĂNG: Giải thích lỗi nhập màu. INPUT: Không. OUTPUT: Thông báo theo trường. */
    public function messages(): array
    {
        $messages = [
            'overrides.array' => 'Dữ liệu ghi đè không đúng cấu trúc hoặc chứa khóa không được phép.',
            'overrides.color_intent.array' => 'Yêu cầu màu không đúng cấu trúc.',
            'overrides.color_intent.source.string' => 'Nguồn màu phải là chuỗi.',
            'overrides.color_intent.source.in' => 'Nguồn màu không hợp lệ.',
            'overrides.color_intent.questions.*.required' => 'Vui lòng nhập câu hỏi.',
            'overrides.color_intent.questions.*.string' => 'Câu hỏi phải là chuỗi.',
            'overrides.color_intent.questions.*.max' => 'Câu hỏi không được quá 200 ký tự.',
        ];
        foreach (['roles', 'avoid', 'questions'] as $list) {
            $key = "overrides.color_intent.$list";
            $messages["$key.array"] = $messages["$key.list"] = 'Vui lòng gửi đúng dạng danh sách.';
            $messages["$key.max"] = 'Danh sách không được quá :max mục.';
            if ($list === 'questions') {
                continue;
            }
            $messages["$key.*.array"] = 'Mục màu không đúng cấu trúc.';
            $messages["$key.*.role.required"] = 'Vui lòng chọn vai trò màu.';
            $messages["$key.*.role.in"] = $messages["$key.*.role.string"] = 'Vai trò màu không hợp lệ.';
            $messages["$key.*.hex.required"] = 'Vui lòng nhập mã màu.';
            $messages["$key.*.hex.regex"] = $messages["$key.*.hex.string"] = 'Mã màu phải có dạng #RRGGBB.';
            $messages["$key.*.name.string"] = 'Tên màu phải là chuỗi.';
            $messages["$key.*.name.max"] = 'Tên màu không được quá 40 ký tự.';
        }

        return $messages;
    }
}
