<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình chung module AiAgentStudio (Tầng 3).
 * =====================================================================
 * Truy cập qua `config('aiagentstudio.*')` (alias module = 'aiagentstudio').
 * =====================================================================
 */
return [
    'name' => 'AiAgentStudio',
    'default_queue' => env('AI_AGENT_QUEUE', 'ai-agent'),
    'default_max_steps' => 6,
    'max_steps_limit' => 15,
    'default_max_tokens' => 4096,
    'default_temperature' => 0.40,
    'learning' => [
        // Driver chỉ mục vector: 'database' (DB hiện tại + Python NumPy) hoặc 'pgvector' (PostgreSQL + pgvector)
        'vector_driver' => env('AI_LEARNING_VECTOR_DRIVER', 'database'),
        'pgvector_connection' => env('AI_LEARNING_PGVECTOR_CONNECTION', 'pgsql'),
        'pgvector_table' => env('AI_LEARNING_PGVECTOR_TABLE', 'ai_learning_pgvectors'),
        'pgvector_switch_threshold' => (int) env('AI_LEARNING_PGVECTOR_THRESHOLD', 50000),
        'replay_default_mode' => env('AI_LEARNING_REPLAY_MODE', 'prompt_only'),
    ],
];
