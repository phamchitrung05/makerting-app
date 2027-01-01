<?php

namespace Modules\VisualStyle\Support;

use Modules\VisualStyle\DTOs\VisualColorIntentDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Helper thuần dùng chung để chuẩn hóa payload JSON đầu
 * vào cho các Tool AI của module VisualStyle (`SearchVisualStyleTool`,
 * `ResolveVisualStyleMixTool`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - isOmitted(): nhận biết tham số tùy chọn để trống.
 * - strictObject(): phân biệt JSON lỗi với đối tượng rỗng.
 * - cleanColorIntent(): chỉ lưu ý màu do AI cung cấp đã chuẩn hóa.
 * - decodeJsonObject(): chuyển mảng hoặc chuỗi JSON hợp lệ thành mảng kết hợp.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Tham số của công cụ hoặc dữ liệu đã qua xác thực.
 * - OUTPUT: Mảng dữ liệu hoặc null khi giải mã nghiêm ngặt thất bại.
 * =====================================================================
 */
final class VisualStyleToolPayloadHelper
{
    /** CHỨC NĂNG: Nhận biết tham số tùy chọn model để trống (null, "", "null", "[]"). INPUT: Tham số tool. OUTPUT: Có bỏ qua không. */
    public static function isOmitted(mixed $raw): bool
    {
        return $raw === null || $raw === [] || (is_string($raw) && in_array(strtolower(trim($raw)), ['', 'null', '[]'], true));
    }

    /** CHỨC NĂNG: Đọc đúng đối tượng JSON. INPUT: Chuỗi JSON hoặc mảng có khóa do Workflow nội suy. OUTPUT: Mảng hoặc null nếu sai. */
    public static function strictObject(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return array_is_list($raw) ? null : $raw;
        }
        if (! is_string($raw) || ! str_starts_with(ltrim($raw), '{')) {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** CHỨC NĂNG: Giữ khác biệt giữa thiếu khóa và ý màu rỗng. INPUT: Dữ liệu qua rules. OUTPUT: Dữ liệu sạch. */
    public static function cleanColorIntent(array $input): array
    {
        if (isset($input['overrides']['color_intent'])) {
            $input['overrides']['color_intent'] = VisualColorIntentDto::fromArray($input['overrides']['color_intent'], 'ai')->toArray();
        }

        return $input;
    }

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
