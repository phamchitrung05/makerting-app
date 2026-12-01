<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình module TaskCenter.
 * =====================================================================
 * - telegram.bot_token / chat_id : cấu hình gửi cảnh báo Telegram.
 * - poll_interval_ms             : chu kỳ popup polling active tasks.
 * =====================================================================
 */
return [
    'name' => 'TaskCenter',

    // Múi giờ chuẩn dùng cho reset bảng theo dõi tiến trình theo ngày mới.
    'timezone' => env('TASK_CENTER_TIMEZONE', 'Asia/Ho_Chi_Minh'),

    // Cấu hình Telegram Bot cho cảnh báo hệ thống.
    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_CHAT_ID'),
    ],

    // Chu kỳ polling mặc định (ms) trên giao diện Admin.
    'poll_interval_ms' => (int) env('TASK_CENTER_POLL_MS', 5000),

    // Cấu hình bảng dialog theo dõi tiến trình trong ngày.
    'dialog' => [
        'limit' => (int) env('TASK_CENTER_DIALOG_LIMIT', 50),
        'poll_interval_ms' => (int) env('TASK_CENTER_POLL_MS', 4000),
    ],

    // Quy tắc chuẩn hóa phân loại tiến trình thuộc nhóm AI ('ai') hay thường ('normal').
    'categories' => [
        'ai' => [
            'modules' => ['aiagentstudio', 'coreai', 'visualstyle', 'writingstyle'],
            'task_type_prefixes' => ['ai'],
            'task_type_contains' => ['.analyze'],
            'meta_keys' => ['agent_code', 'execution_id', 'ai_run_id'],
        ],
    ],
];
