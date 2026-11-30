<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình chung module VisualStyle.
 * =====================================================================
 * Khai báo danh mục 5 nhóm DNA (`dna_sections`), tỷ lệ khung hình hỗ trợ
 * (`aspect_ratios`), gợi ý quy tắc chủ thể (`subject_rule_suggestions`),
 * cùng cấu hình giải mã Vision AI (`analysis`).
 *
 * Định nghĩa chi tiết từng field của 5 nhóm DNA nằm tách riêng trong
 * `config/dna_field.php` (`config('visualstyle.dna_field')`). Phần prompt
 * hệ thống AI (`visual_style.dna_analyzer`, `visual_style.art_director`) được
 * quản lý tập trung tại `Modules/AiAgentStudio`.
 * =====================================================================
 */

return [
    'name' => 'VisualStyle',

    /* Phiên bản schema DNA trả về trong API `/styles/options`. */
    'prompt_version' => (int) env('VISUAL_STYLE_PROMPT_VERSION', 1),

    /* ---------------------------------------------------------------------
     * 5 NHÓM DNA BẮT BUỘC — định nghĩa chi tiết từng field nằm tại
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
     * TỶ LỆ KHUNG HÌNH HỖ TRỢ — đồng bộ enum ShotAspectRatio.
     * --------------------------------------------------------------------- */
    'aspect_ratios' => ['16:9', '9:16', '1:1', '4:5'],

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
        'default_aspect_ratio' => '16:9',
        'folder'               => 'root',
        'visibility'           => 'public',
    ],
];
