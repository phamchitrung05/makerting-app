<?php

namespace Modules\VisualStyle\Support;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Helper thuần dùng chung để chuẩn hóa payload JSON đầu
 * vào cho các Tool AI của module VisualStyle (`SearchVisualStyleTool`,
 * `ResolveVisualStyleMixTool`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - decodeJsonObject(): chuyển mảng hoặc chuỗi JSON hợp lệ thành mảng kết hợp.
 * =====================================================================
 */
final class VisualStyleToolPayloadHelper
{
    /**
     * CHỨC NĂNG: Giải mã an toàn tham số JSON object (chấp nhận array hoặc chuỗi JSON).
     * INPUT : mixed $raw. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public static function decodeJsonObject(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }
}
