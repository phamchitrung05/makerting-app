<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Services\AccountRateLimiter;
use Modules\OmniInbox\Ai\Memory\AgentMemoryAssembler;
use Modules\OmniInbox\Ai\Memory\ConversationWindowMemory;
use Modules\OmniInbox\Ai\Tools\ReplyQuoteTool;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Http\Resources\InboxMessageResource;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationAiOrchestrator;
use Modules\OmniInbox\Services\InboundMessageIngestService;
use Modules\OmniInbox\Settings\OmniInboxSettings;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử trọn luồng Tool `omni_inbox.reply_quote`
 * (Tool validation -> Prompt `[#id]` -> Orchestrator `toolTraces` ->
 * `SendOutboundMessageJob` -> `ZaloPersonalDriver` & fallback -> Resource).
 * =====================================================================
 */
class OmniInboxReplyQuoteTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{channel: InboxChannel, contact: InboxContact, conversation: InboxConversation}
     */
    private function seedZaloGroupConversation(string $suffix = '1'): array
    {
        $channel = InboxChannel::query()->create([
            'code'                => "zalo_quote_{$suffix}",
            'name'                => "In Ấn Malibu {$suffix}",
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => "own_uid_{$suffix}",
            'status'              => ChannelStatus::Active->value,
            'ai_mode'             => ConversationAiMode::AiAuto->value,
            'settings_json'       => [
                'group_enabled'      => true,
                'group_reply_mode'   => 'away_auto',
                'ai_split_bubbles'   => true,
            ],
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => "grp_thread_{$suffix}",
            'display_name'     => "Nhóm Khách {$suffix}",
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'context_json'     => ['source' => 'zalo_personal'],
        ]);
        $conversation->setRelation('channel', $channel);
        $conversation->setRelation('contact', $contact);

        return compact('channel', 'contact', 'conversation');
    }

    public function test_reply_quote_tool_validates_conversation_scope_and_returns_payload(): void
    {
        ['conversation' => $convA] = $this->seedZaloGroupConversation('a');
        ['conversation' => $convB] = $this->seedZaloGroupConversation('b');

        $msgA = InboxMessage::query()->create([
            'conversation_id'       => $convA->id,
            'direction'             => MessageDirection::Inbound->value,
            'sender_type'           => MessageSenderType::Customer->value,
            'external_message_id'   => 'z_msg_101',
            'message_type'          => MessageType::Text->value,
            'content'               => 'Cho em hỏi giá 500 tờ rơi A5 nhé',
            'delivery_status'       => MessageDeliveryStatus::Delivered->value,
            'platform_payload_json' => ['raw_msg_type' => 'webchat'],
            'sent_at'               => now(),
        ]);

        $pollMsgA = InboxMessage::query()->create([
            'conversation_id'       => $convA->id,
            'direction'             => MessageDirection::Inbound->value,
            'sender_type'           => MessageSenderType::Customer->value,
            'external_message_id'   => 'z_msg_poll',
            'message_type'          => MessageType::Text->value,
            'content'               => 'Bình chọn mẫu',
            'delivery_status'       => MessageDeliveryStatus::Delivered->value,
            'platform_payload_json' => ['raw_msg_type' => 'group.poll'],
            'sent_at'               => now(),
        ]);

        $msgB = InboxMessage::query()->create([
            'conversation_id'     => $convB->id,
            'direction'           => MessageDirection::Inbound->value,
            'sender_type'         => MessageSenderType::Customer->value,
            'external_message_id' => 'z_msg_other',
            'message_type'        => MessageType::Text->value,
            'content'             => 'Tin ở nhóm khác',
            'delivery_status'     => MessageDeliveryStatus::Delivered->value,
            'sent_at'             => now(),
        ]);

        $tool = new ReplyQuoteTool();
        $ctxA = new AgentExecutionContext(variables: ['inbox_conversation_id' => $convA->id, 'analysis_only' => false]);

        // 1. Hợp lệ trong cùng hội thoại.
        $ok = json_decode($tool->execute(['message_id' => $msgA->id, 'bubble_index' => 2], $ctxA), true);
        $this->assertTrue($ok['ok']);
        $this->assertSame($msgA->id, $ok['reply_to_message_id']);
        $this->assertSame(2, $ok['bubble_index']);

        // 2. Chặn quote chéo sang hội thoại khác.
        $cross = json_decode($tool->execute(['message_id' => $msgB->id], $ctxA), true);
        $this->assertFalse($cross['ok']);
        $this->assertSame('message_not_found', $cross['error']);

        // 3. Chặn group.poll (Zalo không hỗ trợ quote poll).
        $poll = json_decode($tool->execute(['message_id' => $pollMsgA->id], $ctxA), true);
        $this->assertFalse($poll['ok']);
        $this->assertSame('unsupported_message_type', $poll['error']);

        // 4. Chặn trong chế độ analysis_only.
        $ctxAnalysis = new AgentExecutionContext(variables: ['inbox_conversation_id' => $convA->id, 'analysis_only' => true]);
        $blocked = json_decode($tool->execute(['message_id' => $msgA->id], $ctxAnalysis), true);
        $this->assertFalse($blocked['ok']);
        $this->assertSame('analysis_only', $blocked['error']);
    }

    public function test_memory_assembler_attaches_message_ids_only_when_reply_quote_rule_is_active(): void
    {
        ['channel' => $ch, 'conversation' => $conv] = $this->seedZaloGroupConversation('mem');

        $msg = InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'In 1000 tem tròn 5cm bao nhiêu ạ?',
            'delivery_status' => MessageDeliveryStatus::Delivered->value,
            'sent_at'         => now(),
        ]);

        $windowBundle = app(ConversationWindowMemory::class)->resolve($conv);
        $assembler = app(AgentMemoryAssembler::class);

        /** @var OmniInboxSettings $settings */
        $settings = app(OmniInboxSettings::class);
        $settings->reply_quote_enabled = false;
        $settings->save();

        $promptDisabled = $assembler->buildPrompt($ch, $conv, null, null, false, $windowBundle, false);
        $this->assertStringNotContainsString("[#{$msg->id} |", $promptDisabled);
        $this->assertStringNotContainsString('omni_inbox.reply_quote', $promptDisabled);

        $settings->reply_quote_enabled = true;
        $settings->reply_quote_mode = 'group_only';
        $settings->save();

        $promptEnabled = $assembler->buildPrompt($ch, $conv, null, null, false, $windowBundle, false);
        $this->assertStringContainsString("[#{$msg->id} |", $promptEnabled);
        $this->assertStringContainsString('omni_inbox.reply_quote', $promptEnabled);
    }

    public function test_orchestrator_extracts_reply_quote_and_zalo_driver_sends_quote_with_fallback(): void
    {
        config()->set('omniinbox.zca_bridge.url', 'http://127.0.0.1:3099');
        config()->set('omniinbox.zca_bridge.secret', 'test-bridge-secret');

        ['channel' => $ch, 'conversation' => $conv] = $this->seedZaloGroupConversation('e2e');

        $customerMsg = InboxMessage::query()->create([
            'conversation_id'       => $conv->id,
            'direction'             => MessageDirection::Inbound->value,
            'sender_type'           => MessageSenderType::Customer->value,
            'external_message_id'   => '7788990011',
            'message_type'          => MessageType::Text->value,
            'content'               => 'Chị hỏi giá in 3 tờ poster 7x5 bo góc nha em',
            'delivery_status'       => MessageDeliveryStatus::Delivered->value,
            'platform_payload_json' => [
                'sender_role' => 'customer',
                'sender_name' => 'Chị Duyên',
                'quote_meta'  => [
                    'uidFrom'  => '555666777',
                    'msgId'    => '7788990011',
                    'cliMsgId' => '1765500001000',
                    'msgType'  => 'webchat',
                    'ts'       => '1765500001000',
                    'content'  => 'Chị hỏi giá in 3 tờ poster 7x5 bo góc nha em',
                    'ttl'      => 0,
                ],
            ],
            'sent_at'               => now()->subMinute(),
        ]);

        Queue::fake();

        $mockRunner = Mockery::mock(AgentStudioRunner::class);
        $mockRunner->shouldReceive('runSync')
            ->once()
            ->andReturn(new AgentRunResultDto(
                executionId: 'exec-quote-1',
                agentId: 1,
                agentCode: 'omni_inbox.sales_consultant',
                conversationId: null,
                text: json_encode([
                    'reply_text'    => "Dạ 3 tờ 7x5 bo góc giá 25k/tờ nếu chị giữ nguyên file thiết kế nha chị.\n\nChị chốt in bản mới gửi lúc nãy luôn để bên em lên máy sớm cho chị nhen.",
                    'summary'       => 'Đã báo giá 3 tờ 7x5 bo góc.',
                    'stage_updates' => [
                        'collect_customer_info' => true,
                        'consult_and_close'     => false,
                        'after_sales_care'      => false,
                    ],
                    'next_actions'  => [[
                        'title'     => 'Chờ khách xác nhận bản in cuối',
                        'stage_key' => 'consult_and_close',
                        'category'  => 'sales',
                        'priority'  => 'high',
                    ]],
                ], JSON_UNESCAPED_UNICODE),
                structuredData: null,
                toolTraces: [
                    [
                        'tool_key'       => ReplyQuoteTool::KEY,
                        'status'         => 'ok',
                        'result_preview' => json_encode([
                            'ok'                  => true,
                            'conversation_id'     => $conv->id,
                            'reply_to_message_id' => $customerMsg->id,
                            'bubble_index'        => 1,
                        ]),
                    ],
                ],
                aiRunId: null,
            ));
        $this->app->instance(AgentStudioRunner::class, $mockRunner);

        $res = app(ConversationAiOrchestrator::class)->handleConversation($conv->id);
        $this->assertSame('auto_sent', $res['status']);
        $this->assertCount(2, $res['message_ids']);

        $bubble1 = InboxMessage::query()->findOrFail($res['message_ids'][0]);
        $bubble2 = InboxMessage::query()->findOrFail($res['message_ids'][1]);
        $this->assertSame($customerMsg->id, $bubble1->reply_to_message_id);
        $this->assertNull($bubble2->reply_to_message_id);

        // 1. Cấu hình chuỗi HTTP: lượt 1 gửi có quote thành công; lượt 2 quote lỗi 502 -> tự fallback không có quote thành công.
        Http::fake([
            'http://127.0.0.1:3099/sessions/*/send' => Http::sequence()
                ->push([
                    'ok'                  => true,
                    'external_message_id' => 'z_out_9001',
                    'sent_at_ms'          => 1765500050000,
                ], 200)
                ->push(['ok' => false, 'message' => 'Zalo quote failed'], 502)
                ->push(['ok' => true, 'external_message_id' => 'z_out_fallback_9002'], 200),
        ]);

        (new SendOutboundMessageJob($bubble1->id))->handle(
            app(InboxDriverManager::class),
            app(AccountRateLimiter::class),
        );

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return str_contains($request->url(), '/send')
                && ($body['quote']['msgId'] ?? null) === '7788990011'
                && ($body['quote']['cliMsgId'] ?? null) === '1765500001000'
                && ($body['quote']['uidFrom'] ?? null) === '555666777';
        });

        // 2. Fallback an toàn: nếu zca-bridge báo lỗi khi gửi có `quote`, driver tự gửi lại không có `quote`.
        $bubbleFallback = InboxMessage::query()->create([
            'conversation_id'     => $conv->id,
            'direction'           => MessageDirection::Outbound->value,
            'sender_type'         => MessageSenderType::AiAuto->value,
            'reply_to_message_id' => $customerMsg->id,
            'message_type'        => MessageType::Text->value,
            'content'             => 'Tin nhắn test fallback khi quote lỗi',
            'delivery_status'     => MessageDeliveryStatus::Pending->value,
            'sent_at'             => now(),
        ]);

        (new SendOutboundMessageJob($bubbleFallback->id))->handle(
            app(InboxDriverManager::class),
            app(AccountRateLimiter::class),
        );

        $this->assertSame(MessageDeliveryStatus::Sent->value, $bubbleFallback->fresh()->delivery_status);
        $this->assertSame('z_out_fallback_9002', $bubbleFallback->fresh()->external_message_id);
    }

    public function test_inbound_quote_links_reply_to_message_id_and_resource_exposes_reply_to(): void
    {
        ['channel' => $ch, 'conversation' => $conv] = $this->seedZaloGroupConversation('inb');

        $original = InboxMessage::query()->create([
            'conversation_id'     => $conv->id,
            'direction'           => MessageDirection::Outbound->value,
            'sender_type'         => MessageSenderType::Staff->value,
            'external_message_id' => 'z_orig_555',
            'message_type'        => MessageType::Text->value,
            'content'             => 'Mẫu số 2 giá 25k/tờ nhé chị',
            'delivery_status'     => MessageDeliveryStatus::Sent->value,
            'sent_at'             => now()->subMinutes(2),
        ]);

        $ingested = app(InboundMessageIngestService::class)->ingest($ch, new InboundMessageDto(
            externalUserId: $conv->contact->external_user_id,
            externalMessageId: 'z_reply_556',
            messageType: MessageType::Text->value,
            content: 'Chốt mẫu này nha shop',
            rawPayload: [
                'inbound_quote' => [
                    'msg_id' => 'z_orig_555',
                    'text'   => 'Mẫu số 2 giá 25k/tờ nhé chị',
                ],
            ],
            threadType: 'group',
        ));

        $this->assertNotNull($ingested);
        $this->assertSame($original->id, $ingested->reply_to_message_id);

        $serialized = (new InboxMessageResource($ingested->load('replyToMessage')))->resolve(Request::create('/'));
        $this->assertSame($original->id, $serialized['reply_to_message_id']);
        $this->assertSame('Mẫu số 2 giá 25k/tờ nhé chị', $serialized['reply_to']['content'] ?? null);
    }
}
