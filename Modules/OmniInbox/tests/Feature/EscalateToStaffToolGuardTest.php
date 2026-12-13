<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\OmniInbox\Ai\Tools\EscalateToStaffTool;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Events\ConversationEscalated;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử hồi quy 2 lớp chặn của `EscalateToStaffTool`.
 * =====================================================================
 *
 * Xác minh tool `omni_inbox.escalate_to_staff`:
 * 1. Chặn cứng khi phiên chạy ở chế độ `analysis_only = true` hoặc `is_training_room = true`.
 * 2. Chặn các `reason` rỗng hoặc mang nghĩa phủ định ("Không cần escalate", "không có vấn đề"...).
 * 3. Cho phép escalate bình thường với lý do hợp lệ trong cuộc chat khách thật.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - seedConversation(): khởi tạo kênh, liên hệ và hội thoại mẫu phục vụ test.
 * - test_it_blocks_escalation_when_analysis_only_or_training_room(): kiểm thử Lớp 1 chặn theo ngữ cảnh.
 * - test_it_blocks_negative_or_noop_escalation_reasons(): kiểm thử Lớp 2 chặn lý do phủ định/rác.
 * - test_it_allows_valid_escalation_reason_in_normal_conversation(): kiểm thử ca hợp lệ không bị chặn nhầm.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu hội thoại in-memory & `AgentExecutionContext`.
 * - OUTPUT: Khẳng định trạng thái `needs_human_attention` trong DB và event `ConversationEscalated`.
 * =====================================================================
 */
class EscalateToStaffToolGuardTest extends TestCase
{
    use RefreshDatabase;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo nhanh một hội thoại mẫu hợp lệ trong DB test.
     * =====================================================================
     *
     * INPUT:
     * - Không có.
     *
     * OUTPUT:
     * - InboxConversation: bản ghi hội thoại đã gắn sẵn channel và contact.
     *
     * SIDE EFFECT:
     * - INSERT vào `inbox_channels`, `inbox_contacts`, `inbox_conversations`.
     * =====================================================================
     */
    private function seedConversation(): InboxConversation
    {
        static $seq = 0;
        $seq++;

        $channel = InboxChannel::query()->create([
            'code'                => "esc_guard_ch_{$seq}",
            'name'                => "Kênh Guard Test {$seq}",
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => "esc_guard_ch_{$seq}",
            'status'              => ChannelStatus::Active->value,
            'ai_mode'             => ConversationAiMode::AiAuto->value,
            'settings_json'       => [],
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => "esc_guard_user_{$seq}",
            'display_name'     => 'Uyên Bụi',
        ]);

        return InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'thread_type'      => 'user',
            'context_json'     => [],
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm thử Lớp 1 chặn cứng khi `analysis_only` hoặc `is_training_room`.
     * =====================================================================
     *
     * INPUT:
     * - Không có.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Kiểm tra `needs_human_attention` không đổi trong DB và `ConversationEscalated` không dispatch.
     * =====================================================================
     */
    public function test_it_blocks_escalation_when_analysis_only_or_training_room(): void
    {
        Event::fake([ConversationEscalated::class]);

        $conversation = $this->seedConversation();
        $tool = new EscalateToStaffTool();

        foreach (['analysis_only', 'is_training_room'] as $flag) {
            $context = new AgentExecutionContext(
                userId: null,
                channelGroupId: null,
                conversationId: null,
                variables: [
                    'inbox_conversation_id' => $conversation->id,
                    $flag                   => true,
                ],
            );

            $raw = $tool->execute([
                'reason'   => 'Khách khiếu nại đơn hàng bị sai màu in',
                'priority' => 'high',
            ], $context);

            $payload = json_decode($raw, true);

            $this->assertFalse($payload['ok']);
            $this->assertFalse($payload['escalated']);
            $this->assertSame('blocked_by_context', $payload['error']);

            $conversation->refresh();
            $this->assertFalse((bool) $conversation->needs_human_attention);
            $this->assertNull($conversation->escalation_reason);
        }

        Event::assertNotDispatched(ConversationEscalated::class);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm thử Lớp 2 chặn các lý do phủ định/rác (ca hồi quy).
     * =====================================================================
     *
     * INPUT:
     * - Không có.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Kiểm tra DB không ghi cờ escalate với chuỗi phủ định.
     * =====================================================================
     */
    public function test_it_blocks_negative_or_noop_escalation_reasons(): void
    {
        Event::fake([ConversationEscalated::class]);

        $conversation = $this->seedConversation();
        $tool = new EscalateToStaffTool();

        $context = new AgentExecutionContext(
            userId: null,
            channelGroupId: null,
            conversationId: null,
            variables: [
                'inbox_conversation_id' => $conversation->id,
                'analysis_only'         => false,
                'is_training_room'      => false,
            ],
        );

        $invalidReasons = [
            'Không cần escalate',
            'khong can escalate',
            'Chưa cần chuyển nhân viên',
            'Không có vấn đề gì',
            'No escalation needed',
            'không cần',
            'none',
        ];

        foreach ($invalidReasons as $reason) {
            $raw = $tool->execute([
                'reason'   => $reason,
                'priority' => 'normal',
            ], $context);

            $payload = json_decode($raw, true);

            $this->assertFalse($payload['ok'], "Phải chặn reason: {$reason}");
            $this->assertSame('invalid_negative_reason', $payload['error']);
        }

        $conversation->refresh();
        $this->assertFalse((bool) $conversation->needs_human_attention);
        $this->assertNull($conversation->escalation_reason);
        Event::assertNotDispatched(ConversationEscalated::class);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm thử không chặn nhầm lý do escalate thật trong chat thường.
     * =====================================================================
     *
     * INPUT:
     * - Không có.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Cập nhật `needs_human_attention = true` và phát `ConversationEscalated`.
     * =====================================================================
     */
    public function test_it_allows_valid_escalation_reason_in_normal_conversation(): void
    {
        Event::fake([ConversationEscalated::class]);

        $conversation = $this->seedConversation();
        $tool = new EscalateToStaffTool();

        $context = new AgentExecutionContext(
            userId: null,
            channelGroupId: null,
            conversationId: null,
            variables: [
                'inbox_conversation_id' => $conversation->id,
                'analysis_only'         => false,
                'is_training_room'      => false,
            ],
        );

        $reason = 'Khách không cần mẫu túi cũ, yêu cầu gặp quản lý báo giá đơn 50.000 cái';
        $raw = $tool->execute([
            'reason'   => $reason,
            'priority' => 'urgent',
        ], $context);

        $payload = json_decode($raw, true);

        $this->assertTrue($payload['ok']);
        $this->assertTrue($payload['needs_human_attention']);
        $this->assertSame('urgent', $payload['priority']);

        $conversation->refresh();
        $this->assertTrue((bool) $conversation->needs_human_attention);
        $this->assertSame($reason, $conversation->escalation_reason);
        Event::assertDispatched(ConversationEscalated::class);
    }
}
