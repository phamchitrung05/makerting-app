<?php

namespace Modules\VisualStyle\Services\Governance;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\VisualStyle\Enums\VisualMatchFeedbackReason;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Enums\VisualStyleVariantProposalStatus;
use Modules\VisualStyle\Models\VisualMatch;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Models\VisualStyleVariantProposal;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;
use Modules\VisualStyle\Services\VisualStyleDnaDefinition;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quét bằng chứng phản hồi tích lũy & quản trị Phiếu
 * Đề xuất tách Biến thể Visual Style mới (`VisualStyleVariantProposalService`).
 * =====================================================================
 *
 * Nguyên tắc an toàn (Task 3.4):
 * - Chỉ gom các lượt phản hồi `wrong_style` trên **nhiều `case_id` độc lập**
 *   (mặc định >= 3 case khác nhau) — sở thích riêng của 1 khách đơn lẻ
 *   KHÔNG BAO GIỜ tạo đề xuất hay sửa Style chung.
 * - Khi nhân viên bấm **Duyệt (Approve)**: tạo **Style MỚI ở trạng thái `draft`**
 *   (`is_enabled = false`), giữ nguyên 100% Style gốc & không tự phát hành.
 * =====================================================================
 */
class VisualStyleVariantProposalService
{
    public const DEFAULT_MIN_DISTINCT_CASES = 3;

    /**
     * CHỨC NĂNG: Quét phản hồi `wrong_style` tích lũy để sinh phiếu đề xuất biến thể kèm bằng chứng.
     *
     * @return array{scanned_matches: int, created_or_updated: list<array<string, mixed>>}
     */
    public function scanAndPropose(int $minDistinctCases = self::DEFAULT_MIN_DISTINCT_CASES): array
    {
        $threshold = max(2, $minDistinctCases);
        $wrongMatches = VisualMatch::query()
            ->where('feedback_reason', VisualMatchFeedbackReason::WrongStyle->value)
            ->orderByDesc('id')
            ->get();

        $grouped = [];
        foreach ($wrongMatches as $match) {
            $topCand = is_array($match->candidates_json) ? ($match->candidates_json[0] ?? null) : null;
            $baseStyleId = (int) ($topCand['style_id'] ?? $match->selected_style_id ?? 0);
            if ($baseStyleId <= 0) {
                continue;
            }
            $grouped[$baseStyleId][] = $match;
        }

        $proposals = [];
        foreach ($grouped as $baseStyleId => $matches) {
            $distinctCases = [];
            $matchIds = [];
            $notes = [];
            $designTypes = [];

            foreach ($matches as $m) {
                $caseKey = trim((string) ($m->case_id ?: ('match-' . $m->id)));
                $distinctCases[$caseKey] = true;
                $matchIds[] = $m->id;
                if (trim((string) $m->feedback_note) !== '') {
                    $notes[] = trim((string) $m->feedback_note);
                }
                if (trim((string) $m->design_type) !== '') {
                    $designTypes[] = (string) $m->design_type;
                }
            }

            if (count($distinctCases) < $threshold) {
                continue;
            }

            $baseStyle = VisualStyle::query()->find($baseStyleId);
            if ($baseStyle === null) {
                continue;
            }

            // Tham chiếu thêm các bản phối liên quan để gom các nhóm ghi đè lặp lại
            $caseKeys = array_keys($distinctCases);
            $relatedMixes = VisualStyleMix::query()->whereIn('case_id', $caseKeys)->get();
            $mixIds = $relatedMixes->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();
            $patterns = $this->extractRecurringPatterns($notes, $relatedMixes->all());
            $proposedDiff = $this->buildProposedDnaDiff($patterns);

            $dominantDesignType = $designTypes !== []
                ? (string) array_key_first(array_count_values($designTypes))
                : (string) ($baseStyle->design_type ?: 'print_label');

            $suffix = $patterns['suggested_suffix'] ?? 'Biến thể đề xuất';
            $proposedName = mb_substr("{$baseStyle->name} — {$suffix}", 0, 155);

            $proposal = VisualStyleVariantProposal::query()->updateOrCreate(
                [
                    'base_style_id' => $baseStyle->id,
                    'status'        => VisualStyleVariantProposalStatus::Pending->value,
                ],
                [
                    'proposed_name'           => $proposedName,
                    'proposed_design_type'    => $dominantDesignType,
                    'evidence_count'          => count($matchIds),
                    'distinct_case_count'     => count($distinctCases),
                    'evidence_match_ids_json' => array_values($matchIds),
                    'evidence_mix_ids_json'   => $mixIds,
                    'detected_patterns_json'  => $patterns,
                    'proposed_dna_diff_json'  => $proposedDiff,
                    'summary_note'            => sprintf(
                        'Gom từ %d phản hồi sai phong cách trên %d ca độc lập gắn với Style #%d (%s). Chờ người duyệt tách thành Style Nháp.',
                        count($matchIds),
                        count($distinctCases),
                        $baseStyle->id,
                        $baseStyle->name,
                    ),
                ],
            );

            $proposals[] = $this->formatProposal($proposal->fresh(['baseStyle:id,name,design_type', 'createdStyle:id,name,status']));
        }

        return [
            'scanned_matches'    => $wrongMatches->count(),
            'created_or_updated' => $proposals,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function listProposals(?string $status = null): array
    {
        $query = VisualStyleVariantProposal::query()
            ->with(['baseStyle:id,name,design_type,active_version_number', 'createdStyle:id,name,status'])
            ->orderByDesc('id');

        if ($status !== null && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        return $query->limit(50)->get()->map(fn (VisualStyleVariantProposal $p): array => $this->formatProposal($p))->values()->all();
    }

    /**
     * CHỨC NĂNG: Duyệt đề xuất -> tách **VisualStyle MỚI ở trạng thái `draft` (`is_enabled = false`)**.
     * Tuyệt đối KHÔNG sửa Style gốc và KHÔNG tự publish.
     *
     * @param  array<string, mixed>  $payload
     * @return array{proposal: array<string, mixed>, created_style: array<string, mixed>}
     */
    public function approve(VisualStyleVariantProposal $proposal, array $payload = [], ?int $userId = null): array
    {
        return DB::transaction(function () use ($proposal, $payload, $userId): array {
            /** @var VisualStyleVariantProposal $locked */
            $locked = VisualStyleVariantProposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== VisualStyleVariantProposalStatus::Pending) {
                throw ValidationException::withMessages([
                    'proposal' => ['Chỉ có thể duyệt phiếu đề xuất đang ở trạng thái Chờ duyệt.'],
                ]);
            }

            /** @var VisualStyle $baseStyle */
            $baseStyle = VisualStyle::query()->findOrFail($locked->base_style_id);
            $designType = trim((string) ($payload['design_type'] ?? $locked->proposed_design_type ?: $baseStyle->design_type ?: 'print_label'));
            $newName = trim((string) ($payload['proposed_name'] ?? $locked->proposed_name));

            $baseDna = VisualStyleDnaAdapter::toCanonicalV2(
                is_array($baseStyle->dna_json) ? $baseStyle->dna_json : [],
                (string) ($baseStyle->schema_version ?: '2.0'),
                $designType,
            );
            $diff = is_array($locked->proposed_dna_diff_json) ? $locked->proposed_dna_diff_json : [];
            $mergedDna = VisualStyleDnaDefinition::normalizeDnaV2(array_replace_recursive($baseDna, $diff), $designType);

            $newStyle = VisualStyle::query()->create([
                'name'                  => $newName,
                'description'           => trim((string) ($payload['description'] ?? "Biến thể tách nháp từ [{$baseStyle->name}] dựa trên {$locked->distinct_case_count} ca phản hồi thực tế.")),
                'schema_version'        => '2.0',
                'design_type'           => $designType,
                'dna_json'              => $mergedDna,
                'draft_dna_json'        => $mergedDna,
                'negative_prompt'       => $baseStyle->negative_prompt,
                'status'                => VisualStyleStatus::Draft->value,
                'is_enabled'            => false,
                'version'               => 1,
                'active_version_number' => 1,
                'created_by'            => $userId,
                'updated_by'            => $userId,
            ]);

            $locked->forceFill([
                'status'           => VisualStyleVariantProposalStatus::Approved,
                'created_style_id' => $newStyle->id,
                'reviewed_by'      => $userId,
                'reviewed_at'      => now(),
                'review_note'      => isset($payload['review_note']) ? trim((string) $payload['review_note']) : null,
            ])->save();

            return [
                'proposal'      => $this->formatProposal($locked->fresh(['baseStyle:id,name,design_type', 'createdStyle:id,name,status'])),
                'created_style' => [
                    'id'             => $newStyle->id,
                    'name'           => $newStyle->name,
                    'status'         => $newStyle->status,
                    'is_enabled'     => (bool) $newStyle->is_enabled,
                    'design_type'    => $newStyle->design_type,
                    'schema_version' => $newStyle->schema_version,
                ],
            ];
        });
    }

    /** CHỨC NĂNG: Từ chối phiếu đề xuất biến thể kèm ghi chú kiểm duyệt. */
    public function reject(VisualStyleVariantProposal $proposal, ?string $reviewNote = null, ?int $userId = null): array
    {
        return DB::transaction(function () use ($proposal, $reviewNote, $userId): array {
            /** @var VisualStyleVariantProposal $locked */
            $locked = VisualStyleVariantProposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== VisualStyleVariantProposalStatus::Pending) {
                throw ValidationException::withMessages([
                    'proposal' => ['Chỉ có thể từ chối phiếu đề xuất đang ở trạng thái Chờ duyệt.'],
                ]);
            }

            $locked->forceFill([
                'status'      => VisualStyleVariantProposalStatus::Rejected,
                'reviewed_by' => $userId,
                'reviewed_at' => now(),
                'review_note' => $reviewNote !== null && trim($reviewNote) !== '' ? trim($reviewNote) : null,
            ])->save();

            return $this->formatProposal($locked->fresh(['baseStyle:id,name,design_type', 'createdStyle:id,name,status']));
        });
    }

    /** @return array<string, mixed> */
    public function formatProposal(VisualStyleVariantProposal $p): array
    {
        $status = $p->status instanceof VisualStyleVariantProposalStatus
            ? $p->status
            : (VisualStyleVariantProposalStatus::tryFrom((string) $p->status) ?? VisualStyleVariantProposalStatus::Pending);

        return [
            'id'                      => $p->id,
            'base_style_id'           => $p->base_style_id,
            'base_style_name'         => $p->baseStyle?->name,
            'proposed_name'           => $p->proposed_name,
            'proposed_design_type'    => $p->proposed_design_type,
            'status'                  => $status->value,
            'status_label'            => $status->label(),
            'evidence_count'          => $p->evidence_count,
            'distinct_case_count'     => $p->distinct_case_count,
            'evidence_match_ids'      => is_array($p->evidence_match_ids_json) ? $p->evidence_match_ids_json : [],
            'evidence_mix_ids'        => is_array($p->evidence_mix_ids_json) ? $p->evidence_mix_ids_json : [],
            'detected_patterns'       => is_array($p->detected_patterns_json) ? $p->detected_patterns_json : [],
            'proposed_dna_diff'       => is_array($p->proposed_dna_diff_json) ? $p->proposed_dna_diff_json : [],
            'summary_note'            => $p->summary_note,
            'created_style_id'        => $p->created_style_id,
            'created_style_name'      => $p->createdStyle?->name,
            'created_style_status'    => $p->createdStyle?->status,
            'review_note'             => $p->review_note,
            'reviewed_at'             => $p->reviewed_at?->toISOString(),
            'created_at'              => $p->created_at?->toISOString(),
        ];
    }

    /** @param list<string> $notes @param list<VisualStyleMix> $mixes @return array<string, mixed> */
    private function extractRecurringPatterns(array $notes, array $mixes): array
    {
        $joined = mb_strtolower(implode(' ', $notes), 'UTF-8');
        $tags = [];

        if (str_contains($joined, 'tối') || str_contains($joined, 'đen') || str_contains($joined, 'dark')) {
            $tags[] = 'dark_tone';
        }
        if (str_contains($joined, 'tối giản') || str_contains($joined, 'ít họa tiết') || str_contains($joined, 'clean')) {
            $tags[] = 'minimal_clean';
        }
        if (str_contains($joined, 'nét mảnh') || str_contains($joined, '1 màu') || str_contains($joined, 'đơn sắc')) {
            $tags[] = 'monochrome_thin';
        }

        $suffix = match ($tags[0] ?? null) {
            'dark_tone'       => 'Biến thể Tông tối',
            'minimal_clean'   => 'Biến thể Tối giản',
            'monochrome_thin' => 'Biến thể Đơn sắc nét mảnh',
            default           => 'Biến thể đề xuất mới',
        };

        return [
            'pattern_tags'     => $tags,
            'sample_notes'     => array_slice($notes, 0, 5),
            'related_mix_cnt'  => count($mixes),
            'suggested_suffix' => $suffix,
        ];
    }

    /** @param array<string, mixed> $patterns @return array<string, mixed> */
    private function buildProposedDnaDiff(array $patterns): array
    {
        $tags = (array) ($patterns['pattern_tags'] ?? []);
        $diff = [];

        if (in_array('dark_tone', $tags, true)) {
            $diff['color_mood'] = ['contrast' => 'high', 'mood_group' => 'luxury'];
        }
        if (in_array('minimal_clean', $tags, true)) {
            $diff['decoration'] = ['disable_all' => true, 'density' => 'none'];
        }
        if (in_array('monochrome_thin', $tags, true)) {
            $diff['color_mood'] = array_merge($diff['color_mood'] ?? [], ['grade' => 'monochrome']);
            $diff['illustration'] = ['technique' => 'line_art', 'stroke_width' => 'thin'];
        }

        return $diff;
    }
}
