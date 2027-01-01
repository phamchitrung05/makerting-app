<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình chung module VisualStyle.
 * =====================================================================
 * Khai báo danh mục 5 nhóm DNA (`dna_sections`), gợi ý quy tắc chủ thể
 * (`subject_rule_suggestions`), cùng cấu hình giải mã Vision AI (`analysis`).
 *
 * Tỷ lệ khung hình (`aspect_ratios`) được đọc tập trung từ module Media
 * (`config('media.aspect_ratios')`) qua `MediaMetadataHelper`.
 *
 * Định nghĩa chi tiết từng field của 5 nhóm DNA nằm tách riêng trong
 * `config/dna_field.php` (`config('visualstyle.dna_field')`). Phần prompt
 * hệ thống AI (`visual_style.dna_analyzer`, `visual_style.art_director`) được
 * quản lý tập trung tại `Modules/AiAgentStudio`.
 * CÁC HÀM/METHOD TRONG FILE: Không có.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Biến môi trường và giá trị mặc định.
 * - OUTPUT: Cấu hình VisualStyle, gồm giới hạn giải mã lại mỗi lô, đọc màu và bộ nhớ đệm.
 * =====================================================================
 */

return [
    'name' => 'VisualStyle',

    'palette' => [
        // Bỏ màu dưới ngưỡng diện tích này trước khi dò viền và gán vai trò trên ảnh.
        'min_area_ratio' => 0.01,
        // Loại bảng ảnh nếu một màu phụ hoặc nhấn khách tránh đạt ngưỡng này.
        'avoid_area_ratio' => 0.10,
    ],

    /* Đọc ý màu theo yêu cầu, để trống nhà cung cấp và model để CoreAi tự chọn. */
    'color_intent' => [
        'enabled' => (bool) env('VISUAL_STYLE_COLOR_INTENT_ENABLED', true),
        'provider_key' => env('VISUAL_STYLE_COLOR_INTENT_PROVIDER', ''),
        'model_id' => env('VISUAL_STYLE_COLOR_INTENT_MODEL', ''),
        'timeout' => (int) env('VISUAL_STYLE_COLOR_INTENT_TIMEOUT', 12),
        'max_tokens' => (int) env('VISUAL_STYLE_COLOR_INTENT_MAX_TOKENS', 700),
        'cache_minutes' => (int) env('VISUAL_STYLE_COLOR_INTENT_CACHE_MINUTES', 1440),
        'max_chars' => (int) env('VISUAL_STYLE_COLOR_INTENT_MAX_CHARS', 1000),
    ],

    /* Phiên bản schema DNA trả về trong API `/styles/options` (giữ v1 tương thích). */
    'prompt_version' => (int) env('VISUAL_STYLE_PROMPT_VERSION', 1),

    /* Phiên bản schema V2 (8 DNA + Preset + Subject Rules theo vai trò). */
    'v2_schema_version' => '2.0',

    /* ---------------------------------------------------------------------
     * 5 NHÓM DNA BẮT BUỘC CŨ — định nghĩa chi tiết từng field nằm tại
     * config/dna_field.php (`config('visualstyle.dna_field')`).
     * --------------------------------------------------------------------- */
    'dna_sections' => [
        'composition',
        'camera',
        'lighting',
        'environment',
        'color_mood',
    ],

    /* ---------------------------------------------------------------------
     * 8 NHÓM DNA V2 — chi tiết mở rộng nằm tại config/dna_v2.php.
     * --------------------------------------------------------------------- */
    'dna_sections_v2' => [
        'composition',
        'camera',
        'lighting',
        'environment',
        'color_mood',
        'typography',
        'illustration',
        'decoration',
    ],

    /* ---------------------------------------------------------------------
     * GỢI Ý NHANH CHO TAB QUY TẮC CHỦ THỂ (tiếng Việt — trả qua /styles/options).
     * --------------------------------------------------------------------- */
    'subject_rule_suggestions' => [
        'preserve' => [
            'Giữ rõ logo',
            'Giữ nét khuôn mặt',
            'Giữ đúng dáng sản phẩm',
            'Chữ sắc nét',
            'Màu sắc thương hiệu',
            'Chất liệu bề mặt',
        ],
        'forbidden' => [
            'Không watermark',
            'Không biến dạng bàn tay',
            'Không thừa ngón tay',
            'Không chữ lỗi hoặc mờ',
            'Không nền rối',
            'Không da nhựa giả tạo',
        ],
    ],

    /* ---------------------------------------------------------------------
     * GỢI Ý GÓC CHỤP MẶC ĐỊNH THEO KÊNH đã tách sang config/shot_presets.php
     * (`config('visualstyle.shot_presets')`).
     * --------------------------------------------------------------------- */

    /* Giới hạn kích thước ảnh tham chiếu và context nạp vào Vision Agent. */
    'analysis' => [
        'queue'               => env('VISUAL_STYLE_QUEUE', 'ai-agent'),
        'reanalyze_max_batch' => (int) env('VISUAL_STYLE_REANALYZE_MAX_BATCH', 100),
        'max_reference_bytes' => 8 * 1024 * 1024, // 8 MB
        'max_context_chars'   => 40000,           // giới hạn ký tự đầu vào Agent
        'retention_days'      => 0,               // dna lưu vĩnh viễn trên visual_styles
        'job' => [
            'timeout' => 300,
            'tries'   => 2,
        ],
    ],

    /* Cấu hình mặc định khi tạo tài nguyên hiển thị cho Visual Style. */
    'generation' => [
        'folder'         => 'root',
        'dna_lab_folder' => env('VISUAL_STYLE_DNA_LAB_FOLDER', 'dna-lab'),
        'visibility'     => 'public',
    ],

    /* Cấu hình chỉ mục Vector 8 DNA (Giai đoạn 2 — dùng CoreAiEmbeddingContract, 0 MB RAM VPS). */
    'embedding' => [
        'enabled'      => (bool) env('VISUAL_STYLE_EMBEDDING_ENABLED', true),
        'provider_key' => env('VISUAL_STYLE_EMBEDDING_PROVIDER', ''),
        'model_id'     => env('VISUAL_STYLE_EMBEDDING_MODEL', ''),
        'dimensions'   => env('VISUAL_STYLE_EMBEDDING_DIMENSIONS') ? (int) env('VISUAL_STYLE_EMBEDDING_DIMENSIONS') : null,
    ],

    /* Cấu hình Tìm kiếm & Xếp hạng RRF có trọng số (Task 2.2 & Task 1.3). */
    'matching' => [
        'rrf_k'            => 10,
        'max_candidates'   => 3,
        'min_channel_score'=> 0.18,
        'min_match_score'  => 0.22,
        'weights'          => [
            'description'  => 4.0,
            'dna_traits'   => 2.0,
            'color_lab'    => 1.0,
            'image_vector' => 3.0,
        ],

        /* Cấu hình Tìm kiếm Chất liệu thành phần theo ngữ nghĩa & RRF từng ngăn (Task 1.3). */
        'ingredients'      => [
            'rrf_k'              => 60,
            'top_k'              => 60,
            'min_vector_score'   => 0.55,
            'min_keyword_score'  => 0.25,
            'keyword_scan_limit' => 200,
            'max_taste_boost'    => 0.15,
            'weights'            => [
                'vector'  => 3.0,
                'keyword' => 2.0,
                'color'   => 1.0,
            ],
        ],
    ],

    /* Cấu hình Phối nhiều phương án (Task 2.2): mỗi job tạo đúng 1 ảnh, chạy song song tối đa `max_concurrency` job. */
    'exploration' => [
        'queue'                => env('VISUAL_STYLE_IMAGE_QUEUE', 'ai-media'),
        'max_concurrency'      => (int) env('VISUAL_STYLE_IMAGE_CONCURRENCY', 2),
        'job_timeout'          => 300,
        'max_reference_images' => 3,
        'folder'               => 'visual-explorations',

        /* Số phương án mỗi bộ. `max_variants` là chốt chặn chi phí: hạ xuống thì mọi lựa chọn, kể cả "6 mẫu mở rộng", đều bị cắt theo. Trần cứng là 7 (slot A..G). */
        'default_variants'     => 4,
        'min_variants'         => 3,
        'max_variants'         => (int) env('VISUAL_STYLE_MAX_VARIANTS', 7),

        /* Gu khách giảm còn một nửa sau số ngày này. Trần điểm cộng nằm ở `matching.ingredients.max_taste_boost`. */
        'taste_half_life_days' => 90,
    ],

    /* Cấu hình Kết nối Pinterest API v5 OAuth2 cho Kho Chất liệu cá nhân (PLAN-VISUAL-STYLE-INGREDIENTS). */
    'pinterest' => [
        'app_id'             => env('PINTEREST_APP_ID', ''),
        'app_secret'         => env('PINTEREST_APP_SECRET', ''),
        'redirect_uri'       => env('PINTEREST_REDIRECT_URI', ''),
        'oauth_authorize_url'=> env('PINTEREST_OAUTH_AUTHORIZE_URL', 'https://www.pinterest.com/oauth/'),
        'api_base_url'       => env('PINTEREST_API_BASE_URL', 'https://api.pinterest.com/v5'),
        'scopes'             => env(
            'PINTEREST_SCOPES',
            'user_accounts:read,boards:read,boards:read_secret,pins:read,pins:read_secret',
        ),
        'timeout'            => (int) env('PINTEREST_HTTP_TIMEOUT', 20),
        'sync_max_pins'      => (int) env('PINTEREST_SYNC_MAX_PINS_PER_RUN', 120),
        'frontend_return_url'=> '/admin/visual-style/ingredients?tab=pinterest',
    ],
];
