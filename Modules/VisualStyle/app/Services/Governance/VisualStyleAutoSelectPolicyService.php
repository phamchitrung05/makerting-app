<?php

namespace Modules\VisualStyle\Services\Governance;

use Illuminate\Support\Facades\Schema;
use Modules\VisualStyle\Ai\Presets\VisualStyleArtDirectorPreset;
use Modules\VisualStyle\DTOs\VisualStyleMatchResultDto;
use Modules\VisualStyle\Enums\VisualMatchDecision;
use Modules\VisualStyle\Models\VisualStyleAgentPolicy;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản trị & đánh giá Công tắc Tự chọn Style độc lập
 * theo từng Agent (`VisualStyleAutoSelectPolicyService` — Task 3.4).
 * =====================================================================
 *
 * Bảo đảm ranh giới kiến trúc 4 tầng: bảng `visual_style_agent_policies`
 * nằm trọn trong `Modules/VisualStyle` (Tầng 2), tra theo `agent_code`.
 * - Mặc định **TẮT (`auto_select_enabled = false`)** cho mọi Agent.
 * - Khi bật, vẫn tự động khóa an toàn và chuyển nhân viên duyệt tay nếu:
 *   + `decision !== matched` (`no_match` / `needs_clarification`),
 *   + có mâu thuẫn (`conflicts !== []`),
 *   + điểm Top-1 thấp hơn `min_top1_score`,
 *   + khoảng cách giữa Top-1 và Top-2 nhỏ hơn `min_score_gap` (ca sát điểm).
 * =====================================================================
 */
class VisualStyleAutoSelectPolicyService
{
    public const DEFAULT_MIN_TOP1 = 0.75;

    public const DEFAULT_MIN_GAP = 0.15;

    /**
     * CHỨC NĂNG: Liệt kê chính sách tự chọn của các Agent (luôn có sẵn dòng mặc định của Art Director).
     *
     * @return list<array<string, mixed>>
     */
    public function listPolicies(): array
    {
        $rows = VisualStyleAgentPolicy::query()->orderBy('agent_code')->get();
        $hasArtDirector = $rows->contains('agent_code', VisualStyleArtDirectorPreset::CODE);

        if (! $hasArtDirector) {
            $default = VisualStyleAgentPolicy::query()->firstOrCreate(
                ['agent_code' => VisualStyleArtDirectorPreset::CODE],
                [
                    'agent_label'            => 'Art Director — Agent Thiết kế Visual Style',
                    'auto_select_enabled'    => false,
                    'min_top1_score'         => self::DEFAULT_MIN_TOP1,
                    'min_score_gap'          => self::DEFAULT_MIN_GAP,
                    'require_zero_conflicts' => true,
                ],
            );
            $rows = $rows->push($default)->sortBy('agent_code')->values();
        }

        return $rows->map(fn (VisualStyleAgentPolicy $p): array => $this->formatPolicy($p))->values()->all();
    }

    /**
     * CHỨC NĂNG: Tạo hoặc cập nhật công tắc tự chọn & ngưỡng an toàn cho 1 `agent_code`.
     *
     * @param  array<string, mixed>  $payload
     */
    public function upsertPolicy(string $agentCode, array $payload, ?int $userId = null): VisualStyleAgentPolicy
    {
        $code = trim($agentCode);
        $policy = VisualStyleAgentPolicy::query()->firstOrNew(['agent_code' => $code]);

        if (array_key_exists('agent_label', $payload)) {
            $policy->agent_label = $payload['agent_label'] !== null ? trim((string) $payload['agent_label']) : null;
        }
        if (array_key_exists('auto_select_enabled', $payload)) {
            $policy->auto_select_enabled = (bool) $payload['auto_select_enabled'];
        }
        if (array_key_exists('min_top1_score', $payload) && is_numeric($payload['min_top1_score'])) {
            $policy->min_top1_score = round(max(0.30, min(1.00, (float) $payload['min_top1_score'])), 4);
        }
        if (array_key_exists('min_score_gap', $payload) && is_numeric($payload['min_score_gap'])) {
            $policy->min_score_gap = round(max(0.0, min(0.80, (float) $payload['min_score_gap'])), 4);
        }
        if (array_key_exists('require_zero_conflicts', $payload)) {
            $policy->require_zero_conflicts = (bool) $payload['require_zero_conflicts'];
        }
        if (array_key_exists('notes', $payload)) {
            $note = trim((string) ($payload['notes'] ?? ''));
            $policy->notes = $note !== '' ? $note : null;
        }
        $policy->updated_by = $userId;
        $policy->save();

        return $policy->fresh();
    }

    /**
     * CHỨC NĂNG: Đánh giá xem Agent có được phép tự chốt Style #1 hay phải chuyển nhân viên duyệt.
     *
     * @return array{
     *   agent_code: string,
     *   policy_enabled: bool,
     *   auto_selected: bool,
     *   auto_selected_style_id: ?int,
     *   auto_selected_style_version: ?int,
     *   requires_human_review: bool,
     *   review_reason: ?string,
     *   top1_score: float,
     *   score_gap: ?float
     * }
     */
    public function evaluateAutoSelect(string $agentCode, VisualStyleMatchResultDto $matchResult): array
    {
        $code = trim($agentCode) !== '' ? trim($agentCode) : VisualStyleArtDirectorPreset::CODE;
        $policy = Schema::hasTable('visual_style_agent_policies')
            ? VisualStyleAgentPolicy::query()->where('agent_code', $code)->first()
            : null;

        $candidates = $matchResult->candidates;
        $top1 = $candidates[0] ?? null;
        $top2 = $candidates[1] ?? null;
        $top1Score = $top1 !== null ? round((float) ($top1['normalized_score'] ?? 0.0), 4) : 0.0;
        $top2Score = $top2 !== null ? round((float) ($top2['normalized_score'] ?? 0.0), 4) : null;
        $scoreGap = $top2Score !== null ? round($top1Score - $top2Score, 4) : null;

        $base = [
            'agent_code'                  => $code,
            'policy_enabled'              => (bool) ($policy?->auto_select_enabled ?? false),
            'auto_selected'               => false,
            'auto_selected_style_id'      => null,
            'auto_selected_style_version' => null,
            'requires_human_review'       => true,
            'review_reason'               => null,
            'top1_score'                  => $top1Score,
            'score_gap'                   => $scoreGap,
        ];

        if ($policy === null || ! $policy->auto_select_enabled) {
            $base['review_reason'] = "Công tắc tự chọn Style đang tắt cho Agent [{$code}] (mặc định an toàn — cần nhân viên duyệt).";

            return $base;
        }

        if ($matchResult->decision !== VisualMatchDecision::Matched->value || $top1 === null) {
            $base['review_reason'] = "Kết quả tìm kiếm là [{$matchResult->decision}] nên không đủ điều kiện tự chọn.";

            return $base;
        }

        if ($policy->require_zero_conflicts && $matchResult->conflicts !== []) {
            $base['review_reason'] = 'Brief có mâu thuẫn nội tại — bắt buộc chuyển nhân viên làm rõ.';

            return $base;
        }

        $minTop1 = (float) $policy->min_top1_score;
        if ($top1Score < $minTop1) {
            $base['review_reason'] = sprintf(
                'Điểm Top-1 (%.2f) thấp hơn ngưỡng tự chọn tối thiểu (%.2f) — chuyển nhân viên duyệt.',
                $top1Score,
                $minTop1,
            );

            return $base;
        }

        $minGap = (float) $policy->min_score_gap;
        if ($scoreGap !== null && $scoreGap < $minGap) {
            $base['review_reason'] = sprintf(
                'Ca sát điểm giữa Top-1 và Top-2 (chênh %.2f < ngưỡng %.2f) — chuyển nhân viên duyệt.',
                $scoreGap,
                $minGap,
            );

            return $base;
        }

        $base['auto_selected'] = true;
        $base['auto_selected_style_id'] = (int) $top1['style_id'];
        $base['auto_selected_style_version'] = (int) ($top1['style_version'] ?? 1);
        $base['requires_human_review'] = false;
        $base['review_reason'] = null;

        return $base;
    }

    /** @return array<string, mixed> */
    public function formatPolicy(VisualStyleAgentPolicy $policy): array
    {
        return [
            'id'                     => $policy->id,
            'agent_code'             => $policy->agent_code,
            'agent_label'            => $policy->agent_label,
            'auto_select_enabled'    => (bool) $policy->auto_select_enabled,
            'min_top1_score'         => (float) $policy->min_top1_score,
            'min_score_gap'          => (float) $policy->min_score_gap,
            'require_zero_conflicts' => (bool) $policy->require_zero_conflicts,
            'notes'                  => $policy->notes,
            'updated_at'             => $policy->updated_at?->toISOString(),
        ];
    }
}
