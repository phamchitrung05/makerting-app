<?php

namespace Modules\AiAgentStudio\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng khớp Tình huống (`ScenarioMatcherContract`)
 * giúp các module tầng trên (`OmniInbox`) lấy tối đa 1–2 hướng dẫn ứng
 * xử ngắn gọn từ các Thẻ Tình huống đã duyệt cho Agent đang chạy.
 * =====================================================================
 */
interface ScenarioMatcherContract
{
    /**
     * Tìm tối đa `$limit` (mặc định 2) Tình huống đã duyệt khớp với bối cảnh chat hiện tại.
     * Trả mảng rỗng ngay nếu Agent chưa bật `scenarios_enabled` hoặc không khớp.
     *
     * @param  list<string>  $domains
     * @return list<array<string, mixed>>
     */
    public function matchForAgent(
        ?int $agentId,
        string $contextText,
        array $domains = ['chuyen_mon_tu_van'],
        int $limit = 2,
    ): array;

    /**
     * Biên dịch danh sách Tình huống khớp thành khối hướng dẫn mềm ngắn gọn kẹp vào prompt.
     *
     * @param  list<array<string, mixed>>  $matchedScenarios
     */
    public function formatPromptSection(array $matchedScenarios): ?string;
}
