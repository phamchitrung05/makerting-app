<?php

namespace Modules\AiWorkflow\Services\Expression;

use AllowDynamicProperties;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Túi dữ liệu chỉ đọc thuộc tính động (`SafeExpressionBag`)
 * cho `SafeExpressionEvaluator`.
 * =====================================================================
 *
 * Trả về `null` an toàn khi biểu thức đọc một khóa chưa tồn tại trên `slots`,
 * `state` hoặc `contact` (tránh lỗi `Undefined property` hoặc `non-object` khi
 * mảng gốc đang rỗng `[]` trong PHP 8.1+ `array_is_list([]) === true`).
 * =====================================================================
 */
#[AllowDynamicProperties]
final class SafeExpressionBag
{
    public function __get(string $name): mixed
    {
        return null;
    }

    public function __isset(string $name): bool
    {
        return property_exists($this, $name) && $this->{$name} !== null;
    }
}
