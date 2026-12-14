<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Ai\Memory\ConversationRollingSummaryService;
use Modules\OmniInbox\Ai\Memory\ConversationWindowMemory;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Jobs\UpdateRollingSummaryJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\Executive\ExecutiveZaloBridgeService;
use Modules\OmniInbox\Settings\OmniInboxSettings;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ kiểm thử Feature cho tính năng Tóm tắt cuốn chiếu
 * dài hạn (Rolling Summary) trong module OmniInbox.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - makeAdminAndChannel(): tạo User quản trị (Sanctum) & InboxChannel mẫu.
 * - seedMessages(): tạo nhanh chuỗi tin nhắn mẫu theo thứ tự ID tăng dần.
 * - configureRollingSettings(): cấu hình ngưỡng cửa sổ tươi & lô nén trong Spatie Settings.
 * - test_threshold_gating_and_cooldown_prevents_unnecessary_background_dispatches()
 * - test_refresh_compresses_oldest_delta_and_rolls_forward_v1_to_v2()
 * - test_window_memory_injects_rolling_summary_and_keeps_out_of_window_reply_quote()
 * - test_training_room_is_excluded_and_executive_room_uses_rolling_summary_and_clears_on_reset()
 * - test_manual_refresh_api_endpoint_forces_compression_and_returns_updated_payload()
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Hội thoại giả lập, CoreAiGatewayContract mock, AgentStudioRunner mock và API requests.
 * - OUTPUT: PHPUnit assertions xác nhận đúng ngưỡng, nén cuốn chiếu v1->v2, giữ Reply/Quote,
 *           cách ly phòng Train, tích hợp Center Agent `/reset` và endpoint nén thủ công.
 * =====================================================================
 */
class RollingSummaryTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{user: User, channel: InboxChannel, conversation: InboxConversation} */
    protected function makeConversationFixture(array $conversationOverrides = [], array $channelSettings = []): array
    {
        $user = User::query()->create([
            'name'     => 'Admin Rolling Test',
            'email'    => 'rolling-' . uniqid() . '@example.com',
            'password' => Hash::make('secret123'),
        ]);
        Sanctum::actingAs($user, ['*']);

        $channel = InboxChannel::query()->create([
            'code'                => 'zalo-rolling-' . uniqid(),
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => 'own_uid_rolling_' . uniqid(),
            'name'                => 'Malibu Print Zalo',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'status'              => ChannelStatus::Active->value,
            'settings_json'       => $channelSettings,
            'created_by'          => $user->id,
        ]);

        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'cust_' . uniqid(),
            'display_name'     => 'Anh Tiến Sông Cầu',
        ]);

        $conversation = InboxConversation::query()->create(array_merge([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'user',
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
        ], $conversationOverrides));

        return [
            'user'         => $user,
            'channel'      => $channel,
            'conversation' => $conversation,
        ];
    }

    /** @return list<InboxMessage> */
    protected function seedMessages(InboxConversation $conversation, int $count, int $startIndex = 1): array
    {
        $created = [];
        for ($i = 0; $i < $count; $i++) {
            $n = $startIndex + $i;
            $isCustomer = ($n % 2) === 1;
            $created[] = InboxMessage::query()->create([
                'conversation_id' => $conversation->id,
                'direction'       => $isCustomer ? MessageDirection::Inbound->value : MessageDirection::Outbound->value,
                'sender_type'     => $isCustomer ? MessageSenderType::Customer->value : MessageSenderType::AiAuto->value,
                'message_type'    => MessageType::Text->value,
                'content'         => $isCustomer
                    ? "Tin khách #{$n}: hỏi in 1.000 ly 500ml và tem 8x6cm."
                    : "Tin AI #{$n}: báo giá 1.000 ly 500ml kèm nắp 1.250k, tem 8x6cm 450k.",
                'sent_at'         => now()->subMinutes(max(1, 100 - $n)),
            ]);
        }

        return $created;
    }

    protected function configureRollingSettings(bool $enabled = true, int $recentWindow = 10, int $batchSize = 5): void
    {
        /** @var OmniInboxSettings $settings */
        $settings = app(OmniInboxSettings::class);
        $settings->rolling_summary_enabled = $enabled;
        $settings->rolling_summary_recent_window = $recentWindow;
        $settings->rolling_summary_batch_size = $batchSize;
        $settings->save();
    }

    public function test_threshold_gating_and_cooldown_prevents_unnecessary_background_dispatches(): void
    {
        Queue::fake();
        Cache::flush();
        $this->assertTrue(Schema::hasColumn('inbox_conversations', 'rolling_summary_json'));

        $this->configureRollingSettings(enabled: true, recentWindow: 10, batchSize: 5);
        ['conversation' => $conversation] = $this->makeConversationFixture();

        /** @var ConversationRollingSummaryService $service */
        $service = app(ConversationRollingSummaryService::class);

        // 14 tin < ngưỡng 15 (10 + 5) -> KHÔNG đẩy job.
        $this->seedMessages($conversation, 14, 1);
        $this->assertFalse($service->shouldDispatchUpdate($conversation));
        $this->assertFalse($service->dispatchBackgroundUpdate($conversation));
        Queue::assertNotPushed(UpdateRollingSummaryJob::class);

        // Thêm tin thứ 15 -> đạt ngưỡng -> đẩy đúng 1 job; gọi lại ngay bị chặn bởi cooldown 30s.
        $this->seedMessages($conversation, 1, 15);
        $this->assertTrue($service->shouldDispatchUpdate($conversation));
        $this->assertTrue($service->dispatchBackgroundUpdate($conversation));
        $this->assertFalse($service->dispatchBackgroundUpdate($conversation));
        Queue::assertPushed(UpdateRollingSummaryJob::class, 1);
    }

    public function test_refresh_compresses_oldest_delta_and_rolls_forward_v1_to_v2(): void
    {
        Cache::flush();
        $this->configureRollingSettings(enabled: true, recentWindow: 10, batchSize: 5);
        ['conversation' => $conversation] = $this->makeConversationFixture();

        $batch1 = $this->seedMessages($conversation, 16, 1);

        $capturedPrompts = [];
        $callIndex = 0;
        $gateway = Mockery::mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')
            ->twice()
            ->andReturnUsing(function (AiStructuredRequest $req) use (&$capturedPrompts, &$callIndex): AiStructuredResponse {
                $callIndex++;
                $capturedPrompts[] = $req->messages[1]['content'] ?? '';

                if ($callIndex === 1) {
                    return new AiStructuredResponse(
                        text: '{}',
                        data: [
                            'summary_text' => "- Khách Anh Tiến hỏi 1.000 ly 500ml kèm nắp giá 1.250k và 1.000 tem 8x6cm giá 450k.\n- Đang chờ gửi logo duyệt mẫu.",
                            'facts'        => [
                                'customer_info'       => 'Anh Tiến - Sông Cầu',
                                'products_and_prices' => '1.000 ly 500ml nắp 1.250k; 1.000 tem 8x6cm 450k',
                                'design_and_files'    => 'Chờ logo',
                                'agreements'          => 'Cọc 50%',
                                'current_status'      => 'Chờ duyệt file',
                            ],
                        ],
                        remoteModelId: 'gemini-2.5-flash',
                        providerKey: 'gemini',
                    );
                }

                return new AiStructuredResponse(
                    text: '{}',
                    data: [
                        'summary_text' => "- Đã chốt 1.000 ly 500ml (1.250k) + 1.000 tem 8x6cm (450k) + menu A4 (45k), tổng 1.745k.\n- Khách đã gửi logo và đồng ý cọc 50%.",
                        'facts'        => [
                            'customer_info'       => 'Anh Tiến - Sông Cầu',
                            'products_and_prices' => 'Tổng 1.745k (ly 1.250k + tem 450k + menu 45k)',
                            'design_and_files'    => 'Đã gửi logo',
                            'agreements'          => 'Cọc 50%',
                            'current_status'      => 'Chờ CK cọc',
                        ],
                    ],
                    remoteModelId: 'gemini-2.5-flash',
                    providerKey: 'gemini',
                );
            });
        $this->app->instance(CoreAiGatewayContract::class, $gateway);

        /** @var ConversationRollingSummaryService $service */
        $service = app(ConversationRollingSummaryService::class);

        // Lần 1: 16 tin, giữ tươi 10 tin -> nén 6 tin đầu tiên (id #1..#6).
        $res1 = $service->refresh($conversation->id);
        $this->assertSame('updated', $res1['status']);
        $this->assertSame(6, $res1['compressed_delta_count']);
        $this->assertSame($batch1[5]->id, $res1['summarized_until_message_id']);

        $conversation->refresh();
        $this->assertSame(1, $conversation->rolling_summary_json['version']);
        $this->assertSame(6, $conversation->rolling_summary_json['summarized_messages_count']);
        $this->assertStringContainsString('1.250k', $conversation->rolling_summary_json['summary_text']);

        // Thêm 10 tin mới -> 20 tin chưa nén (>= 15) -> nén tiếp 10 tin (#7..#16) và gộp bản tóm tắt v1 vào prompt v2.
        $batch2 = $this->seedMessages($conversation, 10, 17);
        $res2 = $service->refresh($conversation->id);
        $this->assertSame('updated', $res2['status']);
        $this->assertSame(10, $res2['compressed_delta_count']);
        $this->assertSame($batch1[15]->id, $res2['summarized_until_message_id']);
        $this->assertNotEmpty($batch2);

        $conversation->refresh();
        $this->assertSame(2, $conversation->rolling_summary_json['version']);
        $this->assertSame(16, $conversation->rolling_summary_json['summarized_messages_count']);
        $this->assertStringContainsString('1.250k', $capturedPrompts[1]);
        $this->assertStringContainsString('1.745k', $conversation->rolling_summary_json['summary_text']);
    }

    public function test_window_memory_injects_rolling_summary_and_keeps_out_of_window_reply_quote(): void
    {
        $this->configureRollingSettings(enabled: true, recentWindow: 10, batchSize: 5);
        // Cố tình đặt max_history_messages thấp (5) để xác minh không bị hụt đoạn giữa khi Rolling Summary hoạt động.
        $settings = app(OmniInboxSettings::class);
        $settings->max_history_messages = 5;
        $settings->save();
        ['conversation' => $conversation] = $this->makeConversationFixture();

        $messages = $this->seedMessages($conversation, 13, 1);

        // Tin #14 reply trích dẫn lại tin #2 (nằm trong phần đã bị nén).
        $replyMsg = InboxMessage::query()->create([
            'conversation_id'     => $conversation->id,
            'direction'           => MessageDirection::Inbound->value,
            'sender_type'         => MessageSenderType::Customer->value,
            'message_type'        => MessageType::Text->value,
            'reply_to_message_id' => $messages[1]->id,
            'content'             => 'Anh chốt đúng mức giá trong tin này nhé!',
            'sent_at'             => now(),
        ]);

        $conversation->forceFill([
            'rolling_summary_json' => [
                'summary_text'                => '- Khách hỏi 1.000 ly 500ml giá 1.250k và 1.000 tem 8x6cm giá 450k.',
                'summarized_from_message_id'  => $messages[0]->id,
                'summarized_until_message_id' => $messages[5]->id,
                'summarized_messages_count'   => 6,
                'version'                     => 1,
                'updated_at'                  => now()->toIso8601String(),
            ],
        ])->save();

        /** @var ConversationWindowMemory $windowMemory */
        $windowMemory = app(ConversationWindowMemory::class);
        $bundle = $windowMemory->resolve($conversation->fresh());

        // Dù max_history_messages = 5, vẫn đọc đủ toàn bộ 8 tin chưa nén (#7..#14) sau mốc #6 (không hụt đoạn giữa).
        $this->assertCount(8, $bundle['all']);
        $this->assertSame($messages[6]->id, $bundle['all']->first()->id);
        $this->assertSame($replyMsg->id, $bundle['all']->last()->id);
        $this->assertSame($messages[5]->id, $bundle['meta']['rolling_summary_until_id']);

        // Tin gốc #2 được Reply/Quote dù nằm trong vùng đã nén vẫn được nạp bổ sung vào `quoted`.
        $this->assertCount(1, $bundle['quoted']);
        $this->assertSame($messages[1]->id, $bundle['quoted']->first()->id);

        $section = $windowMemory->formatSection($conversation->fresh(), $bundle, includeMessageIds: true);
        $this->assertStringContainsString('[TÓM TẮT CUỐN CHIẾU DÀI HẠN', $section);
        $this->assertStringContainsString('1.250k', $section);
        $this->assertStringContainsString('[TIN GỐC ĐƯỢC TRÍCH DẪN (REPLY/QUOTE) NGOÀI CỬA SỔ]', $section);
        $this->assertStringContainsString("Tin AI #2", $section);
    }

    public function test_training_room_is_excluded_and_executive_room_uses_rolling_summary_and_clears_on_reset(): void
    {
        Queue::fake();
        Cache::flush();
        $this->configureRollingSettings(enabled: true, recentWindow: 10, batchSize: 5);

        // 1. Phòng Train AI bị loại trừ hoàn toàn.
        ['conversation' => $trainingConv] = $this->makeConversationFixture(['is_training' => true]);
        $this->seedMessages($trainingConv, 20, 1);

        /** @var ConversationRollingSummaryService $service */
        $service = app(ConversationRollingSummaryService::class);
        $this->assertFalse($service->shouldDispatchUpdate($trainingConv));
        $this->assertSame('skipped_training_room', $service->refresh($trainingConv->id, force: true)['status']);

        // 2. Phòng Điều hành Center Agent sử dụng Rolling Summary trong prompt & xóa sạch khi `/reset`.
        ['user' => $owner, 'conversation' => $execConv] = $this->makeConversationFixture(
            conversationOverrides: [
                'is_executive_room' => true,
                'context_json'      => ['executive_admin_user_id' => 1],
            ],
            channelSettings: ['owner_zalo_uids' => ['owner_uid_rolling']],
        );
        $execConv->forceFill([
            'context_json' => ['executive_admin_user_id' => $owner->id],
        ])->save();

        $oldMsgs = $this->seedMessages($execConv, 15, 1);
        $execConv->forceFill([
            'rolling_summary_json' => [
                'summary_text'                => '- Sếp đã chốt quy định chiết khấu 5% cho đơn từ 5.000 ly.',
                'summarized_from_message_id'  => $oldMsgs[0]->id,
                'summarized_until_message_id' => $oldMsgs[4]->id,
                'summarized_messages_count'   => 5,
                'version'                     => 1,
                'updated_at'                  => now()->toIso8601String(),
            ],
        ])->save();

        $triggerMsg = InboxMessage::query()->create([
            'conversation_id'       => $execConv->id,
            'direction'             => MessageDirection::Inbound->value,
            'sender_type'           => MessageSenderType::Customer->value,
            'message_type'          => MessageType::Text->value,
            'content'               => 'Hôm nay doanh thu bao nhiêu rồi em?',
            'platform_payload_json' => ['sender_uid' => 'owner_uid_rolling', 'sender_role' => 'owner'],
            'sent_at'               => now(),
        ]);

        $capturedExecPrompt = '';
        $runnerMock = Mockery::mock(AgentStudioRunner::class);
        $runnerMock->shouldReceive('runSync')
            ->once()
            ->andReturnUsing(function (AgentRunInputDto $input) use (&$capturedExecPrompt): AgentRunResultDto {
                $capturedExecPrompt = $input->prompt;

                return new AgentRunResultDto(
                    executionId: 'exec-rolling-1',
                    agentId: 99,
                    agentCode: 'studio.central_assistant',
                    conversationId: null,
                    text: 'Dạ hôm nay doanh thu 12 triệu ạ.',
                    structuredData: [],
                    aiRunId: 'run-rolling-1',
                );
            });
        $this->app->instance(AgentStudioRunner::class, $runnerMock);

        /** @var ExecutiveZaloBridgeService $bridge */
        $bridge = app(ExecutiveZaloBridgeService::class);
        $execRes = $bridge->handleMessage($execConv->fresh(), $triggerMsg);
        $this->assertSame('ok', $execRes['status']);
        $this->assertStringContainsString('[TÓM TẮT CUỐN CHIẾU DÀI HẠN', $capturedExecPrompt);
        $this->assertStringContainsString('chiết khấu 5%', $capturedExecPrompt);

        // Lệnh `/reset` xóa sạch `rolling_summary_json`.
        $resetMsg = InboxMessage::query()->create([
            'conversation_id'       => $execConv->id,
            'direction'             => MessageDirection::Inbound->value,
            'sender_type'           => MessageSenderType::Customer->value,
            'message_type'          => MessageType::Text->value,
            'content'               => '/reset',
            'platform_payload_json' => ['sender_uid' => 'owner_uid_rolling', 'sender_role' => 'owner'],
            'sent_at'               => now(),
        ]);

        $resetRes = $bridge->handleMessage($execConv->fresh(), $resetMsg);
        $this->assertSame('reset', $resetRes['command']);
        $execConv->refresh();
        $this->assertNull($execConv->rolling_summary_json);
    }

    public function test_manual_refresh_api_endpoint_forces_compression_and_returns_updated_payload(): void
    {
        Cache::flush();
        $this->configureRollingSettings(enabled: true, recentWindow: 25, batchSize: 15);
        ['conversation' => $conversation] = $this->makeConversationFixture();

        $gateway = Mockery::mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')
            ->once()
            ->andReturn(new AiStructuredResponse(
                text: '{}',
                data: [
                    'summary_text' => '- Đã báo giá ly 500ml kèm nắp 1.250k và tem 8x6cm 450k.',
                    'facts'        => [
                        'customer_info'       => 'Anh Tiến',
                        'products_and_prices' => 'Ly 1.250k, tem 450k',
                        'design_and_files'    => '',
                        'agreements'          => '',
                        'current_status'      => 'Đang cân nhắc',
                    ],
                ],
                remoteModelId: 'gemini-2.5-flash',
                providerKey: 'gemini',
            ));
        $this->app->instance(CoreAiGatewayContract::class, $gateway);

        // Chưa đủ 3 tin -> trả 422 (không gọi AI Gateway).
        $this->seedMessages($conversation, 2, 1);
        $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conversation->id}/rolling-summary/refresh")
            ->assertStatus(422);

        // Thêm 4 tin nữa (tổng 6 tin — vẫn dưới ngưỡng tự động 40 nhưng bấm "Nén ngay" vẫn chạy được).
        $this->seedMessages($conversation, 4, 3);

        $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conversation->id}/rolling-summary/refresh")
            ->assertOk()
            ->assertJsonPath('data.rolling_summary.version', 1)
            ->assertJsonPath('data.conversation.rolling_summary.version', 1)
            ->assertJsonPath('data.rolling_summary.summary_text', '- Đã báo giá ly 500ml kèm nắp 1.250k và tem 8x6cm 450k.');
    }
}
