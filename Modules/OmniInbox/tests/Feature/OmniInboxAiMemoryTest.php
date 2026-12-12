<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\OmniInbox\Ai\Memory\AgentMemoryAssembler;
use Modules\OmniInbox\Ai\Memory\ConversationInsightMemory;
use Modules\OmniInbox\Ai\Memory\ConversationWindowMemory;
use Modules\OmniInbox\Ai\Memory\CustomerProfileMemory;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationWorkChecklistService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Test độc lập cho tầng `Modules\OmniInbox\Ai\Memory\*`
 * sau khi tách nghiệp vụ Memory ra khỏi `ConversationAiOrchestrator`.
 * =====================================================================
 */
class OmniInboxAiMemoryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{channel: InboxChannel, contact: InboxContact, conversation: InboxConversation}
     */
    private function seedConversation(array $convOverrides = [], array $contactOverrides = []): array
    {
        static $seq = 0;
        $seq++;

        $channel = InboxChannel::query()->create([
            'code'                => "mem_ch_{$seq}",
            'name'                => "Kênh Memory Test {$seq}",
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => "mem_ch_{$seq}",
            'status'              => ChannelStatus::Active->value,
            'ai_mode'             => ConversationAiMode::AiAuto->value,
            'settings_json'       => [],
        ]);

        $contact = InboxContact::query()->create(array_merge([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => "mem_user_{$seq}",
            'display_name'     => 'Chị Lan',
            'phone'            => '0909123456',
            'email'            => 'lan@example.test',
            'address'          => '123 Lê Lợi, Q1, TP.HCM',
            'notes'            => 'Khách in hộp mỹ phẩm định kỳ',
        ], $contactOverrides));

        $conversation = InboxConversation::query()->create(array_merge([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'context_json'     => ['source' => 'zalo_personal'],
        ], $convOverrides));

        $conversation->setRelation('channel', $channel);
        $conversation->setRelation('contact', $contact);

        return compact('channel', 'contact', 'conversation');
    }

    public function test_window_memory_splits_seen_unseen_and_summarizes_attachments(): void
    {
        ['conversation' => $conv] = $this->seedConversation();

        $m1 = InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Chào shop, mình hỏi in hộp giấy',
            'delivery_status' => MessageDeliveryStatus::Sent->value,
            'sent_at'         => now()->subMinutes(10),
        ]);

        $conv->forceFill([
            'staff_last_seen_message_id' => $m1->id,
            'staff_last_seen_at'         => now()->subMinutes(9),
        ])->save();

        InboxMessage::query()->create([
            'conversation_id'  => $conv->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Sticker->value,
            'content'          => null,
            'attachments_json' => [['type' => 'sticker', 'sticker_id' => 'stk-1']],
            'delivery_status'  => MessageDeliveryStatus::Sent->value,
            'sent_at'          => now()->subMinutes(5),
        ]);

        InboxMessage::query()->create([
            'conversation_id'  => $conv->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::File->value,
            'content'          => 'Danh thiếp',
            'attachments_json' => [[
                'type'  => 'contact_card',
                'title' => 'Nguyễn Lan',
                'phone' => '0909123456',
            ]],
            'delivery_status'  => MessageDeliveryStatus::Sent->value,
            'sent_at'          => now()->subMinutes(2),
        ]);

        /** @var ConversationWindowMemory $windowMemory */
        $windowMemory = app(ConversationWindowMemory::class);
        $bundle = $windowMemory->resolve($conv);

        $this->assertCount(1, $bundle['seen']);
        $this->assertCount(2, $bundle['unseen']);
        $this->assertSame(2, $bundle['meta']['delta_messages_count']);
        $this->assertSame($m1->id, $bundle['meta']['checkpoint_message_id']);

        $section = $windowMemory->formatSection($conv, $bundle);
        $this->assertStringContainsString('[ĐÃ XEM TRƯỚC ĐÓ]', $section);
        $this->assertStringContainsString('[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]', $section);
        $this->assertStringContainsString('Sticker biểu cảm — KHÔNG phải ảnh mẫu sản phẩm', $section);
        $this->assertStringContainsString('Danh thiếp liên hệ Zalo: Nguyễn Lan (SĐT: 0909123456)', $section);
    }

    public function test_customer_profile_memory_formats_crm_and_group_rules(): void
    {
        ['channel' => $channel, 'conversation' => $conv] = $this->seedConversation([
            'thread_type' => 'group',
        ]);

        /** @var CustomerProfileMemory $profileMemory */
        $profileMemory = app(CustomerProfileMemory::class);
        $section = $profileMemory->formatSection($channel, $conv);

        $this->assertStringContainsString('## 1. THÔNG TIN HỘI THOẠI & KHÁCH HÀNG', $section);
        $this->assertStringContainsString('Chị Lan', $section);
        $this->assertStringContainsString('0909123456', $section);
        $this->assertStringContainsString('123 Lê Lợi, Q1, TP.HCM', $section);
        $this->assertStringContainsString('Quy tắc Nhóm 3 bên', $section);
    }

    public function test_insight_memory_persists_insights_and_respects_manual_override(): void
    {
        ['conversation' => $conv] = $this->seedConversation([
            'work_checklist_json' => [
                'stages' => [
                    ConversationWorkChecklistService::STAGE_COLLECT_INFO => [
                        'done'            => true,
                        'source'          => 'staff',
                        'manual_override' => true,
                    ],
                ],
                'extra_tasks' => [],
            ],
        ]);

        /** @var ConversationInsightMemory $insightMemory */
        $insightMemory = app(ConversationInsightMemory::class);
        $result = new AgentRunResultDto(
            executionId: 'exec-mem-1',
            agentId: 1,
            agentCode: 'omni_inbox.sales_consultant',
            conversationId: null,
            text: '',
            structuredData: null,
            toolTraces: [],
            aiRunId: 'run-mem-99',
            usage: [],
        );

        $updates = $insightMemory->buildPersistenceAttributes(
            conversation: $conv,
            parsed: [
                'reply_text'    => '',
                'summary'       => 'Khách hỏi báo giá 500 hộp Ivory.',
                'stage_updates' => [
                    ConversationWorkChecklistService::STAGE_COLLECT_INFO  => false,
                    ConversationWorkChecklistService::STAGE_CONSULT_CLOSE => true,
                ],
                'next_actions'  => [
                    [
                        'title'     => 'Gửi bảng giá hộp Ivory 500 cái',
                        'stage_key' => ConversationWorkChecklistService::STAGE_CONSULT_CLOSE,
                        'category'  => 'sales',
                        'priority'  => 'high',
                    ],
                ],
                'structured'    => true,
            ],
            windowMeta: ['delta_messages_count' => 1, 'customer_delta_count' => 1, 'ai_delta_count' => 0],
            result: $result,
        );

        $this->assertSame('Khách hỏi báo giá 500 hộp Ivory.', $updates['ai_insights_json']['summary']);
        $this->assertSame('run-mem-99', $updates['ai_insights_json']['ai_run_id']);
        $this->assertTrue($updates['work_checklist_json']['stages'][ConversationWorkChecklistService::STAGE_COLLECT_INFO]['done']);
        $this->assertTrue($updates['work_checklist_json']['stages'][ConversationWorkChecklistService::STAGE_CONSULT_CLOSE]['done']);
    }

    public function test_memory_assembler_builds_complete_six_section_prompt(): void
    {
        ['channel' => $channel, 'conversation' => $conv] = $this->seedConversation();

        InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Báo giá giúp mình 1000 túi giấy',
            'delivery_status' => MessageDeliveryStatus::Sent->value,
            'sent_at'         => now(),
        ]);

        /** @var ConversationWindowMemory $windowMemory */
        $windowMemory = app(ConversationWindowMemory::class);
        /** @var AgentMemoryAssembler $assembler */
        $assembler = app(AgentMemoryAssembler::class);

        $bundle = $windowMemory->resolve($conv);
        $prompt = $assembler->buildPrompt(
            channel: $channel,
            conversation: $conv,
            writingProfile: null,
            visualStyle: null,
            autoImageAllowed: false,
            windowBundle: $bundle,
            analysisOnly: true,
        );

        $this->assertStringContainsString('## 1. THÔNG TIN HỘI THOẠI & KHÁCH HÀNG', $prompt);
        $this->assertStringContainsString('## 4. HÌNH ẢNH MOCKUP', $prompt);
        $this->assertStringContainsString('## 5. BỘ SƯỜN CÔNG VIỆC 3 CHẶNG CỦA HỘI THOẠI', $prompt);
        $this->assertStringContainsString('## 6. LỊCH SỬ TIN NHẮN GẦN ĐÂY', $prompt);
        $this->assertStringContainsString('CHẾ ĐỘ CHỈ PHÂN TÍCH — analysis_only', $prompt);
    }

    public function test_memory_formats_timestamps_in_site_timezone_instead_of_utc(): void
    {
        $this->artisan('migrate', ['--path' => 'Modules/Settings/database/settings', '--realpath' => true]);

        /** @var \Modules\Settings\Settings\GeneralSettings $general */
        $general = app(\Modules\Settings\Settings\GeneralSettings::class);
        $general->timezone = 'Asia/Ho_Chi_Minh';
        $general->save();

        ['channel' => $channel, 'conversation' => $conv] = $this->seedConversation();

        // Lưu UTC 04:48 ngày 12/12 -> phải hiển thị 12/12 11:48 (+07) trong prompt AI
        InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Outbound->value,
            'sender_type'     => MessageSenderType::Staff->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Em gửi bản thiết kế logo mới ạ',
            'delivery_status' => MessageDeliveryStatus::Sent->value,
            'sent_at'         => \Carbon\Carbon::create(2026, 12, 12, 4, 48, 0, 'UTC'),
        ]);

        /** @var ConversationWindowMemory $windowMemory */
        $windowMemory = app(ConversationWindowMemory::class);
        /** @var AgentMemoryAssembler $assembler */
        $assembler = app(AgentMemoryAssembler::class);

        $bundle = $windowMemory->resolve($conv);
        $prompt = $assembler->buildPrompt(
            channel: $channel,
            conversation: $conv,
            writingProfile: null,
            visualStyle: null,
            autoImageAllowed: false,
            windowBundle: $bundle,
            analysisOnly: true,
        );

        $this->assertStringContainsString('(Asia/Ho_Chi_Minh)', $prompt);
        $this->assertStringContainsString('[12/12 11:48] Nhân viên: Em gửi bản thiết kế logo mới ạ', $prompt);
        $this->assertStringNotContainsString('[12/12 04:48]', $prompt);
    }
}
