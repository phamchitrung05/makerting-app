<?php

namespace Modules\AiWorkflow\Services\Nodes\Support;

use Illuminate\Support\Str;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\Core\Contracts\WritingStyleProviderContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phân giải Danh tính Agent Kênh, Văn phong, Ngữ cảnh
 * ô chat (6 lớp Memory) và Tri thức nhanh (`ChannelPersonaPromptResolver`)
 * dùng chung cho `AgentStep`, `CollectBrief` và `FollowupWait`.
 * =====================================================================
 *
 * Bảo đảm mô hình **"Workflow Trung lập — 1 Nhân vật, Có Đường ray"**:
 * khi 1 Workflow được gắn vào kênh của Hoa hay Hùng, mọi câu chữ gửi khách
 * đều giữ đúng tính cách, tên xưng hô, `WritingProfile`, lịch sử cuốn chiếu
 * và tri thức được phép đọc của đúng Agent quản lý kênh đó.
 * =====================================================================
 */
class ChannelPersonaPromptResolver
{
    /**
     * Phân giải mã `AiAgent` của kênh theo thứ tự ưu tiên:
     * payload lượt hiện tại -> `state.channel_agent.agent_code` -> `$fallbackCode`.
     *
     * @param  array<string, mixed>  $state
     */
    public function resolveChannelAgentCode(
        array $state,
        WorkflowDispatchInputDto $input,
        ?string $fallbackCode = null,
    ): ?string {
        $candidates = [
            $input->payload['channel_agent_code'] ?? null,
            data_get($state, 'channel_agent.agent_code'),
            $fallbackCode,
        ];

        foreach ($candidates as $raw) {
            $clean = trim((string) ($raw ?? ''));
            if ($clean !== '') {
                return $clean;
            }
        }

        return null;
    }

    /**
     * Phân giải tên xưng hô nhân vật (`ai_persona_name`) của kênh.
     *
     * @param  array<string, mixed>  $state
     */
    public function resolvePersonaName(
        array $state,
        WorkflowDispatchInputDto $input,
        ?AiAgent $agent = null,
    ): ?string {
        $candidates = [
            $input->payload['ai_persona_name'] ?? null,
            data_get($state, 'channel_agent.persona_name'),
        ];

        foreach ($candidates as $raw) {
            $clean = trim((string) ($raw ?? ''));
            if ($clean !== '') {
                return $clean;
            }
        }

        return $agent?->name ? trim((string) $agent->name) : null;
    }

    /**
     * Phân giải `writing_profile_id` theo thứ tự ưu tiên:
     * cấu hình riêng trên Node -> kênh hiện tại -> snapshot `state.channel_agent` -> Agent.
     *
     * @param  array<string, mixed>  $nodeData
     * @param  array<string, mixed>  $state
     */
    public function resolveWritingProfileId(
        array $nodeData,
        array $state,
        WorkflowDispatchInputDto $input,
        ?AiAgent $agent = null,
    ): ?int {
        $candidates = [
            $nodeData['writing_profile_id'] ?? null,
            $input->payload['writing_profile_id'] ?? null,
            data_get($state, 'channel_agent.writing_profile_id'),
            $agent?->writing_profile_id,
        ];

        foreach ($candidates as $raw) {
            if (is_numeric($raw) && (int) $raw > 0) {
                return (int) $raw;
            }
        }

        return null;
    }

    /**
     * Nạp an toàn bản ghi `AiAgent` đang hoạt động từ DB (trả null nếu không tồn tại hoặc đang tắt).
     */
    public function resolveAgentRecord(?string $agentCode): ?AiAgent
    {
        $clean = trim((string) ($agentCode ?? ''));
        if ($clean === '' || ! class_exists(AiAgent::class)) {
            return null;
        }

        try {
            return AiAgent::query()
                ->where('code', $clean)
                ->where('is_active', true)
                ->first();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Dựng khối System Prompt giữ tính cách + tên nhân vật + `WritingProfile` cho node nhẹ
     * (`CollectBrief`, `FollowupWait`) mà không phá vỡ định dạng JSON đầu ra của node.
     */
    public function buildPersonaSystemSection(
        ?AiAgent $agent,
        ?string $personaName,
        ?int $writingProfileId,
    ): ?string {
        $parts = [];

        if ($personaName !== null && trim($personaName) !== '') {
            $parts[] = "DANH TÍNH NHÂN VẬT KÊNH CHAT:\n- Tên xưng hô của bạn: {$personaName} (giữ tự nhiên như nhân viên thật của shop, nhất quán 1 cặp đại từ xưng hô).";
        }

        if ($agent !== null && trim((string) $agent->system_prompt) !== '') {
            $excerpt = Str::limit(trim((string) $agent->system_prompt), 1200, '...');
            $parts[] = "TÍNH CÁCH & CHỈ DẪN CỐT LÕI CỦA AGENT ({$agent->name}):\n{$excerpt}";
        }

        if ($writingProfileId !== null && $writingProfileId > 0 && app()->bound(WritingStyleProviderContract::class)) {
            try {
                $stylePrompt = app(WritingStyleProviderContract::class)->renderPromptSection($writingProfileId);
                if ($stylePrompt !== null && trim($stylePrompt) !== '') {
                    $parts[] = $stylePrompt;
                }
            } catch (Throwable) {
                // Bỏ qua an toàn nếu hồ sơ văn phong đã bị xóa.
            }
        }

        return $parts !== [] ? implode("\n\n", $parts) : null;
    }

    /**
     * Tra nhanh top N mục Tri thức (`AiAgentKnowledgeItem`) trong phạm vi `allowedKnowledgeDomains`
     * của Agent kênh để giải đáp thắc mắc phụ của khách ngay trong bước `CollectBrief` (`0 token`).
     *
     * @return list<array{title: string, content: string}>
     */
    public function searchRelevantKnowledge(?AiAgent $agent, string $message, int $limit = 3): array
    {
        $cleanMsg = trim($message);
        if ($cleanMsg === '' || ! class_exists(AiAgentKnowledgeItem::class)) {
            return [];
        }

        $tokens = $this->extractSearchTokens($cleanMsg);
        if ($tokens === []) {
            return [];
        }

        try {
            $domains = $agent !== null ? $agent->allowedKnowledgeDomains() : ['chung_toan_shop'];
            $items = AiAgentKnowledgeItem::query()
                ->approved()
                ->forDomains($domains)
                ->orderByDesc('usage_count')
                ->limit(40)
                ->get(['title_or_question', 'content_or_answer']);

            $scored = [];
            foreach ($items as $item) {
                $title = trim((string) ($item->title_or_question ?? ''));
                $body = trim((string) ($item->content_or_answer ?? ''));
                $haystack = mb_strtolower($title . ' ' . $body, 'UTF-8');
                $score = 0;
                foreach ($tokens as $tok) {
                    if (str_contains($haystack, $tok)) {
                        $score++;
                    }
                }
                if ($score > 0) {
                    $scored[] = [
                        'score'   => $score,
                        'title'   => $title,
                        'content' => Str::limit($body, 320, '...'),
                    ];
                }
            }

            usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

            return array_map(
                static fn (array $row): array => ['title' => $row['title'], 'content' => $row['content']],
                array_slice($scored, 0, max(1, $limit)),
            );
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Trích ngữ cảnh ô chat 6 lớp (hoặc bản rút gọn gồm CRM + Lịch sử cuốn chiếu + tin gần nhất).
     */
    public function extractConversationContext(WorkflowDispatchInputDto $input, bool $compact = false): ?string
    {
        $key = $compact ? 'conversation_history_compact' : 'conversation_context';
        $raw = $input->payload[$key] ?? ($compact ? ($input->payload['conversation_context'] ?? null) : null);
        $clean = trim((string) ($raw ?? ''));

        return $clean !== '' ? $clean : null;
    }

    /**
     * Trích xuất file/ảnh đính kèm (ví dụ ảnh mockup `media.generate_image` hoặc phiếu báo giá PNG)
     * từ `toolTraces` của lượt chạy Agent — tương thích cả dạng `attachment`/`attachments` lẫn
     * dạng phẳng `{ media_asset_id, url }` của `AuthorizedSdkToolWrapper` (`status = ok | succeeded`).
     *
     * @param  list<array<string, mixed>>  $toolTraces
     * @return list<array<string, mixed>>
     */
    public function extractAttachmentsFromTraces(array $toolTraces): array
    {
        $attachments = [];
        $autoAttachTools = ['media.generate_image', 'media.attach_library_image', 'order.render_quote_image'];

        foreach ($toolTraces as $trace) {
            if (! is_array($trace)) {
                continue;
            }
            $status = strtolower(trim((string) ($trace['status'] ?? '')));
            if ($status !== '' && ! in_array($status, ['ok', 'succeeded'], true)) {
                continue;
            }

            $raw = $trace['result_data'] ?? ($trace['result_preview'] ?? ($trace['result'] ?? null));
            $decoded = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
            if (! is_array($decoded)) {
                continue;
            }
            if ($status === '' && array_key_exists('ok', $decoded) && $decoded['ok'] !== true) {
                continue;
            }

            $toolKey = (string) ($trace['tool_key'] ?? ($trace['tool'] ?? ''));

            if (is_array($decoded['attachment'] ?? null)) {
                $att = $decoded['attachment'];
                if ($toolKey !== '' && ! isset($att['source_tool'])) {
                    $att['source_tool'] = $toolKey;
                }
                $attachments[] = $att;
            } elseif (is_array($decoded['attachments'] ?? null)) {
                foreach ($decoded['attachments'] as $att) {
                    if (is_array($att)) {
                        if ($toolKey !== '' && ! isset($att['source_tool'])) {
                            $att['source_tool'] = $toolKey;
                        }
                        $attachments[] = $att;
                    }
                }
            } else {
                $hasAssetOrUrl = ! empty($decoded['media_asset_id']) || ! empty($decoded['url']);
                if ($hasAssetOrUrl && ($toolKey === '' || in_array($toolKey, $autoAttachTools, true))) {
                    $attachments[] = array_filter([
                        'type'           => (string) ($decoded['type'] ?? 'image'),
                        'media_asset_id' => isset($decoded['media_asset_id']) ? (int) $decoded['media_asset_id'] : null,
                        'url'            => isset($decoded['url']) ? trim((string) $decoded['url']) : null,
                        'name'           => isset($decoded['name']) ? trim((string) $decoded['name']) : null,
                        'folder'         => isset($decoded['folder']) ? trim((string) $decoded['folder']) : null,
                        'mime'           => isset($decoded['mime']) ? trim((string) $decoded['mime']) : (isset($decoded['mime_type']) ? trim((string) $decoded['mime_type']) : null),
                        'source_tool'    => $toolKey !== '' ? $toolKey : null,
                    ], static fn (mixed $v): bool => $v !== null && $v !== '');
                }
            }
        }

        return $attachments;
    }

    /**
     * Kiểm tra mã AI Agent có tồn tại trong DB hoặc Preset Registry không.
     */
    public function isKnownAgentCode(string $agentCode): bool
    {
        if (class_exists(AiAgent::class) && AiAgent::query()->where('code', $agentCode)->exists()) {
            return true;
        }

        if (class_exists(AgentPresetRegistry::class) && app()->bound(AgentPresetRegistry::class)) {
            return app(AgentPresetRegistry::class)->has($agentCode);
        }

        return ! class_exists(AiAgent::class);
    }

    /**
     * Lắp ghép prompt hoàn chỉnh cho `AgentStep`:
     * - Chế độ bình thường: bơm đủ 6 lớp ngữ cảnh ô chat (`AgentMemoryAssembler`) + tên nhân vật + nhiệm vụ chặng.
     * - Chế độ chuyên gia hậu trường (`background_return`): gọn sạch, không kèm luật chat khách hàng.
     */
    public function buildAgentStepPrompt(
        string $taskPrompt,
        ?string $personaName,
        WorkflowDispatchInputDto $input,
        bool $isBackgroundSpecialist,
    ): string {
        if ($isBackgroundSpecialist) {
            return "## YÊU CẦU CHUYÊN GIA HẬU TRƯỜNG (Trả kết quả nội bộ cho Agent tư vấn, KHÔNG xưng hô gửi thẳng khách)\n{$taskPrompt}";
        }

        $sections = [];
        $fullContext = $this->extractConversationContext($input, compact: false);
        if ($fullContext !== null) {
            $sections[] = $fullContext;
        }
        if ($personaName !== null && $personaName !== '') {
            $sections[] = "## DANH TÍNH NHÂN VẬT\n- Tên xưng hô của bạn trên kênh này: {$personaName}.";
        }
        $sections[] = "## NHIỆM VỤ CHẶNG QUY TRÌNH HIỆN TẠI\n{$taskPrompt}";

        return implode("\n\n", $sections);
    }

    /**
     * @return list<string>
     */
    private function extractSearchTokens(string $text): array
    {
        $lower = mb_strtolower($text, 'UTF-8');
        $parts = preg_split('/[\s,.;:!?()\/\[\]"\']+/', $lower) ?: [];
        $stopWords = ['cho', 'em', 'anh', 'chị', 'chi', 'mình', 'minh', 'bạn', 'ban', 'shop', 'ơi', 'oi', 'nha', 'nhé', 'nhe', 'với', 'voi', 'của', 'cua', 'là', 'la', 'có', 'co', 'không', 'khong', 'được', 'duoc', 'cần', 'can', 'muốn', 'muon', 'bao', 'nhiêu', 'nhieu'];

        $tokens = [];
        foreach ($parts as $p) {
            $w = trim($p);
            if (mb_strlen($w, 'UTF-8') >= 2 && ! in_array($w, $stopWords, true)) {
                $tokens[] = $w;
            }
        }

        return array_values(array_unique(array_slice($tokens, 0, 12)));
    }
}
