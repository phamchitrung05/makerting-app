<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình module OmniInbox (Live Chat & Đa nền tảng).
 * =====================================================================
 *
 * Khai báo queue gửi tin outbound, cấu hình mặc định Facebook Graph API,
 * khoảng thời gian tạm dừng AI khi nhân viên trực tiếp trả lời và ngưỡng
 * làm mới token trước hạn.
 * =====================================================================
 */

return [
    'name' => 'OmniInbox',

    'queues' => [
        'outbound' => env('OMNI_INBOX_OUTBOUND_QUEUE', 'inbox-outbound'),
        'ai'       => env('OMNI_INBOX_AI_QUEUE', 'ai-agent'),
    ],

    'defaults' => [
        'debounce_seconds'    => (int) env('OMNI_INBOX_DEBOUNCE_SECONDS', 4),
        'human_pause_minutes' => (int) env('OMNI_INBOX_HUMAN_PAUSE_MINUTES', 30),
        'rate_limit_per_min'  => (int) env('OMNI_INBOX_RATE_LIMIT_PER_MIN', 30),
    ],

    'ai' => [
        'timeout_seconds' => (int) env('OMNI_INBOX_AI_TIMEOUT_SECONDS', 45),
    ],

    'facebook' => [
        'graph_version' => env('OMNI_INBOX_FB_GRAPH_VERSION', 'v21.0'),
        'graph_base_url' => env('OMNI_INBOX_FB_GRAPH_BASE', 'https://graph.facebook.com'),
        'timeout_seconds' => 15,
        'reply_window_hours' => 24,
    ],

    'zalo_oa' => [
        'api_base_url' => env('OMNI_INBOX_ZALO_API_BASE', 'https://openapi.zalo.me'),
        'oauth_base_url' => env('OMNI_INBOX_ZALO_OAUTH_BASE', 'https://oauth.zaloapp.com'),
        'timeout_seconds' => 15,
        'free_window_hours' => 48,
        'max_window_days' => 7,
    ],
];
