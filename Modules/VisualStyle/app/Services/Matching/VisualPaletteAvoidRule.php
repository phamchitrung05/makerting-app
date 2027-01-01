<?php

namespace Modules\VisualStyle\Services\Matching;

use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Mixing\VisualColorRoleResolver;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Xác định bảng màu còn dùng được sau khi bỏ màu khách tránh.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Nhận bộ so màu dùng chung với bản phối.
 * - evaluate(): Xét vai trò, kiểu phối và diện tích của từng màu bị tránh.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Bản phân tích bảng màu và danh sách màu cần tránh.
 * - OUTPUT: Bảng sạch, trùng một phần hoặc phải loại.
 * =====================================================================
 */
final class VisualPaletteAvoidRule
{
    public const CLEAN = 'clean';
    public const PARTIAL = 'partial';
    public const REJECT = 'reject';

    /** INPUT: Bộ xử lý vai trò màu. OUTPUT: Quy tắc dùng chung cho tìm kiếm và lịch sử. */
    public function __construct(private readonly VisualColorRoleResolver $colors) {}

    /**
     * CHỨC NĂNG: Loại bảng mất hết màu, mất vai trò chính hoặc mất một mảng màu lớn.
     * INPUT : Bản phân tích hiện hành và các màu tránh có thể kèm vai trò.
     * OUTPUT: Một trong ba mức CLEAN, PARTIAL, REJECT. Không sửa DNA nguồn.
     */
    public function evaluate(VisualReferenceAnalysis $analysis, array $avoid): string
    {
        if (! $avoid) {
            return self::CLEAN;
        }

        $roles = $this->colors->roles((array) ($analysis->raw_dna_json['color_mood'] ?? []));
        $avoided = $this->colors->avoidedRows($roles, $avoid);
        if (! $avoided) {
            return self::CLEAN;
        }
        if (count($avoided) === count($roles)) {
            return self::REJECT;
        }

        $harmony = ! empty($analysis->ingredient_dna_json['fields']['harmony']);
        $required = $harmony ? ['primary', 'secondary'] : ['background', 'primary', 'text'];
        // Bảng nhập tay chia đều tỷ lệ. Bảng có kiểu phối chỉ xét hai màu chính.
        $useArea = ! $harmony && ($analysis->diagnostics_json['palette_source'] ?? null) !== 'manual';
        $threshold = (float) config('visualstyle.palette.avoid_area_ratio', 0.10);
        foreach ($avoided as $row) {
            if (in_array($row['role'], $required, true)
                || ($useArea && isset($row['ratio']) && $row['ratio'] >= $threshold)) {
                return self::REJECT;
            }
        }

        return self::PARTIAL;
    }
}
