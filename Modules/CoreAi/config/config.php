<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình riêng của module CoreAi.
 * =====================================================================
 * Trạm điều phối AI duy nhất (Text/Structured/Vision/Image/Audio/WebSearch),
 * quản lý Providers/Models và AiRun.
 * =====================================================================
 */

return [
    'name' => 'CoreAi',

    'web_search' => [
        'default_driver' => env('COREAI_WEB_SEARCH_DRIVER', 'serper'),
        'serper' => [
            'base_url' => env('SERPER_BASE_URL', 'https://google.serper.dev'),
            'api_key'  => env('SERPER_API_KEY'),
            'timeout'  => (int) env('SERPER_TIMEOUT', 20),
        ],
    ],
];
