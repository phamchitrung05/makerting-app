<?php

namespace Modules\VisualStyle\Services\Matching;

use Illuminate\Support\Facades\Schema;
use Modules\VisualStyle\DTOs\VisualStyleMatchRequestDto;
use Modules\VisualStyle\DTOs\VisualStyleMatchResultDto;
use Modules\VisualStyle\Enums\VisualMatchDecision;
use Modules\VisualStyle\Enums\VisualMatchQueryMode;
use Modules\VisualStyle\Models\VisualMatch;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyle;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ điều phối Tìm kiếm & Xếp hạng 3 kiểu (`text`,
 * `image`, `hybrid`) cho thư viện Visual Style V2 (`VisualStyleMatchService`).
 * =====================================================================
 *
 * Bảo đảm chuẩn an toàn Giai đoạn 2:
 * - Tự nhận diện kiểu truy vấn (`text` / `image` / `hybrid`) và tự động vô hiệu
 *   tiêu chí ảnh tham khảo đã bị khách ghi đè (vd: vô hiệu `color_lab` khi khách
 *   gửi ảnh nền hồng nhưng yêu cầu đổi sang nền be).
 * - Khi yêu cầu có mâu thuẫn → trả `needs_clarification` kèm câu hỏi xác nhận.
 * - Khi không có ứng viên nào đạt ngưỡng → trả `no_match` an toàn, không bịa Style.
 * - Khi đạt ngưỡng → trả tối đa Top 3 ứng viên kèm lý do khớp & danh sách cần chỉnh,
 *   đồng thời lưu lịch sử audit vào `visual_matches` (nếu `persist = true`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận dịch vụ phân tích và chấm điểm.
 * - resolveQueryMode() / finalizeNoMatch(): phân loại và trả kết quả rỗng.
 * - match(): điểm vào chính chạy pipeline tìm kiếm 3 kiểu và trả `VisualStyleMatchResultDto`.
 * - resolveQueryReference(): nạp ảnh tham khảo an toàn, loại bỏ ảnh đã thu hồi (`revoked`).
 * - resolveChannels(): xác định kênh chấm đang bật và kênh bị tự động vô hiệu.
 * - persistAudit(): ghi bản ghi đối soát vào bảng `visual_matches`.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Truy vấn và thông số tìm mẫu.
 * - OUTPUT: Kết quả xếp hạng cùng ý màu đã chuẩn hóa.
 * =====================================================================
 */
class VisualStyleMatchService
{
    /** CHỨC NĂNG: Khởi tạo. INPUT: Parser và bộ chấm. OUTPUT: Dịch vụ tìm mẫu. */
    public function __construct(
        private readonly VisualBriefSignalParser $parser,
        private readonly VisualStyleMatchScorer $scorer,
    ) {}

    /**
     * CHỨC NĂNG: Chạy tìm kiếm & xếp hạng Top 3 Visual Style theo 3 kiểu (`text` / `image` / `hybrid`).
     * INPUT : VisualStyleMatchRequestDto $request.
     * OUTPUT: VisualStyleMatchResultDto.
     * SIDE EFFECT: Ghi 1 bản ghi audit vào `visual_matches` khi `$request->persist === true`.
     */
    public function match(VisualStyleMatchRequestDto $request): VisualStyleMatchResultDto
    {
        $startedAt = microtime(true);
        $queryText = trim((string) ($request->queryText ?? ''));
        [$queryReference, $referenceNotice] = $this->resolveQueryReference($request->queryReferenceId);

        $queryMode = $this->resolveQueryMode($queryText !== '', $queryReference !== null);
        $parsedBrief = $this->parser->parse(
            queryText: $queryText,
            explicitDesignType: $request->designType,
            explicitOverrides: $request->explicitOverrides,
            printProfile: $request->printProfile,
        );

        [$activeChannels, $disabledChannels] = $this->resolveChannels(
            queryMode: $queryMode,
            parsedBrief: $parsedBrief,
            queryReference: $queryReference,
            referenceNotice: $referenceNotice,
        );

        // 1. Có mâu thuẫn yêu cầu -> trả `needs_clarification` ngay, không ép chọn Style
        if ($parsedBrief['conflicts'] !== []) {
            $elapsed = round((microtime(true) - $startedAt) * 1000.0, 2);
            $matchId = $this->persistAudit(
                request: $request,
                queryMode: $queryMode,
                decision: VisualMatchDecision::NeedsClarification,
                candidates: [],
                parsedBrief: $parsedBrief,
                activeChannels: $activeChannels,
                disabledChannels: $disabledChannels,
                elapsedMs: $elapsed,
                validReferenceId: $queryReference?->id,
            );

            return new VisualStyleMatchResultDto(
                matchId: $matchId,
                queryMode: $queryMode->value,
                decision: VisualMatchDecision::NeedsClarification->value,
                candidates: [],
                parsedBrief: $parsedBrief,
                activeChannels: $activeChannels,
                disabledChannels: $disabledChannels,
                conflicts: $parsedBrief['conflicts'],
                clarificationQuestions: $parsedBrief['clarification_questions'],
                elapsedMs: $elapsed,
            );
        }

        // 2. Thiếu hoàn toàn tín hiệu truy vấn (cả brief và ảnh hợp lệ đều trống) -> `no_match`
        if ($activeChannels === []) {
            return $this->finalizeNoMatch($request, $queryMode, $parsedBrief, $activeChannels, $disabledChannels, $startedAt, $queryReference?->id);
        }

        // 3. Nạp kho Style đang hoạt động & chấm điểm đa kênh RRF có khử trùng họ ảnh
        $styles = VisualStyle::query()
            ->active()
            ->with(['tags', 'categories', 'embeddings', 'styleReferences.reference.latestAnalysis'])
            ->get();

        if ($styles->isEmpty()) {
            return $this->finalizeNoMatch($request, $queryMode, $parsedBrief, $activeChannels, $disabledChannels, $startedAt, $queryReference?->id);
        }

        $ranked = $this->scorer->scoreAndRank(
            styles: $styles,
            parsedBrief: $parsedBrief,
            queryReference: $queryReference,
            queryMode: $queryMode->value,
            activeChannels: $activeChannels,
            requestedDesignType: $request->designType,
        );

        $minMatchScore = (float) config('visualstyle.matching.min_match_score', 0.22);
        $minChannelScore = (float) config('visualstyle.matching.min_channel_score', 0.18);
        $maxCandidates = max(1, min(3, (int) config('visualstyle.matching.max_candidates', 3), $request->topK));

        $qualified = array_values(array_filter(
            $ranked,
            static function (array $item) use ($minMatchScore, $minChannelScore, $activeChannels): bool {
                $best = (float) ($item['best_raw_signal'] ?? 0.0);
                $norm = (float) ($item['normalized_score'] ?? 0.0);
                if ($best < $minMatchScore || $norm < $minChannelScore) {
                    return false;
                }

                // Chặn khớp nhầm thuần màu sắc (vd ảnh 3D neon có màu đen tình cờ trùng mực đen của tem tối giản)
                $hasStructuralChannel = in_array('description', $activeChannels, true) || in_array('dna_traits', $activeChannels, true);
                if ($hasStructuralChannel) {
                    $desc = (float) ($item['channel_scores']['description'] ?? 0.0);
                    $traits = (float) ($item['channel_scores']['dna_traits'] ?? 0.0);
                    if ($desc < $minChannelScore && $traits < $minChannelScore) {
                        return false;
                    }
                }

                return true;
            },
        ));
        $topCandidates = array_slice($qualified, 0, $maxCandidates);

        if ($topCandidates === []) {
            return $this->finalizeNoMatch($request, $queryMode, $parsedBrief, $activeChannels, $disabledChannels, $startedAt, $queryReference?->id);
        }

        $elapsed = round((microtime(true) - $startedAt) * 1000.0, 2);
        $matchId = $this->persistAudit(
            request: $request,
            queryMode: $queryMode,
            decision: VisualMatchDecision::Matched,
            candidates: $topCandidates,
            parsedBrief: $parsedBrief,
            activeChannels: $activeChannels,
            disabledChannels: $disabledChannels,
            elapsedMs: $elapsed,
            validReferenceId: $queryReference?->id,
        );

        return new VisualStyleMatchResultDto(
            matchId: $matchId,
            queryMode: $queryMode->value,
            decision: VisualMatchDecision::Matched->value,
            candidates: $topCandidates,
            parsedBrief: $parsedBrief,
            activeChannels: $activeChannels,
            disabledChannels: $disabledChannels,
            conflicts: [],
            clarificationQuestions: [],
            elapsedMs: $elapsed,
        );
    }

    /**
     * CHỨC NĂNG: Nạp ảnh tham khảo đầu vào và loại bỏ an toàn nếu ảnh đã bị thu hồi (`revoked`).
     * INPUT : ID ảnh. OUTPUT: Ảnh và lý do loại nếu có.
     *
     * @return array{0: ?VisualReference, 1: ?string}
     */
    private function resolveQueryReference(?int $referenceId): array
    {
        if ($referenceId === null || $referenceId <= 0) {
            return [null, null];
        }

        $ref = VisualReference::query()->with('latestAnalysis')->find($referenceId);
        if ($ref === null) {
            return [null, 'Ảnh tham khảo không tồn tại nên đã bỏ qua kênh ảnh.'];
        }
        if ($ref->status === VisualReference::STATUS_REVOKED) {
            return [null, 'Ảnh tham khảo đã bị thu hồi quyền sử dụng nên đã bị loại khỏi truy vấn.'];
        }

        return [$ref, null];
    }

    /** CHỨC NĂNG: Chọn kiểu truy vấn. INPUT: Cờ có chữ và ảnh. OUTPUT: Kiểu truy vấn. */
    private function resolveQueryMode(bool $hasText, bool $hasReference): VisualMatchQueryMode
    {
        if ($hasText && $hasReference) {
            return VisualMatchQueryMode::Hybrid;
        }
        if ($hasReference) {
            return VisualMatchQueryMode::Image;
        }

        return VisualMatchQueryMode::Text;
    }

    /**
     * CHỨC NĂNG: Xác định kênh đang hoạt động và kênh tự động vô hiệu theo ghi đè của khách.
     * INPUT : Kiểu truy vấn, brief và nguồn ảnh. OUTPUT: Kênh dùng và kênh loại.
     *
     * @param  array<string, mixed>  $parsedBrief
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private function resolveChannels(
        VisualMatchQueryMode $queryMode,
        array $parsedBrief,
        ?VisualReference $queryReference,
        ?string $referenceNotice,
    ): array {
        $active = [];
        $disabled = [];

        if ($referenceNotice !== null) {
            $disabled['query_reference'] = $referenceNotice;
        }

        $hasText = trim((string) ($parsedBrief['raw_text'] ?? '')) !== '';
        $hasRefAnalysis = $queryReference !== null
            && $queryReference->latestAnalysis !== null
            && ! $queryReference->latestAnalysis->is_stale
            && is_array($queryReference->latestAnalysis->raw_dna_json)
            && $queryReference->latestAnalysis->raw_dna_json !== [];
        $hasRefPalette = $queryReference !== null
            && is_array($queryReference->python_metrics_json['palette'] ?? null)
            && $queryReference->python_metrics_json['palette'] !== [];

        if ($hasText || $hasRefAnalysis) {
            $active[] = 'description';
        }

        $hasDnaSignals = ! empty($parsedBrief['dna_signals'])
            || ! empty($parsedBrief['inferred_design_type'])
            || $hasRefAnalysis;
        if ($hasDnaSignals) {
            $active[] = 'dna_traits';
        }

        $colorOverridden = (bool) ($parsedBrief['overrides']['color_overridden'] ?? false);
        if ($queryMode === VisualMatchQueryMode::Hybrid && $colorOverridden) {
            // Quy tắc Task 2.2: khách đã ghi đè màu/nền -> tự vô hiệu tiêu chí màu ảnh tham khảo gốc
            $disabled['color_lab'] = 'Đã tự động vô hiệu kênh màu ảnh tham khảo vì khách yêu cầu đổi màu/nền theo brief mới.';
        } elseif ($queryMode === VisualMatchQueryMode::Image && $hasRefPalette) {
            $active[] = 'color_lab';
        } elseif ($queryMode === VisualMatchQueryMode::Hybrid && $hasRefPalette) {
            $active[] = 'color_lab';
        } elseif ($queryMode === VisualMatchQueryMode::Text && ! empty($parsedBrief['target_palette_lab'])) {
            $active[] = 'color_lab';
        }

        // Kênh image_vector (CLIP/SigLIP) đang giữ chỗ ở trọng số 3.0 cho giai đoạn sau
        $disabled['image_vector'] = 'Kênh vector ảnh CLIP/SigLIP đang ở chế độ dự phòng (chưa nạp mô hình cục bộ).';

        return [$active, $disabled];
    }

    /**
     * CHỨC NĂNG: Kết thúc khi không có mẫu khớp. INPUT: Truy vấn, tín hiệu và kênh chấm.
     * OUTPUT: Kết quả rỗng. SIDE EFFECT: Ghi lịch sử nếu được yêu cầu.
     * @param  array<string, mixed>  $parsedBrief
     * @param  list<string>  $activeChannels
     * @param  array<string, string>  $disabledChannels
     */
    private function finalizeNoMatch(
        VisualStyleMatchRequestDto $request,
        VisualMatchQueryMode $queryMode,
        array $parsedBrief,
        array $activeChannels,
        array $disabledChannels,
        float $startedAt,
        ?int $validReferenceId,
    ): VisualStyleMatchResultDto {
        $elapsed = round((microtime(true) - $startedAt) * 1000.0, 2);
        $matchId = $this->persistAudit(
            request: $request,
            queryMode: $queryMode,
            decision: VisualMatchDecision::NoMatch,
            candidates: [],
            parsedBrief: $parsedBrief,
            activeChannels: $activeChannels,
            disabledChannels: $disabledChannels,
            elapsedMs: $elapsed,
            validReferenceId: $validReferenceId,
        );

        return new VisualStyleMatchResultDto(
            matchId: $matchId,
            queryMode: $queryMode->value,
            decision: VisualMatchDecision::NoMatch->value,
            candidates: [],
            parsedBrief: $parsedBrief,
            activeChannels: $activeChannels,
            disabledChannels: $disabledChannels,
            conflicts: [],
            clarificationQuestions: [],
            elapsedMs: $elapsed,
        );
    }

    /**
     * CHỨC NĂNG: Lưu bản ghi audit truy vấn tìm kiếm vào bảng `visual_matches` khi `persist = true`.
     * INPUT : Truy vấn, ý màu, ứng viên và quyết định. OUTPUT: ID hoặc null.
     * SIDE EFFECT: Ghi lịch sử vào visual_matches.
     *
     * @param  list<array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $parsedBrief
     * @param  list<string>  $activeChannels
     * @param  array<string, string>  $disabledChannels
     */
    private function persistAudit(
        VisualStyleMatchRequestDto $request,
        VisualMatchQueryMode $queryMode,
        VisualMatchDecision $decision,
        array $candidates,
        array $parsedBrief,
        array $activeChannels,
        array $disabledChannels,
        float $elapsedMs,
        ?int $validReferenceId,
    ): ?int {
        if (! $request->persist || ! Schema::hasTable('visual_matches')) {
            return null;
        }

        $record = VisualMatch::query()->create([
            'case_id'                => $request->caseId,
            'query_mode'             => $queryMode->value,
            'design_type'            => $request->designType ?: ($parsedBrief['inferred_design_type'] ?? null),
            'query_text'             => $request->queryText,
            'query_reference_id'     => $validReferenceId,
            'query_constraints_json' => [
                'overrides'         => $parsedBrief['overrides'] ?? [],
                'color_intent'      => $parsedBrief['color_intent'] ?? [],
                'kept_sections'     => $parsedBrief['kept_sections'] ?? [],
                'dimensions_mm'     => $parsedBrief['dimensions_mm'] ?? null,
                'print_profile'     => $request->printProfile,
                'active_channels'   => $activeChannels,
                'disabled_channels' => $disabledChannels,
                'conflicts'         => $parsedBrief['conflicts'] ?? [],
            ],
            'decision'               => $decision->value,
            'candidates_json'        => $candidates,
            'elapsed_ms'             => $elapsedMs,
            'created_by'             => $request->userId,
        ]);

        return (int) $record->id;
    }
}
