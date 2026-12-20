<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Tools\Request as ToolRequest;
use Mockery;
use Modules\AiAgentStudio\Ai\Presets\CentralAssistantPreset;
use Modules\AiAgentStudio\Ai\Tools\DelegateToAgentTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\Delegation\AgentDelegationPolicy;
use Modules\AiAgentStudio\Tools\AuthorizedSdkToolWrapper;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Core\Contracts\AgentDispatchRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Ai\Rules\AgentRuleAssembler;
use Modules\OmniInbox\DTOs\AgentRuleContextDto;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationAiOrchestrator;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử toàn bộ kiến trúc điều phối Agent tập trung
 * (`config/delegatable_agents.php`, `AgentDispatchRegistryContract`,
 * `DelegateToAgentTool`, `SalesConsultantDispatchHandler`, `BossDirectiveRule`)
 * bao gồm phân biệt agent nhân bản Hoa vs Hùng và quy trình 2 bước.
 * =====================================================================
 */
class AgentDelegationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['agent.execute', 'omni_inbox.view', 'omni_inbox.manage'] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    private function makeUser(array $perms = []): User
    {
        $user = User::query()->create([
            'name'     => 'Owner Delegation Test',
            'email'    => 'delegate-' . uniqid() . '@example.test',
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    private function createAgent(string $code, string $name, string $scope, bool $active = true): AiAgent
    {
        return AiAgent::query()->create([
            'code'          => $code,
            'name'          => $name,
            'module_scope'  => $scope,
            'description'   => "Mô tả {$name}",
            'system_prompt' => "Bạn là {$name}.",
            'is_active'     => $active,
        ]);
    }

    /** @return array{channel: InboxChannel, conversation: InboxConversation} */
    private function createChannelAndConversation(
        string $channelName,
        string $agentCode,
        string $personaName,
        bool $isExecutiveChannel = false,
        bool $isTraining = false,
        bool $isExecutiveRoom = false,
    ): array {
        $channel = InboxChannel::query()->create([
            'code'                => 'ch_' . uniqid(),
            'name'                => $channelName,
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => 'ext_' . uniqid(),
            'status'              => ChannelStatus::Active->value,
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'settings_json'       => [
                'ai_agent_preset_key' => $agentCode,
                'ai_persona_name'     => $personaName,
                'is_executive_channel' => $isExecutiveChannel,
            ],
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'uid_' . uniqid(),
            'display_name'     => 'KHÁCH VUI COFFE',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id'  => $channel->id,
            'inbox_contact_id'  => $contact->id,
            'ai_mode'           => ConversationAiMode::AiAuto->value,
            'is_training'       => $isTraining,
            'is_executive_room' => $isExecutiveRoom,
        ]);

        return compact('channel', 'conversation');
    }

    public function test_config_policy_allows_omni_inbox_clones_and_blocks_center_and_technical_agents(): void
    {
        /** @var AgentDelegationPolicy $policy */
        $policy = app(AgentDelegationPolicy::class);

        $this->assertTrue($policy->isAllowed('omni_inbox.sales_consultant', 'omni_inbox'));
        $this->assertTrue($policy->isAllowed('omni_inbox.sales_hung', 'omni_inbox'));

        $this->assertFalse($policy->isAllowed(CentralAssistantPreset::CODE, 'general'));
        $this->assertFalse($policy->isAllowed('visual_style.dna_analyzer', 'visual_style'));
        $this->assertFalse($policy->isAllowed('writing_style.analyzer', 'writing_style'));
        $this->assertFalse($policy->isAllowed('visual_style.art_director', 'visual_style'));
        $this->assertFalse($policy->isAllowed('writing_style.writer', 'writing_style'));

        // Kể cả khi bị cấu hình nhầm đưa Center Agent vào allowed_codes, vẫn bị chặn cứng chống đệ quy.
        config(['aiagentstudio.delegatable_agents.allowed_codes' => [CentralAssistantPreset::CODE]]);
        $this->assertFalse($policy->isAllowed(CentralAssistantPreset::CODE, 'general'));
    }

    public function test_list_action_distinguishes_cloned_agents_hoa_and_hung_and_enforces_permissions(): void
    {
        /** @var AgentToolRegistryContract $toolRegistry */
        $toolRegistry = app(AgentToolRegistryContract::class);
        $this->assertTrue($toolRegistry->has(DelegateToAgentTool::KEY));

        /** @var AgentDispatchRegistryContract $dispatchRegistry */
        $dispatchRegistry = app(AgentDispatchRegistryContract::class);
        $this->assertTrue($dispatchRegistry->hasScope('omni_inbox'));

        $this->createAgent('omni_inbox.sales_consultant', 'Tư vấn Hoa', 'omni_inbox');
        $this->createAgent('omni_inbox.sales_hung', 'Tư vấn Hùng (Nhân bản)', 'omni_inbox');
        $this->createAgent('visual_style.dna_analyzer', 'Phân tích DNA Ảnh', 'visual_style');
        $this->createAgent(CentralAssistantPreset::CODE, 'Center Agent', 'general');

        $this->createChannelAndConversation('Zalo Malibu Hoa', 'omni_inbox.sales_consultant', 'Hoa');
        $this->createChannelAndConversation('Zalo Malibu Hùng', 'omni_inbox.sales_hung', 'Hùng');
        $this->createChannelAndConversation('Phòng Điều Hành', 'omni_inbox.sales_consultant', 'Mai', isExecutiveChannel: true);

        $tool = $toolRegistry->get(DelegateToAgentTool::KEY);

        // Thiếu agent.execute -> bị wrapper chặn.
        $noExecUser = $this->makeUser(['omni_inbox.manage']);
        $wrapper = new AuthorizedSdkToolWrapper(
            $tool,
            new AgentExecutionContext(userId: $noExecUser->id),
            new ToolTraceCollector(),
        );
        $denied = json_decode((string) $wrapper->handle(new ToolRequest(['action' => 'list'])), true);
        $this->assertFalse($denied['ok'] ?? true);
        $this->assertSame('permission_denied', $denied['error'] ?? null);

        // Có agent.execute + omni_inbox.manage -> thấy đúng 2 agent Hoa & Hùng kèm kênh riêng, không thấy agent kỹ thuật hay phòng Điều hành.
        $owner = $this->makeUser(['agent.execute', 'omni_inbox.manage']);
        $listRes = json_decode($tool->execute(['action' => 'list'], new AgentExecutionContext(userId: $owner->id)), true);

        $this->assertTrue($listRes['ok'] ?? false);
        $this->assertSame(2, $listRes['count'] ?? 0);

        $byCode = collect($listRes['agents'] ?? [])->keyBy('code');
        $this->assertTrue($byCode->has('omni_inbox.sales_consultant'));
        $this->assertTrue($byCode->has('omni_inbox.sales_hung'));
        $this->assertFalse($byCode->has('visual_style.dna_analyzer'));
        $this->assertFalse($byCode->has(CentralAssistantPreset::CODE));

        $this->assertCount(1, $byCode['omni_inbox.sales_consultant']['targets']);
        $this->assertSame('Hoa', $byCode['omni_inbox.sales_consultant']['targets'][0]['ai_persona_name']);
        $this->assertCount(1, $byCode['omni_inbox.sales_hung']['targets']);
        $this->assertSame('Hùng', $byCode['omni_inbox.sales_hung']['targets'][0]['ai_persona_name']);
    }

    public function test_dispatch_detects_hoa_vs_hung_channel_mismatch_and_blocks_internal_rooms_and_technical_agents(): void
    {
        $this->createAgent('omni_inbox.sales_consultant', 'Tư vấn Hoa', 'omni_inbox');
        $this->createAgent('omni_inbox.sales_hung', 'Tư vấn Hùng', 'omni_inbox');
        $this->createAgent('visual_style.dna_analyzer', 'Phân tích DNA Ảnh', 'visual_style');

        ['conversation' => $hoaConv] = $this->createChannelAndConversation('Zalo Hoa', 'omni_inbox.sales_consultant', 'Hoa');
        ['conversation' => $trainingConv] = $this->createChannelAndConversation('Zalo Hoa Train', 'omni_inbox.sales_consultant', 'Hoa', isTraining: true);

        $owner = $this->makeUser(['agent.execute', 'omni_inbox.manage']);
        $ctx = new AgentExecutionContext(userId: $owner->id);
        $tool = app(DelegateToAgentTool::class);

        // Chặn agent kỹ thuật ngay từ tầng policy.
        $techRes = json_decode($tool->execute([
            'action'     => 'dispatch',
            'agent_code' => 'visual_style.dna_analyzer',
            'target_id'  => $hoaConv->id,
            'directive'  => 'Phân tích ảnh',
        ], $ctx), true);
        $this->assertFalse($techRes['ok'] ?? true);
        $this->assertSame('agent_not_delegatable', $techRes['error'] ?? null);

        // Gọi nhầm Hùng vào ô chat do Hoa phụ trách -> báo rõ mismatch!
        $mismatchRes = json_decode($tool->execute([
            'action'     => 'dispatch',
            'agent_code' => 'omni_inbox.sales_hung',
            'target_id'  => $hoaConv->id,
            'directive'  => 'Xác nhận đã nhận tiền',
            'mode'       => 'draft',
        ], $ctx), true);
        $this->assertFalse($mismatchRes['ok'] ?? true);
        $this->assertSame('agent_channel_mismatch', $mismatchRes['error'] ?? null);
        $this->assertSame('omni_inbox.sales_consultant', $mismatchRes['data']['assigned_agent_code'] ?? null);
        $this->assertSame('Hoa', $mismatchRes['data']['ai_persona_name'] ?? null);

        // Chặn phòng Train AI.
        $trainRes = json_decode($tool->execute([
            'action'     => 'dispatch',
            'agent_code' => 'omni_inbox.sales_consultant',
            'target_id'  => $trainingConv->id,
            'directive'  => 'Nhắn khách',
            'mode'       => 'draft',
        ], $ctx), true);
        $this->assertFalse($trainRes['ok'] ?? true);
        $this->assertSame('internal_room_blocked', $trainRes['error'] ?? null);
    }

    public function test_boss_directive_rule_takes_top_priority_and_disables_closure_silence(): void
    {
        ['channel' => $channel, 'conversation' => $conversation] = $this->createChannelAndConversation(
            'Zalo Hoa',
            'omni_inbox.sales_consultant',
            'Hoa',
        );

        $windowBundle = ['seen' => collect(), 'unseen' => collect(), 'all' => collect(), 'meta' => []];
        $assembler = app(AgentRuleAssembler::class);

        $normalCtx = new AgentRuleContextDto(
            channel: $channel,
            conversation: $conversation,
            windowBundle: $windowBundle,
            analysisOnly: false,
            isGroup: false,
            isFirstOutboundReply: false,
        );
        $this->assertNotContains('boss_directive', $assembler->activeRuleKeys($normalCtx));
        $this->assertContains('conversation_closure', $assembler->activeRuleKeys($normalCtx));

        $bossCtx = new AgentRuleContextDto(
            channel: $channel,
            conversation: $conversation,
            windowBundle: $windowBundle,
            analysisOnly: false,
            isGroup: false,
            isFirstOutboundReply: false,
            bossDirective: 'chị nhận được tiền rồi, e trả lời xác nhận đi',
        );
        $activeKeys = $assembler->activeRuleKeys($bossCtx);
        $this->assertSame('boss_directive', $activeKeys[0] ?? null);
        $this->assertNotContains('conversation_closure', $activeKeys);

        $section = (string) $assembler->formatSection($bossCtx);
        $this->assertStringContainsString('chị nhận được tiền rồi, e trả lời xác nhận đi', $section);
        $this->assertStringContainsString('should_reply: true', $section);
    }

    public function test_full_two_step_delegation_draft_then_confirmed_send_without_recalling_llm(): void
    {
        Queue::fake();
        Event::fake([ConversationUpdated::class]);

        $this->createAgent('omni_inbox.sales_consultant', 'Tư vấn Hoa', 'omni_inbox');
        ['conversation' => $conversation] = $this->createChannelAndConversation(
            'In Ấn Malibu Print',
            'omni_inbox.sales_consultant',
            'Hoa',
        );

        $hoaDraft = 'Dạ em Hoa cảm ơn chị nhiều ạ, shop đã nhận được 1.370.000đ thanh toán đơn đã giao rồi chị nha!';

        $mockOrchestrator = Mockery::mock(ConversationAiOrchestrator::class);
        $mockOrchestrator->shouldReceive('handleConversation')
            ->once()
            ->withArgs(function (
                int $conversationId,
                ?string $expectedDebounceToken,
                bool $forceDraftOnly,
                ?int $initiatorUserId,
                bool $analysisOnly,
                ?string $bossDirective,
                ?string $overrideAgentCode,
            ) use ($conversation): bool {
                return $conversationId === $conversation->id
                    && $forceDraftOnly === true
                    && $analysisOnly === false
                    && $bossDirective === 'chị nhận được tiền rồi, e trả lời xác nhận đi'
                    && $overrideAgentCode === 'omni_inbox.sales_consultant';
            })
            ->andReturnUsing(function () use ($conversation, $hoaDraft): array {
                $conversation->forceFill([
                    'pending_ai_draft_text'      => $hoaDraft,
                    'pending_ai_draft_meta_json' => ['generated_at' => now()->toIso8601String()],
                ])->save();

                return [
                    'status'       => 'draft_saved',
                    'draft_text'   => $hoaDraft,
                    'execution_id' => 'exec-hoa-1',
                    'ai_run_id'    => 'run-hoa-1',
                ];
            });
        $this->app->instance(ConversationAiOrchestrator::class, $mockOrchestrator);

        $owner = $this->makeUser(['agent.execute', 'omni_inbox.manage']);
        $ctx = new AgentExecutionContext(userId: $owner->id);
        $tool = app(DelegateToAgentTool::class);

        // Bước 1: Center Agent truyền nguyên văn chỉ thị của sếp (bỏ trống agent_code -> tự khớp agent của kênh = Hoa).
        $draftRes = json_decode($tool->execute([
            'action'    => 'dispatch',
            'target_id' => $conversation->id,
            'directive' => 'chị nhận được tiền rồi, e trả lời xác nhận đi',
            'mode'      => 'draft',
        ], $ctx), true);

        $this->assertTrue($draftRes['ok'] ?? false);
        $this->assertSame('draft_ready', $draftRes['status'] ?? null);
        $this->assertSame('omni_inbox.sales_consultant', $draftRes['agent_code'] ?? null);
        $this->assertSame($hoaDraft, $draftRes['data']['draft_text'] ?? null);
        $this->assertSame('Hoa', $draftRes['data']['ai_persona_name'] ?? null);
        Queue::assertNothingPushed();

        // Bước 2a: gọi send nhưng confirmed=false -> yêu cầu xác nhận, chưa gửi.
        $confirmRes = json_decode($tool->execute([
            'action'    => 'dispatch',
            'target_id' => $conversation->id,
            'mode'      => 'send',
            'confirmed' => false,
        ], $ctx), true);
        $this->assertTrue($confirmRes['ok'] ?? false);
        $this->assertSame('confirmation_required', $confirmRes['status'] ?? null);
        $this->assertSame($hoaDraft, $confirmRes['data']['draft_text'] ?? null);
        Queue::assertNothingPushed();

        // Bước 2b: sếp xác nhận -> gửi ĐÚNG bản nháp của Hoa, KHÔNG gọi LLM lại (mock ->once() kiểm chứng!).
        $sendRes = json_decode($tool->execute([
            'action'    => 'dispatch',
            'target_id' => $conversation->id,
            'mode'      => 'send',
            'confirmed' => true,
        ], $ctx), true);

        $this->assertTrue($sendRes['ok'] ?? false);
        $this->assertSame('executed', $sendRes['status'] ?? null);
        $this->assertSame($hoaDraft, $sendRes['data']['content'] ?? null);
        $this->assertFalse($sendRes['data']['was_ai_edited'] ?? true);

        $msg = InboxMessage::query()->findOrFail($sendRes['data']['message_id']);
        $this->assertSame(MessageDirection::Outbound->value, $msg->direction);
        $this->assertSame(MessageSenderType::AiAuto->value, $msg->sender_type);
        $this->assertSame($owner->id, $msg->sender_user_id);
        $this->assertSame(MessageDeliveryStatus::Pending->value, $msg->delivery_status);
        $this->assertSame('center_agent_delegation', $msg->platform_payload_json['source'] ?? null);
        $this->assertSame('omni_inbox.sales_consultant', $msg->platform_payload_json['delegated_agent_code'] ?? null);
        $this->assertSame('chị nhận được tiền rồi, e trả lời xác nhận đi', $msg->platform_payload_json['boss_directive'] ?? null);

        $conversation->refresh();
        $this->assertNull($conversation->pending_ai_draft_text);

        Queue::assertPushed(SendOutboundMessageJob::class, 1);
        Event::assertDispatched(ConversationUpdated::class, 1);
    }
}
