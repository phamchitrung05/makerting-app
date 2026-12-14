<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Models\AiAgent;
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
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử phân công AI Agent riêng theo từng kênh
 * OmniInbox (`settings_json.ai_agent_preset_key`) và fallback an toàn
 * khi Agent nhân bản bị xóa hoặc tạm tắt.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - makeAdmin(): tạo user Sanctum phục vụ test API kênh kết nối.
 * - test_options_filters_active_omni_inbox_agents_only(): xác minh `options()` lọc đúng Agent scope `omni_inbox` active.
 * - test_channel_store_and_update_validate_and_persist_ai_agent_preset_key(): xác minh validate + lưu/clear `ai_agent_preset_key`.
 * - test_orchestrator_routes_to_channel_assigned_agent_and_falls_back_if_deleted(): xác minh điều phối đúng Agent kênh & fallback khi xóa Agent.
 * =====================================================================
 */
class ChannelAgentAssignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function makeAdmin(): User
    {
        $user = User::query()->create([
            'name'      => 'Channel Agent Test Admin',
            'email'     => 'channel-agent-' . uniqid() . '@example.com',
            'password'  => Hash::make('secret123'),
            'is_active' => true,
        ]);

        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    public function test_options_filters_active_omni_inbox_agents_only(): void
    {
        $this->makeAdmin();

        AiAgent::create([
            'code'          => 'omni_inbox.sales_consultant',
            'name'          => 'Tư vấn Mặc định',
            'module_scope'  => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt' => 'Prompt mặc định',
            'is_system'     => true,
            'is_active'     => true,
        ]);

        AiAgent::create([
            'code'          => 'omni_inbox.sales_consultant_copy',
            'name'          => 'Tư vấn Kênh VIP',
            'module_scope'  => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt' => 'Prompt VIP',
            'is_system'     => false,
            'is_active'     => true,
        ]);

        AiAgent::create([
            'code'          => 'omni_inbox.paused_agent',
            'name'          => 'Agent Tạm Tắt',
            'module_scope'  => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt' => 'Prompt paused',
            'is_system'     => false,
            'is_active'     => false,
        ]);

        AiAgent::create([
            'code'          => 'blog.seo_writer',
            'name'          => 'Blog Writer',
            'module_scope'  => AiAgent::SCOPE_BLOG,
            'system_prompt' => 'Prompt blog',
            'is_system'     => true,
            'is_active'     => true,
        ]);

        $res = $this->getJson('/api/v1/admin/omni-inbox/options');
        $res->assertStatus(200);

        $platforms = collect($res->json('data.platforms'))->keyBy('value');
        $this->assertTrue((bool) data_get($platforms, 'zalo_personal.is_ready'));
        $this->assertSame('Zalo Cá nhân', data_get($platforms, 'zalo_personal.label'));

        $adminUsers = collect($res->json('data.admin_users'));
        $this->assertNotEmpty($adminUsers);

        $this->assertSame('studio.central_assistant', $res->json('data.executive_agent.code'));

        $codes = collect($res->json('data.ai_agents'))->pluck('code')->all();
        $this->assertContains('omni_inbox.sales_consultant', $codes);
        $this->assertContains('omni_inbox.sales_consultant_copy', $codes);
        $this->assertNotContains('omni_inbox.paused_agent', $codes);
        $this->assertNotContains('blog.seo_writer', $codes);
    }

    public function test_channel_store_and_update_validate_and_persist_ai_agent_preset_key(): void
    {
        $this->makeAdmin();

        AiAgent::create([
            'code'          => 'omni_inbox.sales_copy',
            'name'          => 'Tư vấn Bản sao',
            'module_scope'  => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt' => 'Prompt copy',
            'is_system'     => false,
            'is_active'     => true,
        ]);

        AiAgent::create([
            'code'          => 'blog.wrong_scope',
            'name'          => 'Blog Wrong Scope',
            'module_scope'  => AiAgent::SCOPE_BLOG,
            'system_prompt' => 'Blog prompt',
            'is_system'     => false,
            'is_active'     => true,
        ]);

        // Reject wrong-scope agent on store.
        $this->postJson('/api/v1/admin/omni-inbox/channels', [
            'name'          => 'Kênh Zalo Test',
            'platform'      => InboxPlatform::ZaloPersonal->value,
            'auth_type'     => 'qr_session',
            'settings_json' => [
                'ai_agent_preset_key' => 'blog.wrong_scope',
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['settings_json.ai_agent_preset_key']);

        // Store with valid duplicated omni_inbox agent.
        $storeRes = $this->postJson('/api/v1/admin/omni-inbox/channels', [
            'name'          => 'Kênh Zalo Ly Nhựa',
            'platform'      => InboxPlatform::ZaloPersonal->value,
            'auth_type'     => 'qr_session',
            'settings_json' => [
                'ai_agent_preset_key' => 'omni_inbox.sales_copy',
                'ai_persona_name'     => 'Nhi',
            ],
        ]);
        $storeRes->assertStatus(201);
        $channelId = (int) $storeRes->json('data.id');
        $this->assertSame('omni_inbox.sales_copy', $storeRes->json('data.settings_json.ai_agent_preset_key'));

        // Reject nonexistent agent on update.
        $this->putJson("/api/v1/admin/omni-inbox/channels/{$channelId}", [
            'settings_json' => [
                'ai_agent_preset_key' => 'omni_inbox.does_not_exist',
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['settings_json.ai_agent_preset_key']);

        // Allow clearing back to null (inherit global settings).
        $clearRes = $this->putJson("/api/v1/admin/omni-inbox/channels/{$channelId}", [
            'settings_json' => [
                'ai_agent_preset_key' => null,
            ],
        ]);
        $clearRes->assertStatus(200);
        $this->assertNull($clearRes->json('data.settings_json.ai_agent_preset_key'));

        // Turning on executive channel clears consultant agent key cleanly.
        $execRes = $this->putJson("/api/v1/admin/omni-inbox/channels/{$channelId}", [
            'settings_json' => [
                'is_executive_channel' => true,
                'ai_agent_preset_key'  => 'omni_inbox.sales_copy',
            ],
        ]);
        $execRes->assertStatus(200);
        $this->assertTrue((bool) $execRes->json('data.settings_json.is_executive_channel'));
        $this->assertNull($execRes->json('data.settings_json.ai_agent_preset_key'));
    }

    public function test_orchestrator_routes_to_channel_assigned_agent_and_falls_back_if_deleted(): void
    {
        Queue::fake();
        $user = $this->makeAdmin();

        $systemAgent = AiAgent::create([
            'code'          => 'omni_inbox.sales_consultant',
            'name'          => 'Tư vấn Hệ thống',
            'module_scope'  => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt' => 'System prompt',
            'is_system'     => true,
            'is_active'     => true,
        ]);

        $customAgent = AiAgent::create([
            'code'          => 'omni_inbox.vip_copy',
            'name'          => 'Tư vấn Kênh VIP',
            'module_scope'  => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt' => 'VIP prompt',
            'is_system'     => false,
            'is_active'     => true,
        ]);

        $channelWithAgent = InboxChannel::query()->create([
            'code'            => 'channel-vip-' . uniqid(),
            'platform'        => InboxPlatform::ZaloPersonal->value,
            'name'            => 'Zalo VIP',
            'default_ai_mode' => ConversationAiMode::AiDraft->value,
            'settings_json'   => ['ai_agent_preset_key' => $customAgent->code],
            'created_by'      => $user->id,
        ]);

        $contact = $channelWithAgent->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'cust_' . uniqid(),
            'display_name'     => 'Khách VIP',
        ]);

        $conv = InboxConversation::query()->create([
            'inbox_channel_id'         => $channelWithAgent->id,
            'inbox_contact_id'         => $contact->id,
            'thread_type'              => 'user',
            'status'                   => 'open',
            'ai_mode'                  => ConversationAiMode::AiDraft->value,
            'last_customer_message_at' => now(),
        ]);

        InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Báo giá giúp mình 1000 ly 700ml',
            'sent_at'         => now(),
        ]);

        $capturedCodes = [];
        $runner = $this->mock(AgentStudioRunner::class);
        $runner->shouldReceive('runSync')
            ->once()
            ->andReturnUsing(function (AgentRunInputDto $input) use (&$capturedCodes, $customAgent): AgentRunResultDto {
                $capturedCodes[] = $input->agentCodeOrId;

                return new AgentRunResultDto(
                    executionId: 'exec-channel-vip',
                    agentId: $customAgent->id,
                    agentCode: (string) $input->agentCodeOrId,
                    conversationId: null,
                    text: json_encode([
                        'reply_text' => 'Dạ em gửi bảng giá 1000 ly 700ml cho anh/chị ạ.',
                        'summary'    => 'Khách hỏi báo giá 1000 ly 700ml.',
                    ], JSON_UNESCAPED_UNICODE),
                    structuredData: [
                        'reply_text' => 'Dạ em gửi bảng giá 1000 ly 700ml cho anh/chị ạ.',
                        'summary'    => 'Khách hỏi báo giá 1000 ly 700ml.',
                    ],
                    aiRunId: 'run-channel-vip',
                );
            });

        $result = app(ConversationAiOrchestrator::class)->handleConversation(
            conversationId: $conv->id,
            forceDraftOnly: true,
        );

        $this->assertSame('draft_saved', $result['status']);
        $this->assertSame([$customAgent->code], $capturedCodes);

        // Khi Agent nhân bản bị xóa -> ConfigService tự fallback an toàn về Agent mặc định, không làm lỗi kênh.
        $customAgent->delete();
        $resolvedAfterDelete = app(OmniInboxConfigService::class)->agentPresetKey($channelWithAgent->fresh());
        $this->assertSame($systemAgent->code, $resolvedAfterDelete);
    }
}
