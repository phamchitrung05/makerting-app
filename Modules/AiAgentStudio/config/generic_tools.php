<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình tập trung các giới hạn an toàn cho bộ
 * Generic Tools (`studio.list_resources`, `studio.describe_resource`,
 * `studio.query_data`, `studio.aggregate_data`).
 * =====================================================================
 *
 * Truy cập qua `config('aiagentstudio.generic_tools.*')`.
 * Module nghiệp vụ chỉ được phép HẠ giới hạn (`maxPageSize()`), không
 * được nâng vượt trần chung của hệ thống.
 * =====================================================================
 */
return [
    'default_limit'    => (int) env('AI_GENERIC_TOOLS_DEFAULT_LIMIT', 20),
    'max_limit'        => (int) env('AI_GENERIC_TOOLS_MAX_LIMIT', 100),
    'legacy_max_limit' => 20,
    'max_filters'      => (int) env('AI_GENERIC_TOOLS_MAX_FILTERS', 10),
    'max_in_values'    => (int) env('AI_GENERIC_TOOLS_MAX_IN_VALUES', 50),
    'max_sorts'        => 2,
    'max_groups'       => (int) env('AI_GENERIC_TOOLS_MAX_GROUPS', 100),
    'default_timezone' => (string) env('AI_GENERIC_TOOLS_TIMEZONE', env('APP_TIMEZONE', 'Asia/Ho_Chi_Minh')),
];
