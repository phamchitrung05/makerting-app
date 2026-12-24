<?php

return [
    'name' => 'AiWorkflow',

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
