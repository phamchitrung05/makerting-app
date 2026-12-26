<?php

return [
    'name' => 'Imposition',

    // Timeout & giới hạn điểm ảnh làm việc cho nghiệp vụ Imposition
    'engine' => [
        'preview_timeout' => (int) env('IMPOSITION_ENGINE_PREVIEW_TIMEOUT', 30),
        'export_timeout'  => (int) env('IMPOSITION_ENGINE_EXPORT_TIMEOUT', 180),
        'max_working_dpi' => (float) env('IMPOSITION_MAX_WORKING_DPI', 450),
    ],

    // Thư mục gốc nằm trong path-jail mà cả Laravel & Python cùng đọc/ghi
    'storage' => [
        'root'              => env('IMPOSITION_STORAGE_ROOT', storage_path('app/imposition')),
        'presets_subdir'    => 'presets',
        'uploads_subdir'    => 'uploads',
        'exports_subdir'    => 'exports',
        'cleanup_days'      => (int) env('IMPOSITION_TEMP_CLEANUP_DAYS', 7),
    ],

    // Thông số mặc định toàn xưởng Malibu Print
    'defaults' => [
        'gap_x_mm'           => 0.0,
        'gap_y_mm'           => 0.0,
        'offset_mm'          => -0.5,
        'bleed_mm'           => 0.0,
        'multi_item_policy'  => 'separate_sheets',
        'dpi_good_threshold' => 250,
        'dpi_warn_threshold' => 150,
    ],
];
