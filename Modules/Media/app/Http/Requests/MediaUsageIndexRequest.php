<?php

namespace Modules\Media\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate query params khi lấy danh sách media usages.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize() : Cho phép request đi qua (middleware permission:media.view đã kiểm tra).
 * - rules()     : Validate linkable_type, linkable_id và slot.
 * =====================================================================
 */
class MediaUsageIndexRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép request đi qua lớp FormRequest.
     * INPUT: không.
     * OUTPUT: bool.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Khai báo quy tắc validate cho query tra cứu usages của model theo slot.
     * INPUT: không.
     * OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        return [
            'linkable_type' => ['required', 'string', 'max:64'],
            'linkable_id' => ['required', 'integer'],
            'slot' => ['required', 'string', 'max:80'],
        ];
    }
}
