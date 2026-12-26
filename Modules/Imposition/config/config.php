<?php

return [
    'name' => 'Imposition',

    // Timeout riêng theo nghiệp vụ Imposition (URL & X-Internal-Token dùng chung tại `config('core.python_engine')`).
    'engine' => [
        'preview_timeout' => (int) env('IMPOSITION_ENGINE_PREVIEW_TIMEOUT', 30),
        'export_timeout'  => (int) env('IMPOSITION_ENGINE_EXPORT_TIMEOUT', 180),
    ],

    // Thư mục gốc nằm trong path-jail mà cả Laravel & Python cùng đọc/ghi
    'storage' => [
        'root'              => env('IMPOSITION_STORAGE_ROOT', storage_path('app/imposition')),
        'presets_subdir'    => 'presets',
        'uploads_subdir'    => 'uploads',
        'exports_subdir'    => 'exports',
        'cleanup_days'      => (int) env('IMPOSITION_TEMP_CLEANUP_DAYS', 7),
    ],

    // Thông số mặc định toàn xưởng Malibu Print (đã hiệu chuẩn ở Task I0)
    'defaults' => [
        'gap_x_mm'           => 2.0,
        'gap_y_mm'           => 2.0,
        'offset_mm'          => 0.0,
        'bleed_mm'           => 1.5,
        'multi_item_policy'  => 'separate_sheets',
        'dpi_good_threshold' => 250,
        'dpi_warn_threshold' => 150,
    ],
];
