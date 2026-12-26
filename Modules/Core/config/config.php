<?php

return [
    'name' => 'Core',

    /*
    |--------------------------------------------------------------------------
    | SafeRemoteFetcher — giới hạn tải URL từ xa chống SSRF
    |--------------------------------------------------------------------------
    */
    'remote_fetch' => [
        'timeout' => env('CORE_FETCH_TIMEOUT', 15),
        'max_bytes' => env('CORE_FETCH_MAX_BYTES', 5 * 1024 * 1024),
        'user_agent' => env('CORE_FETCH_USER_AGENT', 'MakertingApp-SafeFetcher/1.0'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Idempotency — thời gian khóa và TTL của khóa chống trùng request
    |--------------------------------------------------------------------------
    */
    'idempotency' => [
        'lock_seconds' => env('CORE_IDEMPOTENCY_LOCK', 60),
        'ttl_seconds' => env('CORE_IDEMPOTENCY_TTL', 86400),
    ],

    /*
    |--------------------------------------------------------------------------
    | Python Engine — dịch vụ Python nội bộ dùng chung (`services/python-engine`)
    |--------------------------------------------------------------------------
    | Ưu tiên biến chuẩn `PYTHON_ENGINE_*`, tự fallback sang `IMPOSITION_ENGINE_*`
    | để tương thích ngược với cấu hình `.env` cũ.
    */
    'python_engine' => [
        'url'             => env('PYTHON_ENGINE_URL', env('IMPOSITION_ENGINE_URL', 'http://127.0.0.1:8001')),
        'token'           => env('PYTHON_ENGINE_TOKEN', env('IMPOSITION_ENGINE_TOKEN', '')),
        'connect_timeout' => (int) env('PYTHON_ENGINE_CONNECT_TIMEOUT', env('IMPOSITION_ENGINE_CONNECT_TIMEOUT', 3)),
        'default_timeout' => (int) env('PYTHON_ENGINE_TIMEOUT', env('IMPOSITION_ENGINE_PREVIEW_TIMEOUT', 30)),
    ],
];
