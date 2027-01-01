<?php

namespace Modules\VisualStyle\Services\Exploration;

use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Services\Matching\VisualBriefSignalParser;
use Modules\VisualStyle\Services\Mixing\VisualBackgroundMaterialRule;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixGuard;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Giữ bề mặt và màu vật liệu đi đúng theo nền khi chốt mẫu ghép chéo.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận luật vật liệu nền, bộ đọc brief và luật in.
 * - align(): chỉnh bề mặt và màu nền sau khi ghép nhóm.
 * - material(): đọc ảnh nền từ nguồn `environment`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : DNA vừa ghép, nguồn đã ghép, bản phối gốc, bản phối cho mượn nền và lời khách.
 * - OUTPUT: DNA đã chỉnh. Ảnh nền chưa có DNA riêng thì giữ nguyên kết quả ghép.
 * =====================================================================
 */
final class VisualExplorationHybridMaterial
{
    /** INPUT: Luật vật liệu, bộ đọc brief, luật in. OUTPUT: Dịch vụ chỉnh nền. */
    public function __construct(
        private readonly VisualBackgroundMaterialRule $rule,
        private readonly VisualBriefSignalParser $parser,
        private readonly VisualStyleMixGuard $guard,
    ) {}

    /**
     * CHỨC NĂNG: Nền mượn từ mẫu nào thì bề mặt theo mẫu đó; vật liệu khó đổi màu giữ nền trên bảng màu đã ghép.
     * INPUT : DNA và nguồn đã ghép, bản phối gốc, bản phối cho mượn nền (null nếu không mượn),
     *         cờ người dùng tự mượn nhóm camera, lời khách.
     * OUTPUT: array<string, mixed>. SIDE EFFECT: đọc `visual_references` và bản phân tích.
     */
    public function align(array $dna, array $sources, VisualStyleMix $base, ?VisualStyleMix $donor, bool $cameraBorrowed, string $brief): array
    {
        $material = $this->material($sources);
        $owned = $material !== null && $this->rule->currentFields($material) !== [];

        if ($donor !== null && ! $cameraBorrowed) {
            $previous = $this->material((array) $base->dna_sources_json);
            if ($owned || ($previous !== null && $this->rule->currentFields($previous) !== [])) {
                $fields = array_flip(VisualBackgroundMaterialRule::SURFACE_FIELDS);
                $dna['camera'] = array_diff_key((array) ($dna['camera'] ?? []), $fields)
                    + array_intersect_key((array) ($donor->resolved_dna_json['camera'] ?? []), $fields);
            }
        }
        if (! $owned) {
            return $dna;
        }

        $overrides = (array) $base->overrides_json;
        $profile = (array) $base->print_profile_json;
        $intent = $this->parser->parse($brief, $base->design_type, $overrides, $profile)['color_intent'] ?? [];
        $color = (array) ($dna['color_mood'] ?? []);
        $kept = $this->rule->preserveBackground($color, $material, $intent, $overrides);
        if ($kept === $color) {
            return $dna;
        }

        // Đổi nền có thể thêm màu, phải áp lại giới hạn mực của đơn in.
        $dna['color_mood'] = $kept;
        $dna['color_mood'] = $this->guard->enforcePrintProfile($dna, (string) $base->design_type, $profile)['dna']['color_mood'];

        return $dna;
    }

    /** INPUT: Nguồn theo nhóm. OUTPUT: Ảnh nền hoặc null. SIDE EFFECT: Đọc kho. */
    private function material(array $sources): ?VisualReference
    {
        $source = $sources['environment'] ?? null;
        if (is_array($source)) {
            $source = $source['reference_id'] ?? null;
        }
        $id = is_int($source) ? $source : (int) preg_replace('/^ref[_:]/i', '', trim((string) $source));

        return $id > 0 ? VisualReference::query()->with('latestAnalysis')->find($id) : null;
    }
}
