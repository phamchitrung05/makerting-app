<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình hàng đợi, giới hạn và model đọc ý định Workflow.
 * CÁC HÀM/METHOD TRONG FILE: Không có; trả mảng cấu hình.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): biến môi trường → cấu hình aiworkflow.
 * =====================================================================
 */
return [
    'name' => 'AiWorkflow',

    /* Model nhẹ/nhanh; để null sẽ dùng model structured mặc định của CoreAi. */
    'intent_classifier' => [
        'provider_key' => env('AI_WORKFLOW_INTENT_PROVIDER'),
        'model_id'     => env('AI_WORKFLOW_INTENT_MODEL'),
        'timeout'      => (int) env('AI_WORKFLOW_INTENT_TIMEOUT', 12),
    ],

    /*
     | Hàng đợi chuyên biệt cho các job tiến triển đồ thị và nhắc khách timeout.
     */
    'queue' => env('AI_WORKFLOW_QUEUE', 'ai-agent'),

    /*
     | Giới hạn số node chạy liên tiếp trong 1 lượt tick để chống vòng lặp vô hạn.
     */
    'max_steps_per_tick' => (int) env('AI_WORKFLOW_MAX_STEPS_PER_TICK', 15),

    /*
     | Khung giờ yên tĩnh mặc định khi dời lịch nhắc khách tự động (`HH:MM`).
     */
    'quiet_hours' => [
        'enabled'      => true,
        'start'        => '22:00',
        'end'          => '08:00',
        'resume_after' => '08:05',
        'timezone'     => env('AI_WORKFLOW_TIMEZONE', 'Asia/Ho_Chi_Minh'),
    ],

    /*
     | Số lần nhắc tối đa mặc định trên mỗi chặng chờ phản hồi.
     */
    'default_max_reminders' => 1,

    /*
     | Thời gian chờ mặc định (giây) nếu node không khai báo riêng (2 giờ).
     */
    'default_timeout_seconds' => 7200,
];
