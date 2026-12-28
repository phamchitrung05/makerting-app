<?php

namespace Modules\VisualStyle\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến (`readonly class`) đóng gói kết quả tìm
 * kiếm & xếp hạng Top 3 Visual Style trả ra từ `VisualStyleMatchService`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): khởi tạo quyết định (`matched`/`no_match`/`needs_clarification`),
 *   danh sách tối đa 3 ứng viên, kênh bật/tắt, xung đột và câu hỏi làm rõ.
 * - toArray(): xuất mảng chuẩn hóa khóa snake_case cho API, Playground & AI Tool.
 * =====================================================================
 */
readonly class VisualStyleMatchResultDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO kết quả tìm kiếm Style.
     * INPUT : matchId, queryMode, decision, candidates, parsedBrief, activeChannels,
     *         disabledChannels, conflicts, clarificationQuestions, elapsedMs.
     * OUTPUT: Instance bất biến `VisualStyleMatchResultDto`. SIDE EFFECT: không.
     *
     * @param  list<array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $parsedBrief
     * @param  list<string>  $activeChannels
     * @param  array<string, string>  $disabledChannels
     * @param  list<array<string, mixed>>  $conflicts
     * @param  list<string>  $clarificationQuestions
     */
    public function __construct(
        public ?int $matchId,
        public string $queryMode,
        public string $decision,
        public array $candidates,
        public array $parsedBrief,
        public array $activeChannels,
        public array $disabledChannels,
        public array $conflicts = [],
        public array $clarificationQuestions = [],
        public float $elapsedMs = 0.0,
    ) {}

    /**
     * CHỨC NĂNG: Xuất kết quả sang mảng JSON ổn định dùng cho API & Tool `visual_style.search`.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'match_id'                => $this->matchId,
            'query_mode'              => $this->queryMode,
            'decision'                => $this->decision,
            'candidates'              => $this->candidates,
            'parsed_brief'            => $this->parsedBrief,
            'active_channels'         => $this->activeChannels,
            'disabled_channels'       => $this->disabledChannels,
            'conflicts'               => $this->conflicts,
            'clarification_questions' => $this->clarificationQuestions,
            'elapsed_ms'              => $this->elapsedMs,
        ];
    }
}
