<?php

namespace Modules\VisualStyle\Services\Feedback;

use Illuminate\Support\Facades\DB;
use Modules\VisualStyle\Enums\VisualMatchDecision;
use Modules\VisualStyle\Enums\VisualMatchFeedbackReason;
use Modules\VisualStyle\Models\VisualMatch;
use Modules\VisualStyle\Models\VisualStyle;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ Vòng phản hồi Nhân viên & Thống kê vận hành
 * trên bảng `visual_matches` (Giai đoạn 3 — Task 3.3).
 * =====================================================================
 *
 * Nguyên tắc an toàn bắt buộc:
 * - Phân tách rạch ròi 5 lý do phản hồi (`VisualMatchFeedbackReason`):
 *   chỉ `wrong_style` mới tính vào `style_rejection_count` / `style_rejection_rate`;
 *   lỗi sửa SĐT, chính tả, bố cục hay khách đổi ý KHÔNG bị tính là sai phong cách.
 * - **Tuyệt đối không bao giờ tự động sửa `visual_styles` hay `visual_style_versions`**
 *   từ phản hồi của 1 khách đơn lẻ.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - submitFeedback(): lưu lựa chọn Style cuối & phân loại lý do phản hồi.
 * - listMatches(): tra cứu lịch sử `visual_matches` có bộ lọc & phân trang gọn.
 * - summarizeMetrics(): tổng hợp KPI vận hành (tỷ lệ từ chối Style, phân bố 5 lý do,
 *   những Style hay bị phản hồi `wrong_style` để phục vụ Task 3.4).
 * - reasonOptions(): trả danh sách 5 lý do kèm nhãn tiếng Việt & cờ `counts_as_style_rejection`.
 * =====================================================================
 */
class VisualMatchFeedbackService
{
    /**
     * CHỨC NĂNG: Ghi nhận phản hồi &/hoặc Style chốt cuối cho 1 lượt tìm `VisualMatch`.
     * Tuyệt đối KHÔNG chỉnh sửa Style gốc trong kho.
     *
     * @param  array<string, mixed>  $payload
     */
    public function submitFeedback(VisualMatch $match, array $payload, ?int $userId = null): VisualMatch
    {
        return DB::transaction(function () use ($match, $payload, $userId): VisualMatch {
            /** @var VisualMatch $locked */
            $locked = VisualMatch::query()->whereKey($match->id)->lockForUpdate()->firstOrFail();

            if (array_key_exists('selected_style_id', $payload) && $payload['selected_style_id'] !== null) {
                $style = VisualStyle::query()->findOrFail((int) $payload['selected_style_id']);
                $locked->selected_style_id = $style->id;
                $locked->selected_style_version = isset($payload['selected_style_version']) && is_numeric($payload['selected_style_version'])
                    ? (int) $payload['selected_style_version']
                    : (int) ($style->active_version_number ?: $style->version ?: 1);
                $locked->selected_by = $userId;
                $locked->selected_at = now();
            }

            if (array_key_exists('feedback_reason', $payload) && $payload['feedback_reason'] !== null && trim((string) $payload['feedback_reason']) !== '') {
                $reason = VisualMatchFeedbackReason::from((string) $payload['feedback_reason']);
                $locked->feedback_reason = $reason;
                $locked->feedback_by = $userId;
                $locked->feedback_at = now();
            }

            if (array_key_exists('feedback_note', $payload)) {
                $note = trim((string) ($payload['feedback_note'] ?? ''));
                $locked->feedback_note = $note !== '' ? $note : null;
            }

            $locked->save();

            return $locked->fresh(['selectedStyle:id,name,design_type,active_version_number']);
        });
    }

    /**
     * CHỨC NĂNG: Liệt kê lịch sử tìm kiếm & phản hồi `visual_matches` có lọc.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listMatches(array $filters = []): array
    {
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 25)));
        $query = VisualMatch::query()
            ->with(['selectedStyle:id,name,design_type,active_version_number'])
            ->orderByDesc('id');

        if (! empty($filters['case_id'])) {
            $query->where('case_id', trim((string) $filters['case_id']));
        }
        if (! empty($filters['decision'])) {
            $query->where('decision', trim((string) $filters['decision']));
        }
        if (! empty($filters['feedback_reason'])) {
            $query->where('feedback_reason', trim((string) $filters['feedback_reason']));
        }
        if (! empty($filters['style_id']) && is_numeric($filters['style_id'])) {
            $query->where('selected_style_id', (int) $filters['style_id']);
        }
        if (! empty($filters['only_style_rejections'])) {
            $query->where('feedback_reason', VisualMatchFeedbackReason::WrongStyle->value);
        }

        $items = $query->limit($limit)->get()->map(fn (VisualMatch $m): array => $this->formatMatch($m))->values()->all();

        return [
            'items'          => $items,
            'total'          => count($items),
            'reason_options' => $this->reasonOptions(),
        ];
    }

    /**
     * CHỨC NĂNG: Tổng hợp KPI phản hồi vận hành — tách rạch ròi lỗi Style với lỗi khác.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summarizeMetrics(array $filters = []): array
    {
        $query = VisualMatch::query();
        if (! empty($filters['design_type'])) {
            $query->where('design_type', trim((string) $filters['design_type']));
        }
        if (! empty($filters['days']) && is_numeric($filters['days'])) {
            $query->where('created_at', '>=', now()->subDays(max(1, (int) $filters['days'])));
        }

        $matches = $query->get();
        $total = $matches->count();

        $matchedCount = 0;
        $noMatchCount = 0;
        $clarCount = 0;
        $feedbackTotal = 0;
        $styleRejectionCount = 0;
        $nonStyleFeedbackCount = 0;
        $reasonCounts = [];
        $rejectedByTopStyle = [];
        $elapsedSum = 0.0;
        $elapsedCount = 0;

        foreach (VisualMatchFeedbackReason::cases() as $r) {
            $reasonCounts[$r->value] = 0;
        }

        foreach ($matches as $m) {
            $decision = $m->decision instanceof VisualMatchDecision ? $m->decision->value : (string) $m->decision;
            if ($decision === VisualMatchDecision::Matched->value) {
                $matchedCount++;
            } elseif ($decision === VisualMatchDecision::NoMatch->value) {
                $noMatchCount++;
            } elseif ($decision === VisualMatchDecision::NeedsClarification->value) {
                $clarCount++;
            }

            if ($m->elapsed_ms !== null) {
                $elapsedSum += (float) $m->elapsed_ms;
                $elapsedCount++;
            }

            $reasonEnum = $m->feedback_reason instanceof VisualMatchFeedbackReason
                ? $m->feedback_reason
                : (is_string($m->feedback_reason) ? VisualMatchFeedbackReason::tryFrom($m->feedback_reason) : null);

            if ($reasonEnum !== null) {
                $feedbackTotal++;
                $reasonCounts[$reasonEnum->value] = ($reasonCounts[$reasonEnum->value] ?? 0) + 1;

                if ($reasonEnum->countsAsStyleRejection()) {
                    $styleRejectionCount++;
                    $topCand = is_array($m->candidates_json) ? ($m->candidates_json[0] ?? null) : null;
                    $sid = (int) ($topCand['style_id'] ?? $m->selected_style_id ?? 0);
                    if ($sid > 0) {
                        if (! isset($rejectedByTopStyle[$sid])) {
                            $rejectedByTopStyle[$sid] = [
                                'style_id'            => $sid,
                                'style_name'          => (string) ($topCand['style_name'] ?? "Style #{$sid}"),
                                'wrong_style_count'   => 0,
                                'distinct_case_count' => 0,
                                '_cases'              => [],
                            ];
                        }
                        $rejectedByTopStyle[$sid]['wrong_style_count']++;
                        $caseKey = trim((string) ($m->case_id ?: ('match-' . $m->id)));
                        $rejectedByTopStyle[$sid]['_cases'][$caseKey] = true;
                    }
                } else {
                    $nonStyleFeedbackCount++;
                }
            }
        }

        $topRejected = [];
        foreach ($rejectedByTopStyle as $entry) {
            $entry['distinct_case_count'] = count($entry['_cases']);
            unset($entry['_cases']);
            $topRejected[] = $entry;
        }
        usort($topRejected, static fn (array $a, array $b): int => $b['wrong_style_count'] <=> $a['wrong_style_count']);

        $byReason = [];
        foreach (VisualMatchFeedbackReason::cases() as $r) {
            $byReason[] = [
                'value'                     => $r->value,
                'label'                     => $r->label(),
                'count'                     => $reasonCounts[$r->value] ?? 0,
                'counts_as_style_rejection' => $r->countsAsStyleRejection(),
            ];
        }

        return [
            'total_matches'            => $total,
            'matched_count'            => $matchedCount,
            'no_match_count'           => $noMatchCount,
            'clarification_count'      => $clarCount,
            'feedback_total'           => $feedbackTotal,
            'style_rejection_count'    => $styleRejectionCount,
            'non_style_feedback_count' => $nonStyleFeedbackCount,
            'style_rejection_rate'     => $matchedCount > 0 ? round(($styleRejectionCount / $matchedCount) * 100.0, 2) : 0.0,
            'avg_elapsed_ms'           => $elapsedCount > 0 ? round($elapsedSum / $elapsedCount, 2) : 0.0,
            'by_reason'                => $byReason,
            'top_rejected_styles'      => array_slice($topRejected, 0, 10),
        ];
    }

    /**
     * CHỨC NĂNG: Định dạng 1 bản ghi `VisualMatch` trả về API kèm cờ `counts_as_style_rejection`.
     *
     * @return array<string, mixed>
     */
    public function formatMatch(VisualMatch $match): array
    {
        $reason = $match->feedback_reason instanceof VisualMatchFeedbackReason
            ? $match->feedback_reason
            : (is_string($match->feedback_reason) ? VisualMatchFeedbackReason::tryFrom($match->feedback_reason) : null);

        return [
            'id'                        => $match->id,
            'case_id'                   => $match->case_id,
            'query_mode'                => $match->query_mode instanceof \BackedEnum ? $match->query_mode->value : (string) $match->query_mode,
            'design_type'               => $match->design_type,
            'query_text'                => $match->query_text,
            'query_reference_id'        => $match->query_reference_id,
            'decision'                  => $match->decision instanceof \BackedEnum ? $match->decision->value : (string) $match->decision,
            'candidates'                => is_array($match->candidates_json) ? $match->candidates_json : [],
            'selected_style_id'         => $match->selected_style_id,
            'selected_style_name'       => $match->selectedStyle?->name,
            'selected_style_version'    => $match->selected_style_version,
            'selected_at'               => $match->selected_at?->toISOString(),
            'feedback_reason'           => $reason?->value,
            'feedback_reason_label'     => $reason?->label(),
            'counts_as_style_rejection' => $reason?->countsAsStyleRejection() ?? false,
            'feedback_note'             => $match->feedback_note,
            'feedback_at'               => $match->feedback_at?->toISOString(),
            'elapsed_ms'                => $match->elapsed_ms,
            'created_at'                => $match->created_at?->toISOString(),
        ];
    }

    /** @return list<array{value: string, label: string, counts_as_style_rejection: bool}> */
    public function reasonOptions(): array
    {
        return array_map(static fn (VisualMatchFeedbackReason $r): array => [
            'value'                     => $r->value,
            'label'                     => $r->label(),
            'counts_as_style_rejection' => $r->countsAsStyleRejection(),
        ], VisualMatchFeedbackReason::cases());
    }
}
