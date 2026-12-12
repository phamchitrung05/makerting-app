<?php

namespace Modules\OmniInbox\Ai\Memory;

use Illuminate\Support\Collection;
use Modules\OmniInbox\Ai\Tools\UpdateContactInfoTool;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\VisualStyleSnapshotService;
use Modules\WritingStyle\DTOs\WritingProfileSnapshotDto;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\WritingProfileSnapshotService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ lắp ghép ngữ cảnh & Memory 6 phần (`AgentMemoryAssembler`)
 * thành prompt hoàn chỉnh đưa vào `AgentStudioRunner`.
 * =====================================================================
 *
 * Kết hợp các tầng Memory đã tách riêng:
 * 1. `CustomerProfileMemory`     — hồ sơ khách hàng & ngữ cảnh kênh/nhóm.
 * 2. `OmniInboxConfigService`    — chỉ dẫn bán hàng chung, kịch bản đặc biệt, câu chào đầu.
 * 3. `WritingStyle` Snapshot     — DNA văn phong & đoạn neo nhịp điệu.
 * 4. `VisualStyle` Snapshot      — DNA hình ảnh & trạng thái cho phép sinh mockup.
 * 5. `ConversationInsightMemory` — tiến độ Bộ sườn Công việc 3 chặng.
 * 6. `ConversationWindowMemory`  — lịch sử chat phân vùng theo mốc đã xem của nhân viên.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - buildPrompt(): lắp ghép toàn bộ 6 phần ngữ cảnh + khối YÊU CẦU cho lượt chạy AI.
 * - buildSalesInstructionsSection(): dựng mục chỉ dẫn bán hàng chung & tình huống đặc biệt.
 * - buildWritingStyleSection(): dựng mục hồ sơ giọng văn áp dụng.
 * - buildVisualStyleSection(): dựng mục phong cách hình ảnh / mockup mặc định.
 * - buildTaskRequirementSection(): dựng khối YÊU CẦU cho chế độ `analysis_only` hoặc trả lời khách.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Channel, Conversation, WritingProfile/Snapshot, VisualStyle, windowBundle, flags.
 * - OUTPUT: Chuỗi prompt Markdown hoàn chỉnh gửi tới `AgentStudioRunner`.
 * =====================================================================
 */
class AgentMemoryAssembler
{
    public function __construct(
        protected readonly OmniInboxConfigService $config,
        protected readonly CustomerProfileMemory $customerProfileMemory,
        protected readonly ConversationInsightMemory $insightMemory,
        protected readonly ConversationWindowMemory $windowMemory,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Tổng hợp prompt 6 phần đưa vào `AgentStudioRunner` (kèm phân vùng
     * trước/sau dấu kẹp đã xem và trạng thái Bộ sườn Công việc 3 chặng).
     * =====================================================================
     *
     * @param  array{seen: Collection<int, InboxMessage>, unseen: Collection<int, InboxMessage>, all: Collection<int, InboxMessage>, meta: array<string, mixed>}  $windowBundle
     */
    public function buildPrompt(
        InboxChannel $channel,
        InboxConversation $conversation,
        ?WritingProfile $writingProfile,
        ?VisualStyle $visualStyle,
        bool $autoImageAllowed,
        array $windowBundle,
        bool $analysisOnly = false,
        ?WritingProfileSnapshotDto $writingSnapshot = null,
    ): string {
        $sections = [
            $this->customerProfileMemory->formatSection($channel, $conversation),
        ];

        $instructionsSection = $this->buildSalesInstructionsSection();
        if ($instructionsSection !== null) {
            $sections[] = $instructionsSection;
        }

        if ($writingProfile !== null) {
            $sections[] = $this->buildWritingStyleSection($writingProfile, $writingSnapshot);
        }

        $sections[] = $this->buildVisualStyleSection($visualStyle, $autoImageAllowed);
        $sections[] = $this->insightMemory->formatChecklistSection($conversation);
        $sections[] = $this->windowMemory->formatSection($conversation, $windowBundle);
        $sections[] = $this->buildTaskRequirementSection($channel, $conversation, $windowBundle, $analysisOnly);

        return implode("\n\n", $sections);
    }

    /**
     * CHỨC NĂNG: Dựng mục `## 2. CHỈ DẪN BÁN HÀNG CHUNG & KỊCH BẢN ĐẶC BIỆT` (nếu có cấu hình).
     * INPUT: không. OUTPUT: ?string.
     */
    protected function buildSalesInstructionsSection(): ?string
    {
        $instructionLines = [];
        if ($globalNotes = $this->config->globalSalesInstructions()) {
            $instructionLines[] = $globalNotes;
        }

        $specialCases = $this->config->specialCaseScenarios();
        if ($specialCases !== []) {
            $instructionLines[] = '### Tình huống đặc biệt (áp dụng khi đúng ngữ cảnh hội thoại)';
            foreach ($specialCases as $case) {
                $cond = $case['condition'] !== '' ? " (Khi: {$case['condition']})" : '';
                $instructionLines[] = "- **{$case['title']}**{$cond}: Dựa theo hướng dẫn sau để diễn đạt linh hoạt cho khớp văn phong: \"{$case['guidance']}\"";
            }
        }

        if ($instructionLines === []) {
            return null;
        }

        return "## 2. CHỈ DẪN BÁN HÀNG CHUNG & KỊCH BẢN ĐẶC BIỆT\n" . implode("\n", $instructionLines);
    }

    /**
     * CHỨC NĂNG: Dựng mục `## 3. HỒ SƠ GIỌNG VĂN ÁP DỤNG` từ `WritingProfile` / Snapshot DNA.
     * INPUT: WritingProfile $writingProfile, ?WritingProfileSnapshotDto $writingSnapshot. OUTPUT: string.
     */
    protected function buildWritingStyleSection(
        WritingProfile $writingProfile,
        ?WritingProfileSnapshotDto $writingSnapshot = null,
    ): string {
        try {
            $snapshot = $writingSnapshot ?? app(WritingProfileSnapshotService::class)->snapshot($writingProfile);
            $voiceLines = [
                "## 3. HỒ SƠ GIỌNG VĂN ÁP DỤNG (WritingStyle #{$writingProfile->id}: {$writingProfile->name})",
                $snapshot->compiledSystemPrompt,
            ];
            if ($snapshot->styleAnchors !== []) {
                $anchorExcerpts = array_map(
                    static fn (array $a): string => '- [' . ($a['role'] ?: 'mẫu') . '] ' . ($a['excerpt'] ?? ''),
                    array_slice($snapshot->styleAnchors, 0, 3)
                );
                $voiceLines[] = "Đoạn neo nhịp điệu (chỉ học nhịp, KHÔNG chép nguyên văn):\n" . implode("\n", $anchorExcerpts);
            }
            if ($snapshot->sourceSpecificItems !== []) {
                $voiceLines[] = 'Dữ kiện riêng bài mẫu (KHÔNG được lặp lại): ' . implode(', ', $snapshot->sourceSpecificItems);
            }

            return implode("\n\n", $voiceLines);
        } catch (Throwable) {
            return "## 3. WRITING PROFILE\n- writing_profile_id: {$writingProfile->id} ({$writingProfile->name})";
        }
    }

    /**
     * CHỨC NĂNG: Dựng mục `## 4. PHONG CÁCH HÌNH ẢNH MẶC ĐỊNH` từ `VisualStyle` và cờ sinh ảnh.
     * INPUT: ?VisualStyle $visualStyle, bool $autoImageAllowed. OUTPUT: string.
     */
    protected function buildVisualStyleSection(?VisualStyle $visualStyle, bool $autoImageAllowed): string
    {
        if ($visualStyle !== null) {
            try {
                $vSnap = app(VisualStyleSnapshotService::class)->snapshot($visualStyle);

                return implode("\n", [
                    "## 4. PHONG CÁCH HÌNH ẢNH MẶC ĐỊNH (VisualStyle #{$visualStyle->id}: {$visualStyle->name})",
                    '- Trạng thái cho phép AI tự sinh ảnh mockup (`ai_auto_generate_image`): ' . ($autoImageAllowed ? 'CÓ' : 'KHÔNG'),
                    '- Reference Media ID: ' . ($vSnap->referenceMediaId ?? 'Không có'),
                    '- Tóm tắt DNA hình ảnh: ' . json_encode($vSnap->dnaJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
            } catch (Throwable) {
                return "## 4. VISUAL STYLE\n- visual_style_id: {$visualStyle->id} ({$visualStyle->name}) | ai_auto_generate_image: " . ($autoImageAllowed ? 'CÓ' : 'KHÔNG');
            }
        }

        return "## 4. HÌNH ẢNH MOCKUP\n- ai_auto_generate_image: " . ($autoImageAllowed ? 'CÓ (chưa chỉ định Visual Style mặc định)' : 'KHÔNG');
    }

    /**
     * CHỨC NĂNG: Dựng khối `## YÊU CẦU` tùy theo chế độ chỉ phân tích (`analysis_only`) hay trả lời khách.
     *
     * @param  array{seen: Collection<int, InboxMessage>, unseen: Collection<int, InboxMessage>, all: Collection<int, InboxMessage>, meta: array<string, mixed>}  $windowBundle
     */
    protected function buildTaskRequirementSection(
        InboxChannel $channel,
        InboxConversation $conversation,
        array $windowBundle,
        bool $analysisOnly,
    ): string {
        $isGroup = $conversation->thread_type === 'group';
        $groupContactGuard = $isGroup
            ? ' Trong nhóm chat nhiều người, CHỈ cập nhật SĐT/liên hệ từ tin nhắn hoặc danh thiếp (`Danh thiếp liên hệ Zalo` có kèm `(SĐT: ...)`) do chính Khách hàng gửi; tuyệt đối KHÔNG lấy SĐT từ danh thiếp hay chữ ký của Chủ shop (`Chủ shop (Zalo)`) hoặc Nhân viên.'
            : '';

        $updateContactHint = class_exists(UpdateContactInfoTool::class)
            ? ' Nếu khách có nhắn hoặc cập nhật SĐT, gửi danh thiếp có kèm SĐT, địa chỉ, email hay tên thật, hãy gọi ngay `omni_inbox.update_contact_info` để lưu vào mục Thông tin khách hàng.' . $groupContactGuard
            : '';

        if ($analysisOnly) {
            return "## YÊU CẦU (CHẾ ĐỘ CHỈ PHÂN TÍCH — analysis_only)\n"
                . "Chỉ phân tích hội thoại cho AI Assistant, KHÔNG soạn tin gửi khách (`reply_text` đặt là chuỗi rỗng `\"\"`) và KHÔNG gọi `media.generate_image` hay `omni_inbox.escalate_to_staff`.{$updateContactHint}\n"
                . "- `summary`: tóm tắt cô đọng 2-4 câu phần `[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]` (nếu không có tin mới thì tóm tắt ngắn trạng thái hiện tại và ghi rõ chưa có tin mới).\n"
                . "- `stage_updates`: đánh giá đúng 3 chặng (`collect_customer_info`, `consult_and_close`, `after_sales_care`).\n"
                . "- `next_actions`: đề xuất 2-3 hành động cụ thể bám sát chặng đang cần hoàn thành tiếp theo.";
        }

        $isFirstOutboundReply = ! $conversation->messages()
            ->where('direction', MessageDirection::Outbound->value)
            ->exists();
        $firstGreeting = $this->config->firstReplyGreeting($channel);

        $greetingHint = '';
        if ($firstGreeting !== null) {
            $greetingHint = $isFirstOutboundReply
                ? " Đây là lượt phản hồi ĐẦU TIÊN của shop với khách hàng này (trước đó chưa có tin AI hay nhân viên trả lời): hãy mở đầu bằng cách diễn đạt tự nhiên, linh hoạt tương tự câu chào mẫu sau (tự điều chỉnh xưng hô và giọng điệu cho khớp với WritingStyle hiện tại, không rập khuôn từng chữ): \"{$firstGreeting}\", sau đó trả lời thẳng vào nội dung khách hỏi trong cùng 1 tin nhắn."
                : ' Hội thoại này đã có phản hồi trước đó từ shop, hãy trả lời tiếp mạch tự nhiên và không lặp lại lời chào giới thiệu bản thân.';
        }

        $latestMsg = $windowBundle['all']->last();
        $latestPayload = $latestMsg instanceof InboxMessage && is_array($latestMsg->platform_payload_json)
            ? $latestMsg->platform_payload_json
            : [];
        $ownerSummonHint = $isGroup && (($latestPayload['sender_role'] ?? null) === 'owner')
            ? ' Lưu ý: tin mới nhất là Chủ shop vừa @tag gọi trực tiếp bạn vào nhóm — hãy trả lời thẳng cho khách hàng trong nhóm theo yêu cầu của Chủ shop và câu hỏi của khách trước đó (không chỉ đáp "dạ vâng" với Chủ shop).'
            : '';

        return "## YÊU CẦU\n"
            . "Hãy trả về JSON chuẩn theo schema gồm `reply_text`, `summary`, `stage_updates` và `next_actions`:\n"
            . "- `reply_text`: soạn **1 câu trả lời trực tiếp, tự nhiên nhất gửi cho khách hàng** ngay sau tin nhắn mới nhất ở trên.{$ownerSummonHint}{$greetingHint}{$updateContactHint} Nếu cần kiểm tra thêm mẫu câu trả lời cũ hãy gọi `omni_inbox.search_approved_qa`; nếu ngoài khả năng xử lý hãy gọi `omni_inbox.escalate_to_staff`.\n"
            . "- `summary`: tóm tắt cô đọng 2-4 câu diễn biến mới trong phần `[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]`.\n"
            . "- `stage_updates`: cập nhật trạng thái hoàn thành 3 chặng bộ sườn.\n"
            . "- `next_actions`: đề xuất 2-3 hành động cụ thể bám sát chặng còn thiếu trong Bộ sườn 3 chặng.";
    }
}
