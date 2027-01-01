<?php

namespace Modules\VisualStyle\Services\Matching;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung từ khóa chỉ cho ngăn bảng màu.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - tokens(): giữ từ ngắn có nghĩa trong tên và nhãn như “ấm áp”, bỏ từ nối.
 * - labels(): tra nhãn từ danh mục dùng khi đo màu.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Câu tìm kiếm hoặc DNA chung của bảng màu.
 * - OUTPUT: Từ khóa hoặc văn bản so khớp, không ghi dữ liệu.
 * =====================================================================
 */
final class VisualPaletteKeywords
{
    /** @var list<string> Từ hai chữ không mang nghĩa màu, nếu giữ sẽ khớp nhầm tên bảng. */
    private const STOP_WORDS = [
        'và', 'có', 'là', 'để', 'ra', 'từ', 'em', 'cô', 'bà', 'bé', 'sẽ', 'đã', 'mà', 'ạ', 'do', 'vì', 'đi', 'về',
        'in', 'to', 'mm', 'cm', 'kg', 'gì', 'ai', 'họ', 'số', 'bộ', 'nó', 'tự', 'ở', 'đó', 'mã', 'ms', 'ok',
    ];

    /** INPUT: Câu gốc và từ khóa chung. OUTPUT: Từ khóa bổ sung riêng cho bảng màu. */
    public static function tokens(string $query, array $tokens): array
    {
        preg_match_all('/(?<![\pL\pN])\pL{2}(?![\pL\pN])/u', mb_strtolower($query), $matches);

        return array_values(array_unique([...$tokens, ...array_diff($matches[0], self::STOP_WORDS)]));
    }

    /** INPUT: DNA chung, kể cả mẫu cũ. OUTPUT: Nhãn cảm xúc, nóng lạnh và độ tươi. */
    public static function labels(array $dna): string
    {
        $fields = config('visualstyle.ingredient_dna.color_palette.fields', []);
        $labels = [];
        foreach (['mood_group', 'temperature', 'saturation'] as $key) {
            $value = $dna['color_mood'][$key] ?? null;
            if (is_string($value)) {
                $labels[] = $fields[$key]['value_labels'][$value] ?? $value;
            }
        }

        return implode(' ', $labels);
    }
}
