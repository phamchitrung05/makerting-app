<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình chung module WritingStyle (Writing Profile).
 * =====================================================================
 *
 * Khai báo giới hạn nạp bài mẫu (`samples`), tải nội dung URL an toàn
 * chống SSRF (`url_fetch`), thông số chạy job phân tích DNA (`analysis`)
 * và Phòng thử Văn phong (`lab`).
 *
 * Định nghĩa toàn bộ 7 trục DNA + extra_fields + chỉ dẫn AI + cấu hình
 * widget UI nằm tập trung tại `config/dna_blueprint.php`
 * (`config('writingstyle.dna_blueprint')`) qua `DnaBlueprintService`.
 * =====================================================================
 */

return [
    'name' => 'WritingStyle',

    /* Phiên bản blueprint/prompt phục vụ trace trong analysis_meta_json. */
    'prompt_version' => (int) env('WRITING_STYLE_PROMPT_VERSION', 1),

    /* Giới hạn nạp và trích xuất bài mẫu nguồn. */
    'samples' => [
        'min_count'         => 1,
        'max_count'         => 5,
        'min_words_warning' => 80,
        'max_chars_per_sample' => 30000,
        'max_total_chars'   => 90000,
        'allowed_extensions' => ['txt', 'md', 'markdown', 'docx'],
        'max_file_bytes'    => 2 * 1024 * 1024, // 2 MB
    ],

    /* Cấu hình tải bài mẫu từ URL (bắt buộc chặn private/loopback IP chống SSRF). */
    'url_fetch' => [
        'timeout_seconds'   => 12,
        'max_bytes'         => 2 * 1024 * 1024,
        'max_redirects'     => 3,
        'user_agent'        => 'MakertingApp-WritingStyleBot/1.0',
    ],

    /* Cấu hình chạy nền giải mã DNA & Phòng thử Văn phong qua queue `ai-agent`. */
    'analysis' => [
        'queue'             => env('WRITING_STYLE_QUEUE', 'ai-agent'),
        'max_context_chars' => 95000,
        'job' => [
            'timeout' => 300,
            'tries'   => 2,
        ],
    ],

    'lab' => [
        'default_content_type' => 'social_post',
        'default_length_min'   => 120,
        'default_length_max'   => 260,
    ],
];
