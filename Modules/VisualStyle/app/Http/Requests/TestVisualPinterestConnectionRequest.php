<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra dữ liệu đầu vào khi kiểm tra kết nối Pinterest.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE: authorize(), rules().
 * =====================================================================
 */
class TestVisualPinterestConnectionRequest extends FormRequest
{
    /** CHỨC NĂNG: Luôn cho qua vì quyền đã được middleware của route kiểm tra. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Trả bộ luật kiểm tra dữ liệu.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'pinterest_auth_mode'             => ['nullable', 'string', 'in:oauth2,access_token'],
            'pinterest_app_id'                => ['nullable', 'string', 'max:190'],
            'pinterest_app_secret'            => ['nullable', 'string', 'max:500'],
            'pinterest_redirect_uri'          => ['nullable', 'string', 'url', 'max:500'],
            'pinterest_access_token'          => ['nullable', 'string', 'max:2500'],
            'pinterest_scopes'                => ['nullable', 'string', 'max:500'],
            'pinterest_include_secret_boards' => ['nullable', 'boolean'],
            'connect_token'                   => ['nullable', 'boolean'],
        ];
    }
}
