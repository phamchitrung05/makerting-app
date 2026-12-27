<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình vận hành hệ thống Skill của `AiAgentStudio`.
 * =====================================================================
 *
 * Truy cập qua `config('aiagentstudio.skills.*')`.
 *
 * - `enforcement_mode`:
 *   - `'warn'`    : mặc định giai đoạn chuyển đổi — vẫn nạp Skill như cũ
 *                   nhưng ghi log cảnh báo khi thiếu Tool/Resource bắt buộc.
 *   - `'enforce'` : chặn không nạp các Skill `disabled`/`blocked` vào prompt
 *                   (tiết kiệm token & tránh LLM gọi Tool ngoài quyền).
 * - `max_skills_per_run`: trần số Skill nạp tối đa cho mỗi lượt chạy Agent.
 * - `allowed_conditions`: danh sách mã điều kiện (`when`) hợp lệ cho nhánh
 *   `tools.conditional` (tuyệt đối không dùng `eval`).
 * =====================================================================
 */
return [
    'enforcement_mode'   => (string) env('AI_SKILLS_ENFORCEMENT_MODE', 'warn'),
    'max_skills_per_run' => (int) env('AI_SKILLS_MAX_PER_RUN', 10),
    'allowed_conditions' => [
        'auto_generate_image_enabled',
        'discount_requested',
        'is_group_chat',
        'allow_knowledge_write',
    ],
];
