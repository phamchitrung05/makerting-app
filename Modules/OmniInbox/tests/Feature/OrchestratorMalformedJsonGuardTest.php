<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationAiOrchestrator;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử chốt chặn chống rò rỉ JSON hỏng từ LLM/proxy
 * trong `ConversationAiOrchestrator::parseAgentOutput()`.
 * =====================================================================
 *
 * Bao phủ 4 tình huống thực tế:
 * 1. JSON bị hỏng cú pháp ở phần đuôi (`...,"}`) nhưng `"reply_text"` vẫn hoàn chỉnh
 *    (tái hiện ca KHÁCH LÊ TIẾN - SÔNG CẦU trên XPIKI claude-sonnet-5-5) -> bóc tách
 *    sạch `reply_text` và `summary`, không lọt JSON thô.
 * 2. JSON hỏng nặng không trích được `reply_text` (cắt cụt giữa chừng hoặc thiếu khóa
 *    `reply_text`) -> chặn tuyệt đối ở cả `ai_auto` lẫn `ai_draft`, không bắn JSON ra ngoài.
 * 3. Văn xuôi ở đầu kèm khối ` ```json ` bị cắt cụt ở cuối -> giữ văn xuôi sạch, bỏ block JSON.
 * 4. Văn bản thuần tiếng Việt không phải JSON -> vẫn hoạt động bình thường.
 * =====================================================================
 */
class OrchestratorMalformedJsonGuardTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Tạo fixture kênh, khách hàng, hội thoại và 1 tin nhắn đến để chạy orchestrator.
     * INPUT: string $aiMode. OUTPUT: InboxConversation.
     */
    protected function makeConversationFixture(string $aiMode = ConversationAiMode::AiAuto->value): InboxConversation
    {
        $admin = User::query()->create([
            'name'      => 'Admin Test',
            'email'     => 'admin-json-guard-' . uniqid() . '@example.com',
            'password'  => Hash::make('secret123'),
            'is_active' => true,
        ]);

        $channel = InboxChannel::query()->create([
            'code'                => 'zalo-json-guard-' . uniqid(),
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => '617393004545834671',
            'name'                => 'In Ấn Malibu Print',
            'default_ai_mode'     => $aiMode,
            'created_by'          => $admin->id,
        ]);

        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'cust_' . uniqid(),
            'display_name'     => 'KHÁCH LÊ TIẾN - SÔNG CẦU',
        ]);

        $conv = InboxConversation::query()->create([
            'inbox_channel_id'         => $channel->id,
            'inbox_contact_id'         => $contact->id,
            'thread_type'              => 'user',
            'status'                   => 'open',
            'ai_mode'                  => $aiMode,
            'last_customer_message_at' => now(),
        ]);

        InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Anh gửi thêm loạt ảnh nguyên liệu thực tế nè',
            'sent_at'         => now(),
        ]);

        return $conv;
    }

    /**
     * CHỨC NĂNG: Tái hiện ca XPIKI trả JSON lỗi ở đuôi (`...,"}`) — phải phục hồi sạch `reply_text`
     * và không để lọt chuỗi JSON vào `pending_ai_draft_text`.
     */
    public function test_recovers_clean_reply_text_from_truncated_tail_json_without_leaking_json(): void
    {
        Queue::fake();
        $conv = $this->makeConversationFixture(ConversationAiMode::AiDraft->value);

        $malformedXpikiJson = '{"next_actions":[{"category":"ops","priority":"high","stage_key":"consult_and_close","title":"Lên lại mockup tem Lebon Yogurt"}],"reply_text":"Dạ em nhận được hết hình nguyên liệu của anh rồi nhen, để bên em lên lại mẫu dạng hình thực tế theo tone xanh lá rồi gửi anh xem nha","stage_updates":{"after_sales_care":false,"collect_customer_info":true,"consult_and_close":false},"summary":"Khách hàng Nguyễn Lê Tiến gửi thêm 9 hình ảnh nguyên liệu thực tế \"Lebon Yogurt\".","}';

        $runner = $this->mock(AgentStudioRunner::class);
        $runner->shouldReceive('runSync')->once()->andReturn(new AgentRunResultDto(
            executionId: 'exec-xpiki-trunc',
            agentId: 1,
            agentCode: 'omni_inbox.sales_consultant',
            conversationId: null,
            text: $malformedXpikiJson,
            structuredData: [],
            aiRunId: 'run-xpiki-trunc',
        ));

        $res = app(ConversationAiOrchestrator::class)->handleConversation(
            conversationId: $conv->id,
            forceDraftOnly: true,
        );

        $this->assertSame('draft_saved', $res['status']);
        $this->assertSame(
            'Dạ em nhận được hết hình nguyên liệu của anh rồi nhen, để bên em lên lại mẫu dạng hình thực tế theo tone xanh lá rồi gửi anh xem nha',
            $res['draft_text']
        );
        $this->assertStringNotContainsString('"next_actions"', (string) $conv->fresh()->pending_ai_draft_text);
        $this->assertStringNotContainsString('{', (string) $conv->fresh()->pending_ai_draft_text);
        $this->assertSame(
            'Khách hàng Nguyễn Lê Tiến gửi thêm 9 hình ảnh nguyên liệu thực tế "Lebon Yogurt".',
            $conv->fresh()->ai_insights_json['summary'] ?? null
        );
    }

    /**
     * CHỨC NĂNG: Khi JSON bị cắt cụt ngay giữa `reply_text` (không thể bóc câu trả lời sạch),
     * hệ thống phải chặn tuyệt đối ở cả `ai_auto` và `ai_draft` để không gửi/lưu JSON thô.
     */
    public function test_blocks_unrecoverable_malformed_json_in_both_auto_and_draft_modes(): void
    {
        Queue::fake();
        $conv = $this->makeConversationFixture(ConversationAiMode::AiAuto->value);

        $brokenJson = '{"next_actions":[{"title":"Báo giá"}],"reply_text":"Dạ em nhận được ảnh rồi nhưng bị cắt cụt';

        $runner = $this->mock(AgentStudioRunner::class);
        $runner->shouldReceive('runSync')->twice()->andReturn(new AgentRunResultDto(
            executionId: 'exec-broken',
            agentId: 1,
            agentCode: 'omni_inbox.sales_consultant',
            conversationId: null,
            text: $brokenJson,
            structuredData: [],
            aiRunId: 'run-broken',
        ));

        // 1. Chế độ ai_auto -> KHÔNG được gửi tin nhắn rác JSON cho khách.
        $autoRes = app(ConversationAiOrchestrator::class)->handleConversation(
            conversationId: $conv->id,
            forceDraftOnly: false,
        );
        $this->assertSame('skipped', $autoRes['status']);
        $this->assertSame('malformed_structured_output', $autoRes['reason']);
        $this->assertSame(0, InboxMessage::query()->where('conversation_id', $conv->id)->where('direction', MessageDirection::Outbound->value)->count());
        $this->assertNull($conv->fresh()->pending_ai_draft_text);

        // 2. Chế độ forceDraftOnly -> KHÔNG được lưu chuỗi JSON hỏng vào bản nháp.
        $draftRes = app(ConversationAiOrchestrator::class)->handleConversation(
            conversationId: $conv->id,
            forceDraftOnly: true,
        );
        $this->assertSame('skipped', $draftRes['status']);
        $this->assertSame('malformed_structured_output', $draftRes['reason']);
        $this->assertNull($conv->fresh()->pending_ai_draft_text);
    }

    /**
     * CHỨC NĂNG: Khi model viết văn xuôi ở đầu rồi kẹp block ` ```json ` bị cắt cụt ở cuối,
     * vẫn phải tách đúng đoạn văn xuôi sạch và loại bỏ hoàn toàn phần JSON hỏng.
     */
    public function test_strips_trailing_truncated_json_fence_and_keeps_clean_leading_prose(): void
    {
        Queue::fake();
        $conv = $this->makeConversationFixture(ConversationAiMode::AiAuto->value);

        $mixedOutput = "Dạ em nhận đủ hình sản phẩm anh gửi rùi nha.\n\n```json\n{\"next_actions\":[{\"title\":\"Lên mẫu\"}],\"reply_text\":\"Bị cắt cụt...";

        $runner = $this->mock(AgentStudioRunner::class);
        $runner->shouldReceive('runSync')->once()->andReturn(new AgentRunResultDto(
            executionId: 'exec-mixed',
            agentId: 1,
            agentCode: 'omni_inbox.sales_consultant',
            conversationId: null,
            text: $mixedOutput,
            structuredData: [],
            aiRunId: 'run-mixed',
        ));

        $res = app(ConversationAiOrchestrator::class)->handleConversation($conv->id);
        $this->assertSame('auto_sent', $res['status']);

        $outbound = InboxMessage::query()
            ->where('conversation_id', $conv->id)
            ->where('direction', MessageDirection::Outbound->value)
            ->first();
        $this->assertNotNull($outbound);
        $this->assertSame('Dạ em nhận đủ hình sản phẩm anh gửi rùi nha.', $outbound->content);
    }

    /**
     * CHỨC NĂNG: Đảm bảo văn bản thuần tiếng Việt bình thường (không phải JSON) vẫn đi qua suôn sẻ.
     */
    public function test_plain_vietnamese_text_still_passes_through_normally(): void
    {
        Queue::fake();
        $conv = $this->makeConversationFixture(ConversationAiMode::AiAuto->value);

        $runner = $this->mock(AgentStudioRunner::class);
        $runner->shouldReceive('runSync')->once()->andReturn(new AgentRunResultDto(
            executionId: 'exec-plain',
            agentId: 1,
            agentCode: 'omni_inbox.sales_consultant',
            conversationId: null,
            text: 'Dạ em chào anh Tiến, bên em nhận đủ thông tin rồi nha!',
            structuredData: [],
            aiRunId: 'run-plain',
        ));

        $res = app(ConversationAiOrchestrator::class)->handleConversation($conv->id);
        $this->assertSame('auto_sent', $res['status']);

        $outbound = InboxMessage::query()
            ->where('conversation_id', $conv->id)
            ->where('direction', MessageDirection::Outbound->value)
            ->first();
        $this->assertSame('Dạ em chào anh Tiến, bên em nhận đủ thông tin rồi nha!', $outbound?->content);
    }

    /**
     * CHỨC NĂNG: Khi bấm "AI soạn gợi ý" (`forceDraftOnly = true`), prompt ép `should_reply: true`,
     * và nếu model vẫn trả `reply_text` rỗng thì trả `skipped` thay vì lưu nháp rỗng rồi báo thành công.
     */
    public function test_manual_draft_mandates_reply_in_prompt_and_skips_instead_of_saving_empty_draft(): void
    {
        Queue::fake();
        $conv = $this->makeConversationFixture(ConversationAiMode::AiDraft->value);
        $conv->forceFill(['pending_ai_draft_text' => 'Nháp cũ cần giữ nguyên'])->save();

        $capturedPrompt = null;
        $runner = $this->mock(AgentStudioRunner::class);
        $runner->shouldReceive('runSync')->once()->andReturnUsing(function (AgentRunInputDto $input) use (&$capturedPrompt): AgentRunResultDto {
            $capturedPrompt = $input->prompt;

            return new AgentRunResultDto(
                executionId: 'exec-empty-draft',
                agentId: 1,
                agentCode: 'omni_inbox.sales_consultant',
                conversationId: null,
                text: json_encode([
                    'should_reply'   => false,
                    'silence_reason' => 'Khách chỉ xác nhận',
                    'reply_text'     => '',
                    'summary'        => 'Tóm tắt mới',
                ], JSON_UNESCAPED_UNICODE),
                structuredData: [
                    'should_reply'   => false,
                    'silence_reason' => 'Khách chỉ xác nhận',
                    'reply_text'     => '',
                    'summary'        => 'Tóm tắt mới',
                ],
                aiRunId: 'run-empty-draft',
            );
        });

        $res = app(ConversationAiOrchestrator::class)->handleConversation(
            conversationId: $conv->id,
            forceDraftOnly: true,
        );

        $this->assertStringContainsString('BẮT BUỘC đặt `should_reply: true`', (string) $capturedPrompt);
        $this->assertSame('skipped', $res['status']);
        $this->assertSame('empty_draft_returned', $res['reason']);
        $this->assertSame('Nháp cũ cần giữ nguyên', $conv->fresh()->pending_ai_draft_text);
    }
}
