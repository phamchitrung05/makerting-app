<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Schema Settings cho nhóm 'pinterest'
 * (Tab "Pinterest & Chất liệu" trong Cài đặt hệ thống — chuẩn hóa giống
 * nhóm 'storage' Google Drive của module Media).
 * =====================================================================
 */
return [
    'group'       => 'pinterest',
    'label'       => 'Pinterest & Kho Chất liệu',
    'description' => 'Cấu hình Pinterest API v5 (OAuth 2.0 App Key hoặc Access Token), đồng bộ Board cá nhân và Secret Board.',
    'fields'      => [
        'pinterest_enabled' => [
            'type'        => 'boolean',
            'default'     => false,
            'rules'       => ['sometimes', 'required', 'boolean'],
            'label'       => 'Kích hoạt tích hợp Pinterest',
            'description' => 'Bật/tắt đồng bộ Board & Pin cá nhân từ Pinterest API v5 vào Kho Chất liệu Thiết kế.',
            'public'      => false,
            'ai_readable' => false,
            'secret'      => false,
        ],
        'pinterest_auth_mode' => [
            'type'        => 'select',
            'default'     => 'oauth2',
            'rules'       => ['sometimes', 'required', 'string'],
            'options'     => ['oauth2', 'access_token'],
            'label'       => 'Phương thức xác thực Pinterest',
            'description' => 'Chọn OAuth 2.0 (App ID + App Secret, tự gia hạn Refresh Token) hoặc Access Token trực tiếp.',
            'public'      => false,
            'ai_readable' => false,
            'secret'      => false,
        ],
        'pinterest_app_id' => [
            'type'        => 'string',
            'default'     => null,
            'rules'       => ['nullable', 'string', 'max:190'],
            'label'       => 'Pinterest App ID',
            'description' => 'App ID lấy từ trang quản trị developers.pinterest.com.',
            'public'      => false,
            'ai_readable' => false,
            'secret'      => false,
        ],
        'pinterest_app_secret' => [
            'type'        => 'string',
            'default'     => null,
            'rules'       => ['nullable', 'string', 'max:500'],
            'label'       => 'Pinterest App Secret',
            'description' => 'App Secret tương ứng với App ID (lưu mã hóa DB).',
            'public'      => false,
            'ai_readable' => false,
            'secret'      => true,
        ],
        'pinterest_redirect_uri' => [
            'type'        => 'string',
            'default'     => null,
            'rules'       => ['nullable', 'string', 'url', 'max:500'],
            'label'       => 'OAuth Redirect URI (tùy chọn)',
            'description' => 'Để trống để dùng URL callback mặc định của hệ thống; khai báo trùng khớp trong Pinterest App.',
            'public'      => false,
            'ai_readable' => false,
            'secret'      => false,
        ],
        'pinterest_access_token' => [
            'type'        => 'string',
            'default'     => null,
            'rules'       => ['nullable', 'string', 'max:2500'],
            'label'       => 'Pinterest Personal Access Token',
            'description' => 'Token cấp trực tiếp trên Pinterest Developer Portal khi chọn chế độ Access Token (lưu mã hóa DB).',
            'public'      => false,
            'ai_readable' => false,
            'secret'      => true,
        ],
        'pinterest_scopes' => [
            'type'        => 'string',
            'default'     => 'user_accounts:read,boards:read,boards:read_secret,pins:read,pins:read_secret',
            'rules'       => ['sometimes', 'required', 'string', 'max:500'],
            'label'       => 'Quyền truy cập OAuth (Scopes)',
            'description' => 'Danh sách quyền yêu cầu khi kết nối OAuth 2.0 (cách nhau bằng dấu phẩy).',
            'public'      => false,
            'ai_readable' => false,
            'secret'      => false,
        ],
        'pinterest_sync_max_pins' => [
            'type'        => 'integer',
            'default'     => 120,
            'rules'       => ['sometimes', 'required', 'integer', 'min:10', 'max:300'],
            'label'       => 'Số Pin tối đa mỗi lần đồng bộ Board',
            'description' => 'Giới hạn số lượng Pin mới kéo về trong 1 lượt bấm Đồng bộ (chế độ 0đ LLM).',
            'public'      => false,
            'ai_readable' => false,
            'secret'      => false,
        ],
        'pinterest_include_secret_boards' => [
            'type'        => 'boolean',
            'default'     => true,
            'rules'       => ['sometimes', 'required', 'boolean'],
            'label'       => 'Đọc cả Board bí mật (Secret Boards)',
            'description' => 'Cho phép liệt kê và đồng bộ cả các Board riêng tư (SECRET / PROTECTED) của tài khoản.',
            'public'      => false,
            'ai_readable' => false,
            'secret'      => false,
        ],
    ],
];
