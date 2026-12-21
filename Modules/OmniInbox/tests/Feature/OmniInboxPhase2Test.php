<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\AiAgentStudio\Ai\Tools\SearchStudioKnowledgeTool;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Adapters\InboxDesignMockupTaskCenterAdapter;
use Modules\OmniInbox\Adapters\InboxEscalationTaskCenterAdapter;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\OmniInbox\Ai\Skills\SalesConsultationSkill;
use Modules\OmniInbox\Ai\Tools\EscalateToStaffTool;
use Modules\OmniInbox\Ai\Tools\GetConversationContextTool;
use Modules\OmniInbox\Ai\Tools\UpdateContactInfoTool;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationEscalated;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Events\InboxRealtimeBroadcast;
use Modules\OmniInbox\Jobs\ProcessInboundDebounceJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ChannelTokenService;
use Modules\OmniInbox\Services\ContactPhoneNormalizerService;
use Modules\OmniInbox\Services\ConversationAiOrchestrator;
use Modules\OmniInbox\Services\InboundMessageIngestService;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\OmniInbox\Settings\OmniInboxSettings;
use Modules\Settings\Registries\SettingsRegistry;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Models\WritingProfile;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test Phase 2 module OmniInbox (Settings 3 tầng,
 * AI Agent tư vấn 24/7, Tools, Debounce Job và API duyệt bản nháp AI).
 * =====================================================================
 *
 * Kiểm chứng toàn bộ luồng AI Agent Studio tích hợp `WritingStyle`, `VisualStyle`,
 * `TaskCenter`, cơ chế debounce chống trùng, chuyển chế độ `ai_draft` / `ai_auto` /
 * `human_takeover` và vòng đời tạo/sửa/duyệt/hủy bản nháp AI.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(): dọn cache permission, chạy settings migration và tạo quyền settings.omni_inbox.*.
 * - adminUser(array $permissions): tạo tài khoản Admin gắn quyền test.
 * - makeUsableWritingProfile(string $name): tạo WritingProfile mẫu khả dụng.
 * - makeUsableVisualStyle(string $name): tạo VisualStyle mẫu khả dụng.
 * - test_omni_inbox_settings_registers_and_supports_3_tier_inheritance(): test Settings API & kế thừa 3 tầng.
 * - test_registers_ai_preset_skill_tools_and_task_center_adapters(): test đăng ký Preset/Skill/Tools/TaskCenter.
 * - test_tools_read_context_search_won_qa_and_escalate_to_staff(): test 3 AI tools nội bộ.
 * - test_inbound_ingest_dispatches_debounce_job_and_guards_stale_tokens(): test debounce & guard token cũ.
 * - test_orchestrator_uses_settings_styles_and_handles_draft_auto_and_window_guard(): test orchestrator & cửa sổ 24h.
 * - test_ai_assist_endpoints_generate_approve_with_edit_and_discard(): test API tạo/sửa-duyệt/hủy bản nháp AI.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mock `AgentStudioRunner`, `Http::fake`, `Queue::fake`, `Event::fake`, Sanctum user.
 * - OUTPUT: PHPUnit assertions xác minh toàn bộ luồng Phase 2 OmniInbox.
 * =====================================================================
 */
class OmniInboxPhase2Test extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Thiết lập permission và migrate bảng settings của OmniInbox trước mỗi test case.
     * INPUT: không. OUTPUT: void.
     */
    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->artisan('migrate', ['--path' => 'Modules/OmniInbox/database/settings', '--realpath' => true]);

        foreach (['settings.omni_inbox.view', 'settings.omni_inbox.manage'] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    /**
     * CHỨC NĂNG: Tạo user quản trị gắn tập quyền test được chỉ định.
     * INPUT: array<int, string> $permissions. OUTPUT: User.
     */
    private function adminUser(array $permissions = ['settings.omni_inbox.view', 'settings.omni_inbox.manage']): User
    {
        $user = User::query()->create([
            'name'     => 'Omni Phase 2 Admin',
            'email'    => 'omni2-' . uniqid() . '@example.com',
            'password' => Hash::make('secret123'),
        ]);
        $user->givePermissionTo($permissions);

        return $user;
    }

    /**
     * CHỨC NĂNG: Tạo bản ghi `WritingProfile` active phục vụ test tiêm giọng văn vào AI Agent.
     * INPUT: string $name. OUTPUT: WritingProfile.
     */
    private function makeUsableWritingProfile(string $name = 'Giọng Malibu Gần Gũi'): WritingProfile
    {
        return WritingProfile::query()->create([
            'name'                   => $name,
            'description'            => 'Văn phong tư vấn in ấn nhanh nhẹn',
            'content_type'           => WritingContentType::SocialPost->value,
            'language'               => 'vi',
            'status'                 => WritingProfileStatus::Active->value,
            'is_active'              => true,
            'is_default'             => true,
            'compiled_system_prompt' => 'Xưng mình - bạn, câu gọn gàng, thân thiện.',
            'dna_json'               => [
                'schema_version' => 2,
                'persona_stance' => [
                    'self_pronouns'     => ['value' => ['mình'], 'state' => 'confirmed'],
                    'audience_pronouns' => ['value' => ['bạn'], 'state' => 'confirmed'],
                ],
                'guardrails_anchors' => [
                    'style_anchors' => [
                        ['role' => 'Chào hỏi', 'excerpt' => 'Chào bạn, bên mình nhận in nhanh trong ngày nha!'],
                    ],
                    'source_specific_items' => ['Mẫu cũ 99k'],
                ],
            ],
        ]);
    }

    /**
     * CHỨC NĂNG: Tạo bản ghi `VisualStyle` active phục vụ test tiêm phong cách ảnh vào AI Agent.
     * INPUT: string $name. OUTPUT: VisualStyle.
     */
    private function makeUsableVisualStyle(string $name = 'Mockup Studio Sáng'): VisualStyle
    {
        return VisualStyle::query()->create([
            'name'       => $name,
            'status'     => VisualStyleStatus::Active->value,
            'is_enabled' => true,
            'dna_json'   => [
                'composition' => ['framing' => 'product_hero'],
                'lighting'    => ['mood' => 'soft_daylight'],
            ],
        ]);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng `OmniInboxSettings` đăng ký vào SettingsRegistry, lưu qua API và kế thừa 3 tầng.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_omni_inbox_settings_registers_and_supports_3_tier_inheritance(): void
    {
        $admin = $this->adminUser();
        Sanctum::actingAs($admin, ['*']);

        $this->assertTrue(app(SettingsRegistry::class)->has(OmniInboxSettings::group()));

        $writing = $this->makeUsableWritingProfile();
        $visual = $this->makeUsableVisualStyle();

        $getRes = $this->getJson('/api/v1/admin/settings/omni_inbox')
            ->assertOk()
            ->assertJsonPath('data.group', 'omni_inbox');

        $version = (int) $getRes->json('data.version');

        $this->putJson('/api/v1/admin/settings/omni_inbox', [
            'expected_version' => $version,
            'values'           => [
                'default_writing_profile_id' => $writing->id,
                'default_visual_style_id'    => $visual->id,
                'default_ai_mode'            => ConversationAiMode::AiAuto->value,
                'global_sales_instructions'  => 'Báo giá theo kích thước và số lượng, giờ làm 8h-17h30.',
                'debounce_seconds'           => 6,
                'human_pause_minutes'        => 45,
                'ai_auto_generate_image'     => false,
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.values.default_writing_profile_id', $writing->id)
            ->assertJsonPath('data.values.default_visual_style_id', $visual->id)
            ->assertJsonPath('data.values.debounce_seconds', 6);

        $config = app(OmniInboxConfigService::class);
        $channelInherit = new InboxChannel(['default_ai_mode' => ConversationAiMode::AiDraft->value]);
        $convInherit = new InboxConversation();

        $this->assertSame($writing->id, $config->defaultWritingProfileId($channelInherit, $convInherit));
        $this->assertSame($visual->id, $config->defaultVisualStyleId($channelInherit, $convInherit));
        $this->assertSame(6, $config->debounceSeconds($channelInherit));
        $this->assertFalse($config->autoGenerateImageEnabled($channelInherit));

        // Channel override beats global
        $writingChannel = $this->makeUsableWritingProfile('Giọng Riêng Fanpage 2');
        $channelOverride = new InboxChannel([
            'default_writing_profile_id' => $writingChannel->id,
            'settings_json'              => ['debounce_seconds' => 3],
        ]);
        $this->assertSame($writingChannel->id, $config->defaultWritingProfileId($channelOverride, $convInherit));
        $this->assertSame(3, $config->debounceSeconds($channelOverride));

        // Conversation override beats channel
        $writingConv = $this->makeUsableWritingProfile('Giọng Riêng Khách VIP');
        $convOverride = new InboxConversation(['writing_profile_id' => $writingConv->id]);
        $this->assertSame($writingConv->id, $config->defaultWritingProfileId($channelOverride, $convOverride));
    }

    /**
     * CHỨC NĂNG: Kiểm chứng OmniInbox đăng ký đủ 3 Tools, Skill, Preset vào AiAgentStudio và 2 Adapters vào TaskCenter.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_registers_ai_preset_skill_tools_and_task_center_adapters(): void
    {
        $toolRegistry = app(AgentToolRegistryContract::class);
        $skillRegistry = app(AgentSkillRegistryContract::class);
        $presetRegistry = app(AgentPresetRegistry::class);
        $taskRegistry = app(TaskRunAdapterRegistry::class);

        $this->assertNotNull($toolRegistry->get(GetConversationContextTool::KEY));
        $this->assertNotNull($toolRegistry->get(SearchStudioKnowledgeTool::KEY));
        $this->assertNull($toolRegistry->get('omni_inbox.search_approved_qa'));
        $this->assertNotNull($toolRegistry->get(EscalateToStaffTool::KEY));
        $this->assertNotNull($toolRegistry->get(UpdateContactInfoTool::KEY));
        $this->assertNotNull($skillRegistry->get(SalesConsultationSkill::CODE));
        $this->assertNotNull($presetRegistry->get(SalesConsultantPreset::CODE));

        $this->assertTrue($taskRegistry->has(InboxDesignMockupTaskCenterAdapter::MODULE, InboxDesignMockupTaskCenterAdapter::TASK_TYPE));
        $this->assertTrue($taskRegistry->has(InboxEscalationTaskCenterAdapter::MODULE, InboxEscalationTaskCenterAdapter::TASK_TYPE));

        app(AgentSkillSyncService::class)->syncAll();
        app(AgentPresetSyncService::class)->syncAll();

        $skill = AiAgentSkill::query()->where('code', SalesConsultationSkill::CODE)->first();
        $agent = AiAgent::query()->where('code', SalesConsultantPreset::CODE)->first();

        $this->assertNotNull($skill);
        $this->assertSame(AiAgent::SCOPE_OMNI_INBOX, $skill->module_scope);
        $this->assertNotNull($agent);
        $this->assertSame(AiAgent::SCOPE_OMNI_INBOX, $agent->module_scope);
        $this->assertContains('studio.query_data', $agent->enabled_tools_json);
        $this->assertContains(SearchStudioKnowledgeTool::KEY, $agent->enabled_tools_json);
        $this->assertNotContains('omni_inbox.search_approved_qa', $agent->enabled_tools_json);
        $this->assertContains(GetConversationContextTool::KEY, $agent->enabled_tools_json);
        $this->assertContains(UpdateContactInfoTool::KEY, $agent->enabled_tools_json);
        $this->assertContains('media.generate_image', $agent->enabled_tools_json);
        $this->assertNotContains('writing_style.get_dna', $agent->enabled_tools_json);
        $this->assertNotContains('visual_style.get_dna', $agent->enabled_tools_json);
        $this->assertNotContains('media.search', $agent->enabled_tools_json);
        $this->assertContains('writing_style', $agent->allowed_query_entities_json);
        $this->assertContains('visual_style', $agent->allowed_query_entities_json);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng 3 tools (`GetConversationContextTool`, `SearchStudioKnowledgeTool`, `EscalateToStaffTool`).
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_tools_read_context_search_won_qa_and_escalate_to_staff(): void
    {
        Event::fake([ConversationEscalated::class]);

        $channel = InboxChannel::query()->create([
            'code'     => 'fb-tools-test',
            'platform' => InboxPlatform::FacebookMessenger->value,
            'name'     => 'Malibu Print FB',
        ]);

        // Hội thoại đã chốt KHÔNG được rò rỉ trực tiếp qua SearchStudioKnowledgeTool khi chưa duyệt vào Kho Tri thức.
        $wonContact = $channel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_WON',
            'display_name'     => 'Chị Hoa',
        ]);
        $wonConv = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $wonContact->id,
            'outcome'          => ConversationOutcome::Won->value,
        ]);
        InboxMessage::query()->create([
            'conversation_id' => $wonConv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'content'         => 'In tem decal tròn 5cm số lượng 1000 con giá sao ạ?',
            'sent_at'         => now()->subDay(),
        ]);
        InboxMessage::query()->create([
            'conversation_id' => $wonConv->id,
            'direction'       => MessageDirection::Outbound->value,
            'sender_type'     => MessageSenderType::Staff->value,
            'content'         => 'Dạ tem decal tròn 5cm 1000 con giá 250k in lấy trong ngày ạ.',
            'sent_at'         => now()->subDay()->addMinute(),
        ]);

        // Active conversation
        $activeContact = $channel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_ACTIVE',
            'display_name'     => 'Anh Minh',
            'phone'            => '0901234567',
        ]);
        $activeConv = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $activeContact->id,
            'context_json'     => ['page_url' => 'https://malibuprint.vn/tem-decal'],
        ]);
        InboxMessage::query()->create([
            'conversation_id' => $activeConv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'content'         => 'Mình cần in tem decal số lượng lớn và muốn gặp nhân viên.',
            'sent_at'         => now(),
        ]);

        $ctx = new \Modules\AiAgentStudio\DTOs\AgentExecutionContext(variables: ['inbox_conversation_id' => $activeConv->id]);

        $contextJson = json_decode(app(GetConversationContextTool::class)->execute([], $ctx), true);
        $this->assertTrue($contextJson['ok']);
        $this->assertSame('Anh Minh', $contextJson['conversation']['contact']['display_name']);
        $this->assertCount(1, $contextJson['conversation']['messages']);

        $qaJson = json_decode(app(SearchStudioKnowledgeTool::class)->execute(['query' => 'tem decal'], $ctx), true);
        $this->assertTrue($qaJson['ok']);
        $this->assertSame(0, $qaJson['count']);
        $this->assertSame([], $qaJson['items']);

        $escJson = json_decode(app(EscalateToStaffTool::class)->execute([
            'reason'   => 'Khách yêu cầu gặp nhân viên chốt đơn sỉ',
            'priority' => 'high',
        ], $ctx), true);

        $this->assertTrue($escJson['ok']);
        $this->assertTrue($activeConv->fresh()->needs_human_attention);
        $this->assertStringContainsString('gặp nhân viên', (string) $activeConv->fresh()->escalation_reason);
        $this->assertSame(1, SystemTaskRun::query()->where('task_type', InboxEscalationTaskCenterAdapter::TASK_TYPE)->count());
        Event::assertDispatched(ConversationEscalated::class);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng `InboundMessageIngestService` đẩy `ProcessInboundDebounceJob` và orchestrator bỏ qua token cũ/takeover.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_inbound_ingest_dispatches_debounce_job_and_guards_stale_tokens(): void
    {
        Queue::fake();

        $channel = InboxChannel::query()->create([
            'code'                => 'fb-debounce-test',
            'platform'            => InboxPlatform::FacebookMessenger->value,
            'external_channel_id' => 'PAGE_DEB',
            'name'                => 'FB Debounce Test',
            'default_ai_mode'     => ConversationAiMode::AiDraft->value,
            'settings_json'       => ['debounce_seconds' => 5],
        ]);

        $ingest = app(InboundMessageIngestService::class);
        $msg = $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'PSID_DEB',
            externalMessageId: 'm_deb_1',
            content: 'Alo shop ơi',
            sentAt: now()->toImmutable(),
            senderDisplayName: 'Khách Debounce',
        ));

        $conv = $msg->conversation;
        Queue::assertPushed(ProcessInboundDebounceJob::class, function (ProcessInboundDebounceJob $job) use ($conv): bool {
            return $job->conversationId === $conv->id && $job->debounceToken === $conv->debounce_token;
        });

        // Stale debounce token -> skipped without running AgentStudioRunner
        $result = app(ConversationAiOrchestrator::class)->handleConversation(
            conversationId: $conv->id,
            expectedDebounceToken: 'stale-token-mismatch',
        );
        $this->assertSame('skipped', $result['status']);
        $this->assertSame('debounce_superseded', $result['reason']);

        // Human takeover -> skipped
        $conv->forceFill(['ai_mode' => ConversationAiMode::HumanTakeover->value])->save();
        $result2 = app(ConversationAiOrchestrator::class)->handleConversation(
            conversationId: $conv->id,
            expectedDebounceToken: $conv->debounce_token,
        );
        $this->assertSame('skipped', $result2['status']);
        $this->assertSame('human_takeover', $result2['reason']);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng `ConversationAiOrchestrator` tiêm Writing/Visual Style, lưu nháp, gửi `ai_auto` và hạ về nháp khi quá 24h.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_orchestrator_uses_settings_styles_and_handles_draft_auto_and_window_guard(): void
    {
        $admin = $this->adminUser();
        Sanctum::actingAs($admin, ['*']);

        $writing = $this->makeUsableWritingProfile('Giọng Malibu Standard');
        $visual = $this->makeUsableVisualStyle('Mockup Studio Sáng');

        $settings = app(OmniInboxSettings::class);
        $settings->default_writing_profile_id = $writing->id;
        $settings->default_visual_style_id = $visual->id;
        $settings->global_sales_instructions = 'Luôn hỏi kích thước + số lượng.';
        $settings->save();

        $channel = InboxChannel::query()->create([
            'code'                => 'fb-orch-test',
            'platform'            => InboxPlatform::FacebookMessenger->value,
            'external_channel_id' => 'PAGE_ORCH',
            'name'                => 'Malibu Print FB',
            'default_ai_mode'     => ConversationAiMode::AiDraft->value,
            'created_by'          => $admin->id,
        ]);
        app(ChannelTokenService::class)->writeCredentials($channel, [
            'page_access_token' => 'PAGE_TOK_123',
        ]);

        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_TAN',
            'display_name'     => 'Huỳnh Tân',
        ]);
        $conv = InboxConversation::query()->create([
            'inbox_channel_id'         => $channel->id,
            'inbox_contact_id'         => $contact->id,
            'ai_mode'                  => ConversationAiMode::AiDraft->value,
            'last_customer_message_at' => now()->subMinutes(5),
        ]);
        InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'content'         => 'In sticker giá sao bạn?',
            'sent_at'         => now()->subMinutes(5),
        ]);

        $capturedPrompts = [];
        $fakeRunner = $this->mock(AgentStudioRunner::class);
        $fakeRunner->shouldReceive('runSync')
            ->times(3)
            ->andReturnUsing(function (AgentRunInputDto $input) use (&$capturedPrompts): AgentRunResultDto {
                $capturedPrompts[] = $input->prompt;

                return new AgentRunResultDto(
                    executionId: 'exec-' . count($capturedPrompts),
                    agentId: 1,
                    agentCode: (string) $input->agentCodeOrId,
                    conversationId: null,
                    text: 'Chào bạn, bên mình nhận in sticker theo kích thước bạn cần ạ!',
                    aiRunId: 'run-' . count($capturedPrompts),
                );
            });

        /** @var ConversationAiOrchestrator $orchestrator */
        $orchestrator = app(ConversationAiOrchestrator::class);

        // 1. AiDraft mode -> saves draft + injects compiled WritingStyle & VisualStyle & global instructions
        $resDraft = $orchestrator->handleConversation($conv->id);
        $this->assertSame('draft_saved', $resDraft['status']);
        $this->assertStringContainsString('Giọng Malibu Standard', $capturedPrompts[0]);
        $this->assertStringContainsString('Mockup Studio Sáng', $capturedPrompts[0]);
        $this->assertStringContainsString('Luôn hỏi kích thước + số lượng', $capturedPrompts[0]);
        $this->assertSame('Chào bạn, bên mình nhận in sticker theo kích thước bạn cần ạ!', $conv->fresh()->pending_ai_draft_text);

        // 2. AiAuto mode inside 24h -> creates ai_auto outbound message & dispatches SendOutboundMessageJob
        Http::fake([
            'https://graph.facebook.com/v21.0/me/messages*' => Http::response([
                'recipient_id' => 'PSID_TAN',
                'message_id'   => 'm_auto_001',
            ], 200),
        ]);

        $conv->forceFill(['ai_mode' => ConversationAiMode::AiAuto->value])->save();
        $resAuto = $orchestrator->handleConversation($conv->id);
        $this->assertSame('auto_sent', $resAuto['status']);
        $this->assertDatabaseHas('inbox_messages', [
            'id'                  => $resAuto['message_id'],
            'sender_type'         => MessageSenderType::AiAuto->value,
            'delivery_status'     => MessageDeliveryStatus::Sent->value,
            'external_message_id' => 'm_auto_001',
        ]);

        // 3. AiAuto mode outside 24h -> downgrades safely to draft_saved
        $conv->forceFill(['last_customer_message_at' => now()->subHours(30)])->save();
        $resExpired = $orchestrator->handleConversation($conv->id);
        $this->assertSame('draft_saved', $resExpired['status']);
        $this->assertTrue((bool) ($resExpired['draft_meta']['outside_reply_window'] ?? false));
    }

    /**
     * CHỨC NĂNG: Kiểm chứng các API `/ai-draft/generate`, `/ai-draft/approve` (kèm chỉnh sửa) và `DELETE /ai-draft`.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_ai_assist_endpoints_generate_approve_with_edit_and_discard(): void
    {
        Queue::fake();
        $admin = $this->adminUser();
        Sanctum::actingAs($admin, ['*']);

        $channel = InboxChannel::query()->create([
            'code'     => 'fb-assist-test',
            'platform' => InboxPlatform::FacebookMessenger->value,
            'name'     => 'FB Assist',
        ]);
        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_ASSIST',
            'display_name'     => 'Khách Test Assist',
        ]);
        $conv = InboxConversation::query()->create([
            'inbox_channel_id'         => $channel->id,
            'inbox_contact_id'         => $contact->id,
            'last_customer_message_at' => now(),
        ]);

        $fakeRunner = $this->mock(AgentStudioRunner::class);
        $fakeRunner->shouldReceive('runSync')
            ->once()
            ->andReturn(new AgentRunResultDto(
                executionId: 'exec-assist-1',
                agentId: 1,
                agentCode: SalesConsultantPreset::CODE,
                conversationId: null,
                text: 'Nháp AI ban đầu',
                aiRunId: 'run-assist-1',
            ));

        // Generate draft
        $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/ai-draft/generate")
            ->assertOk()
            ->assertJsonPath('data.conversation.pending_ai_draft_text', 'Nháp AI ban đầu');

        // Approve with edits -> records was_ai_edited = true & clears draft
        $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/ai-draft/approve", [
            'content' => 'Nháp đã được nhân viên chỉnh sửa',
        ])
            ->assertAccepted()
            ->assertJsonPath('data.message.content', 'Nháp đã được nhân viên chỉnh sửa')
            ->assertJsonPath('data.message.was_ai_edited', true)
            ->assertJsonPath('data.message.ai_suggested_content', 'Nháp AI ban đầu')
            ->assertJsonPath('data.conversation.pending_ai_draft_text', null);

        // Discard endpoint
        $conv->forceFill(['pending_ai_draft_text' => 'Nháp cần xóa'])->save();
        $this->deleteJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/ai-draft")
            ->assertOk()
            ->assertJsonPath('data.pending_ai_draft_text', null);
    }

    public function test_orchestrator_prompt_distinguishes_sticker_from_customer_image(): void
    {
        Queue::fake();

        $channel = InboxChannel::query()->create([
            'code'            => 'zalo-sticker-prompt',
            'platform'        => InboxPlatform::ZaloOa->value,
            'name'            => 'Zalo Sticker Test',
            'default_ai_mode' => ConversationAiMode::AiDraft->value,
        ]);
        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloOa->value,
            'external_user_id' => 'ZALO_STK_01',
            'display_name'     => 'Khách Sticker',
        ]);
        $conv = InboxConversation::query()->create([
            'inbox_channel_id'         => $channel->id,
            'inbox_contact_id'         => $contact->id,
            'ai_mode'                  => ConversationAiMode::AiDraft->value,
            'last_customer_message_at' => now()->subMinute(),
        ]);

        InboxMessage::query()->create([
            'conversation_id'  => $conv->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Sticker->value,
            'content'          => null,
            'attachments_json' => [[
                'type'       => 'sticker',
                'url'        => 'https://zalo-api.zadn.vn/api/emoticon/oasticker?eid=123',
                'sticker_id' => 'stk_01',
            ]],
            'sent_at'          => now()->subMinutes(2),
        ]);

        InboxMessage::query()->create([
            'conversation_id'  => $conv->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Image->value,
            'content'          => 'Mẫu mình muốn in đây',
            'attachments_json' => [[
                'type' => 'image',
                'url'  => 'https://example.com/customer-sample.jpg',
            ]],
            'sent_at'          => now()->subMinute(),
        ]);

        $capturedPrompt = '';
        $fakeRunner = $this->mock(AgentStudioRunner::class);
        $fakeRunner->shouldReceive('runSync')
            ->once()
            ->andReturnUsing(function (AgentRunInputDto $input) use (&$capturedPrompt): AgentRunResultDto {
                $capturedPrompt = $input->prompt;

                return new AgentRunResultDto(
                    executionId: 'exec-stk-1',
                    agentId: 1,
                    agentCode: (string) $input->agentCodeOrId,
                    conversationId: null,
                    text: 'Dạ mình đã xem mẫu bạn gửi ạ.',
                    aiRunId: 'run-stk-1',
                );
            });

        $res = app(ConversationAiOrchestrator::class)->handleConversation($conv->id);
        $this->assertSame('draft_saved', $res['status']);
        $this->assertStringContainsString('[Khách gửi Sticker biểu cảm — KHÔNG phải ảnh mẫu sản phẩm]', $capturedPrompt);
        $this->assertStringContainsString('Mẫu mình muốn in đây [Khách gửi 1 hình ảnh]', $capturedPrompt);
    }

    public function test_orchestrator_extracts_generated_image_attachment_when_tool_json_exceeds_500_chars(): void
    {
        Queue::fake();

        $channel = InboxChannel::query()->create([
            'code'            => 'fb-img-trace-test',
            'platform'        => InboxPlatform::FacebookMessenger->value,
            'name'            => 'FB Image Trace',
            'default_ai_mode' => ConversationAiMode::AiDraft->value,
        ]);
        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_IMG_TRACE',
            'display_name'     => 'Khách Mockup',
        ]);
        $conv = InboxConversation::query()->create([
            'inbox_channel_id'         => $channel->id,
            'inbox_contact_id'         => $contact->id,
            'ai_mode'                  => ConversationAiMode::AiDraft->value,
            'last_customer_message_at' => now()->subMinute(),
        ]);

        $collector = new ToolTraceCollector();
        $longToolJson = (string) json_encode([
            'ok'             => true,
            'media_asset_id' => 999999,
            'title'          => 'Mẫu logo sam coffee',
            'url'            => 'https://malibuprint.cloud/media/999999/mau-logo-sam-coffee.png',
            'mime'           => 'image/png',
            'final_prompt'   => str_repeat('minimalist flat cafe logo design on cream background ', 15),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $collector->recordSuccess('media.generate_image', 'media_generate_image', 'media', ['prompt' => 'logo'], $longToolJson, 1200);

        $fakeRunner = $this->mock(AgentStudioRunner::class);
        $fakeRunner->shouldReceive('runSync')
            ->once()
            ->andReturn(new AgentRunResultDto(
                executionId: 'exec-img-trace-1',
                agentId: 1,
                agentCode: SalesConsultantPreset::CODE,
                conversationId: null,
                text: 'Mình gửi bạn mẫu logo sam coffee nha.',
                aiRunId: 'run-img-trace-1',
                toolTraces: $collector->all(),
            ));

        $res = app(ConversationAiOrchestrator::class)->handleConversation($conv->id);
        $this->assertSame('draft_saved', $res['status']);
        $attachments = $res['draft_meta']['attachments'] ?? [];
        $this->assertCount(1, $attachments);
        $this->assertSame('image', $attachments[0]['type']);
        $this->assertSame('https://malibuprint.cloud/media/999999/mau-logo-sam-coffee.png', $attachments[0]['url']);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng `UpdateContactInfoTool` cập nhật SĐT, địa chỉ, ghi chú vào `inbox_contacts`
     * và không ghi đè dữ liệu cũ bằng chuỗi rỗng hay trùng lặp ghi chú.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_update_contact_info_tool_updates_inbox_contact_safely_and_broadcasts(): void
    {
        Event::fake([ConversationUpdated::class]);

        $channel = InboxChannel::query()->create([
            'code'     => 'fb-update-contact-test',
            'platform' => InboxPlatform::FacebookMessenger->value,
            'name'     => 'FB Update Contact',
        ]);

        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_CONTACT_1',
            'display_name'     => 'Anh Nam',
            'notes'            => 'Quan tâm hộp giấy',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
        ]);

        $ctx = new \Modules\AiAgentStudio\DTOs\AgentExecutionContext(
            variables: ['inbox_conversation_id' => $conversation->id],
        );

        $res = json_decode(app(UpdateContactInfoTool::class)->execute([
            'phone'   => '0909 111 222',
            'address' => "123 Lê Lợi,\n Q.1, TP.HCM",
            'email'   => '',
            'notes'   => 'Giao giờ hành chính',
        ], $ctx), true);

        $this->assertTrue($res['ok']);
        $this->assertSame(['phone', 'address', 'notes'], $res['updated_fields']);

        $freshContact = $contact->fresh();
        $this->assertSame('0909111222', $freshContact->phone);
        $this->assertSame('0909111222', $freshContact->phone_normalized);
        $this->assertSame('123 Lê Lợi, Q.1, TP.HCM', $freshContact->address);
        $this->assertSame('Anh Nam', $freshContact->display_name);
        $this->assertNull($freshContact->email);
        $this->assertSame("Quan tâm hộp giấy\nGiao giờ hành chính", $freshContact->notes);

        Event::assertDispatched(ConversationUpdated::class, static fn (ConversationUpdated $event): bool => $event->conversation->id === $conversation->id && $event->reason === 'ai_updated_contact');

        // Gọi lại với field rỗng / invalid / ghi chú trùng -> không làm mất dữ liệu đang có
        $noopRes = json_decode(app(UpdateContactInfoTool::class)->execute([
            'phone'   => '   ',
            'address' => '',
            'email'   => 'not-an-email',
            'notes'   => 'Giao giờ hành chính',
        ], $ctx), true);

        $this->assertTrue($noopRes['ok']);
        $this->assertSame([], $noopRes['updated_fields']);
        $this->assertSame('0909111222', $contact->fresh()->phone);
        $this->assertSame('123 Lê Lợi, Q.1, TP.HCM', $contact->fresh()->address);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng prompt orchestrator hiển thị Địa chỉ khách hàng, nhắc gọi `omni_inbox.update_contact_info`
     * và tự bổ sung tool này vào `ai_agents` đã tồn tại từ trước trong DB.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_orchestrator_prompt_includes_address_and_syncs_update_contact_tool_onto_existing_agent(): void
    {
        Queue::fake();

        AiAgent::query()->create([
            'code'               => SalesConsultantPreset::CODE,
            'name'               => 'Legacy Sales Consultant',
            'module_scope'       => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt'      => 'Prompt cũ',
            'enabled_tools_json' => [GetConversationContextTool::KEY],
            'is_system'          => true,
            'is_active'          => true,
        ]);

        $channel = InboxChannel::query()->create([
            'code'            => 'fb-orchestrator-contact-test',
            'platform'        => InboxPlatform::FacebookMessenger->value,
            'name'            => 'FB Orchestrator Contact',
            'default_ai_mode' => ConversationAiMode::AiDraft->value,
        ]);

        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_ORCH_CONTACT',
            'display_name'     => 'Chị Lan',
            'address'          => '45 Nguyễn Huệ, Huế',
        ]);

        $conv = InboxConversation::query()->create([
            'inbox_channel_id'         => $channel->id,
            'inbox_contact_id'         => $contact->id,
            'ai_mode'                  => ConversationAiMode::AiDraft->value,
            'last_customer_message_at' => now()->subMinute(),
        ]);

        InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'content'         => 'Số chị 0912345678, em gửi về 45 Nguyễn Huệ, Huế nhé.',
            'sent_at'         => now()->subMinute(),
        ]);

        $capturedPrompt = '';
        $fakeRunner = $this->mock(AgentStudioRunner::class);
        $fakeRunner->shouldReceive('runSync')
            ->once()
            ->andReturnUsing(function (AgentRunInputDto $input) use (&$capturedPrompt): AgentRunResultDto {
                $capturedPrompt = (string) $input->prompt;

                return new AgentRunResultDto(
                    executionId: 'exec-contact-1',
                    agentId: 1,
                    agentCode: (string) $input->agentCodeOrId,
                    conversationId: null,
                    text: 'Dạ em đã ghi nhận SĐT và địa chỉ của chị Lan rồi ạ.',
                    aiRunId: 'run-contact-1',
                );
            });

        $res = app(ConversationAiOrchestrator::class)->handleConversation($conv->id);

        $this->assertSame('draft_saved', $res['status']);
        $this->assertStringContainsString('- Địa chỉ: 45 Nguyễn Huệ, Huế', $capturedPrompt);
        $this->assertStringContainsString('omni_inbox.update_contact_info', $capturedPrompt);

        $syncedAgent = AiAgent::query()->where('code', SalesConsultantPreset::CODE)->firstOrFail();
        $this->assertContains(UpdateContactInfoTool::KEY, $syncedAgent->enabled_tools_json);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng API `GET /api/v1/admin/omni-inbox/conversations?channel_id=...`
     * lọc đúng hội thoại theo kênh và tính `stats` (`unread_total`, `attention_total`) theo phạm vi kênh đó.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_conversations_index_filters_by_channel_id_and_scopes_stats(): void
    {
        $admin = $this->adminUser();
        Sanctum::actingAs($admin);

        $fbChannel = InboxChannel::query()->create([
            'code'     => 'fb-filter-test',
            'platform' => InboxPlatform::FacebookMessenger->value,
            'name'     => 'Fanpage Filter A',
        ]);
        $zaloChannel = InboxChannel::query()->create([
            'code'     => 'zalo-filter-test',
            'platform' => InboxPlatform::ZaloOa->value,
            'name'     => 'Zalo OA Filter B',
        ]);

        $fbContact = $fbChannel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_FILTER_A',
            'display_name'     => 'Khách FB A',
        ]);
        $zaloContact = $zaloChannel->contacts()->create([
            'platform'         => InboxPlatform::ZaloOa->value,
            'external_user_id' => 'ZALO_FILTER_B',
            'display_name'     => 'Khách Zalo B',
        ]);

        $fbConv = InboxConversation::query()->create([
            'inbox_channel_id'      => $fbChannel->id,
            'inbox_contact_id'      => $fbContact->id,
            'unread_count'          => 3,
            'needs_human_attention' => true,
            'last_message_at'       => now(),
        ]);
        InboxConversation::query()->create([
            'inbox_channel_id'      => $zaloChannel->id,
            'inbox_contact_id'      => $zaloContact->id,
            'unread_count'          => 5,
            'needs_human_attention' => false,
            'last_message_at'       => now()->subMinute(),
        ]);

        // Không lọc kênh -> trả đủ 2 hội thoại và tổng stats toàn hệ thống
        $allRes = $this->getJson('/api/v1/admin/omni-inbox/conversations');
        $allRes->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.stats.unread_total', 8)
            ->assertJsonPath('data.stats.attention_total', 1);

        // Lọc theo kênh Facebook -> chỉ trả 1 hội thoại và stats đúng phạm vi kênh Facebook
        $fbRes = $this->getJson("/api/v1/admin/omni-inbox/conversations?channel_id={$fbChannel->id}");
        $fbRes->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $fbConv->id)
            ->assertJsonPath('data.stats.unread_total', 3)
            ->assertJsonPath('data.stats.attention_total', 1);

        // Lọc theo kênh Zalo -> chỉ trả 1 hội thoại và stats đúng phạm vi kênh Zalo
        $zaloRes = $this->getJson("/api/v1/admin/omni-inbox/conversations?channel_id={$zaloChannel->id}");
        $zaloRes->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.stats.unread_total', 5)
            ->assertJsonPath('data.stats.attention_total', 0);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng `ContactPhoneNormalizerService` chuẩn hóa các biến thể SĐT Việt Nam về dạng `0909111222`.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_phone_normalizer_formats_vietnamese_numbers_to_standard_digits(): void
    {
        $this->assertSame('0909111222', ContactPhoneNormalizerService::normalize('0909 111 222'));
        $this->assertSame('0909111222', ContactPhoneNormalizerService::normalize('0909.111.222'));
        $this->assertSame('0909111222', ContactPhoneNormalizerService::normalize('+84 909-111-222'));
        $this->assertSame('0909111222', ContactPhoneNormalizerService::normalize('+840909111222'));
        $this->assertSame('0909111222', ContactPhoneNormalizerService::normalize('0084909111222'));
        $this->assertSame('0909111222', ContactPhoneNormalizerService::normalize('84909111222'));
        $this->assertSame('02838234567', ContactPhoneNormalizerService::normalize('+84 28 3823 4567'));
        $this->assertNull(ContactPhoneNormalizerService::normalize('   '));
        $this->assertNull(ContactPhoneNormalizerService::normalize('12345'));
        $this->assertNull(ContactPhoneNormalizerService::normalize('chưa có'));
    }

    /**
     * CHỨC NĂNG: Kiểm chứng gộp hội thoại đa nền tảng theo `phone_normalized`, không gộp khách thiếu SĐT,
     * giữ `linked_threads` khi lọc theo kênh / xem chi tiết và hỗ trợ tìm kiếm theo nhiều định dạng SĐT.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_conversations_group_by_normalized_phone_and_keep_blank_phones_separate(): void
    {
        $admin = $this->adminUser();
        Sanctum::actingAs($admin);

        $fbChannel = InboxChannel::query()->create([
            'code'     => 'fb-group-test',
            'platform' => InboxPlatform::FacebookMessenger->value,
            'name'     => 'Fanpage Malibu',
        ]);
        $zaloChannel = InboxChannel::query()->create([
            'code'     => 'zalo-group-test',
            'platform' => InboxPlatform::ZaloOa->value,
            'name'     => 'Zalo OA Malibu',
        ]);

        // Khách A nhắn cả FB và Zalo với 2 định dạng SĐT khác nhau -> chuẩn hóa cùng 0909111222
        $contactFbA = $fbChannel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_GROUP_A',
            'display_name'     => 'Chị Lan FB',
            'phone'            => '0909 111 222',
        ]);
        $contactZaloA = $zaloChannel->contacts()->create([
            'platform'         => InboxPlatform::ZaloOa->value,
            'external_user_id' => 'ZALO_GROUP_A',
            'display_name'     => 'Chị Lan Zalo',
            'phone'            => '+84 909.111.222',
        ]);

        // 2 khách chưa có SĐT -> tuyệt đối không gộp với nhau
        $contactNoPhone1 = $fbChannel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_NOPHONE_1',
            'display_name'     => 'Khách Lạ 1',
            'phone'            => null,
        ]);
        $contactNoPhone2 = $zaloChannel->contacts()->create([
            'platform'         => InboxPlatform::ZaloOa->value,
            'external_user_id' => 'ZALO_NOPHONE_2',
            'display_name'     => 'Khách Lạ 2',
            'phone'            => '',
        ]);

        $this->assertSame('0909111222', $contactFbA->phone);
        $this->assertSame('0909111222', $contactFbA->phone_normalized);
        $this->assertSame('0909111222', $contactZaloA->phone);
        $this->assertSame('0909111222', $contactZaloA->phone_normalized);
        $this->assertNull($contactNoPhone1->phone_normalized);
        $this->assertNull($contactNoPhone2->phone_normalized);

        $convFbA = InboxConversation::query()->create([
            'inbox_channel_id'      => $fbChannel->id,
            'inbox_contact_id'      => $contactFbA->id,
            'unread_count'          => 2,
            'needs_human_attention' => true,
            'last_message_preview'  => 'Tin nhắn bên Facebook',
            'last_message_at'       => now()->subMinutes(2),
        ]);
        $convZaloA = InboxConversation::query()->create([
            'inbox_channel_id'      => $zaloChannel->id,
            'inbox_contact_id'      => $contactZaloA->id,
            'unread_count'          => 3,
            'needs_human_attention' => false,
            'last_message_preview'  => 'Tin nhắn mới hơn bên Zalo',
            'last_message_at'       => now(),
        ]);
        InboxConversation::query()->create([
            'inbox_channel_id' => $fbChannel->id,
            'inbox_contact_id' => $contactNoPhone1->id,
            'unread_count'     => 1,
            'last_message_at'  => now()->subMinutes(5),
        ]);
        InboxConversation::query()->create([
            'inbox_channel_id' => $zaloChannel->id,
            'inbox_contact_id' => $contactNoPhone2->id,
            'unread_count'     => 1,
            'last_message_at'  => now()->subMinutes(6),
        ]);

        // 1. Tất cả kênh: 4 hội thoại gốc -> gộp thành 3 nhóm (Khách A = 1, 2 khách rỗng SĐT = 2)
        $listRes = $this->getJson('/api/v1/admin/omni-inbox/conversations');
        $listRes->assertOk()
            ->assertJsonPath('data.meta.total', 3)
            ->assertJsonCount(3, 'data.items')
            ->assertJsonPath('data.items.0.id', $convZaloA->id)
            ->assertJsonPath('data.items.0.merged_group_key', 'phone:0909111222')
            ->assertJsonPath('data.items.0.merged_unread_count', 5)
            ->assertJsonPath('data.items.0.merged_needs_human_attention', true)
            ->assertJsonCount(2, 'data.items.0.linked_threads')
            ->assertJsonPath('data.items.0.linked_threads.0.id', $convZaloA->id)
            ->assertJsonPath('data.items.0.linked_threads.1.id', $convFbA->id)
            ->assertJsonCount(1, 'data.items.1.linked_threads')
            ->assertJsonCount(1, 'data.items.2.linked_threads');

        // 2. Lọc riêng kênh Facebook: đại diện là convFbA nhưng linked_threads vẫn giữ đủ 2 kênh
        $fbOnlyRes = $this->getJson("/api/v1/admin/omni-inbox/conversations?channel_id={$fbChannel->id}");
        $fbOnlyRes->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.id', $convFbA->id)
            ->assertJsonCount(2, 'data.items.0.linked_threads');

        // 3. Xem chi tiết convFbA: trả kèm linked_threads đủ cả 2 nền tảng & phone_normalized
        $showRes = $this->getJson("/api/v1/admin/omni-inbox/conversations/{$convFbA->id}");
        $showRes->assertOk()
            ->assertJsonPath('data.contact.phone', '0909111222')
            ->assertJsonPath('data.contact.phone_normalized', '0909111222')
            ->assertJsonCount(2, 'data.linked_threads');

        // 4. Tìm kiếm bằng biến thể SĐT có dấu cách/+84 vẫn khớp
        $searchRes = $this->getJson('/api/v1/admin/omni-inbox/conversations?search=' . urlencode('+84 909 111 222'));
        $searchRes->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.merged_group_key', 'phone:0909111222');
    }

    /**
     * CHỨC NĂNG: Kiểm chứng khi nhân viên cập nhật SĐT qua `PATCH /conversations/{id}`,
     * SĐT tự chuẩn hóa về `0988777666`, tự gộp `linked_threads` với kênh khác cùng SĐT
     * và gói tin real-time `InboxRealtimeBroadcast` chứa đầy đủ metadata nhóm gộp.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_staff_phone_update_normalizes_and_merges_linked_threads_with_realtime_payload(): void
    {
        Event::fake([InboxRealtimeBroadcast::class]);

        $admin = $this->adminUser();
        Sanctum::actingAs($admin);

        $fbChannel = InboxChannel::query()->create([
            'code'     => 'fb-merge-patch-test',
            'platform' => InboxPlatform::FacebookMessenger->value,
            'name'     => 'Fanpage Merge Patch',
        ]);
        $zaloChannel = InboxChannel::query()->create([
            'code'     => 'zalo-merge-patch-test',
            'platform' => InboxPlatform::ZaloOa->value,
            'name'     => 'Zalo OA Merge Patch',
        ]);

        // Kênh Zalo đã có SĐT 0988 777 666 -> chuẩn hóa 0988777666
        $zaloContact = $zaloChannel->contacts()->create([
            'platform'         => InboxPlatform::ZaloOa->value,
            'external_user_id' => 'ZALO_PATCH_1',
            'display_name'     => 'Anh Hùng Zalo',
            'phone'            => '0988 777 666',
        ]);
        $zaloConv = InboxConversation::query()->create([
            'inbox_channel_id' => $zaloChannel->id,
            'inbox_contact_id' => $zaloContact->id,
            'unread_count'     => 2,
            'last_message_at'  => now()->subMinute(),
        ]);

        // Kênh Facebook ban đầu chưa có SĐT
        $fbContact = $fbChannel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'FB_PATCH_1',
            'display_name'     => 'Anh Hùng FB',
            'phone'            => null,
        ]);
        $fbConv = InboxConversation::query()->create([
            'inbox_channel_id' => $fbChannel->id,
            'inbox_contact_id' => $fbContact->id,
            'unread_count'     => 1,
            'last_message_at'  => now(),
        ]);

        // Nhân viên cập nhật SĐT cho kênh Facebook với định dạng +84 -> tự chuẩn hóa & gộp cùng Zalo
        $patchRes = $this->patchJson("/api/v1/admin/omni-inbox/conversations/{$fbConv->id}", [
            'contact' => [
                'phone' => '+84 988.777.666',
            ],
        ]);

        $patchRes->assertOk()
            ->assertJsonPath('data.contact.phone', '0988777666')
            ->assertJsonPath('data.contact.phone_normalized', '0988777666')
            ->assertJsonPath('data.merged_group_key', 'phone:0988777666')
            ->assertJsonPath('data.merged_unread_count', 3)
            ->assertJsonCount(2, 'data.linked_threads');

        Event::assertDispatched(InboxRealtimeBroadcast::class, function (InboxRealtimeBroadcast $event) use ($fbConv, $zaloConv): bool {
            $convPayload = $event->payload['conversation'] ?? [];
            $threadIds = array_column($convPayload['linked_threads'] ?? [], 'id');

            return $event->eventName === 'inbox.conversation.updated'
                && ($convPayload['merged_group_key'] ?? null) === 'phone:0988777666'
                && in_array($fbConv->id, $threadIds, true)
                && in_array($zaloConv->id, $threadIds, true);
        });
    }

    /**
     * CHỨC NĂNG: Kiểm chứng AI bật `typing_on` sang Messenger trước khi phản hồi tự động và bỏ qua lỗi `typing_on` an toàn.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_facebook_orchestrator_sends_typing_on_before_auto_reply_and_ignores_typing_failures(): void
    {
        $admin = $this->adminUser();

        $channel = InboxChannel::query()->create([
            'code'                => 'fb-typing-test',
            'platform'            => InboxPlatform::FacebookMessenger->value,
            'external_channel_id' => 'PAGE_TYPING',
            'name'                => 'FB Typing Channel',
            'default_ai_mode'     => ConversationAiMode::AiDraft->value,
            'created_by'          => $admin->id,
        ]);
        app(ChannelTokenService::class)->writeCredentials($channel, [
            'page_access_token' => 'PAGE_TOK_TYPING',
        ]);

        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_TYPE',
            'display_name'     => 'Khách Typing Test',
        ]);
        $conv = InboxConversation::query()->create([
            'inbox_channel_id'         => $channel->id,
            'inbox_contact_id'         => $contact->id,
            'ai_mode'                  => ConversationAiMode::AiDraft->value,
            'last_customer_message_at' => now()->subMinutes(3),
        ]);
        InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'content'         => 'Báo giá in namecard giúp mình nhé',
            'sent_at'         => now()->subMinutes(3),
        ]);

        $fakeRunner = $this->mock(AgentStudioRunner::class);
        $fakeRunner->shouldReceive('runSync')
            ->times(3)
            ->andReturn(new AgentRunResultDto(
                executionId: 'exec-typing',
                agentId: 1,
                agentCode: 'sales_consultant',
                conversationId: null,
                text: 'Dạ namecard 300gsm cán mờ 5 hộp giá 180k ạ!',
                aiRunId: 'run-typing',
            ));

        Http::fake([
            'https://graph.facebook.com/v21.0/me/messages*' => Http::sequence()
                ->push(['error' => ['message' => 'Temp typing error']], 500)
                ->push(['recipient_id' => 'PSID_TYPE', 'message_id' => 'm_typing_ok_1'], 200),
        ]);

        /** @var ConversationAiOrchestrator $orchestrator */
        $orchestrator = app(ConversationAiOrchestrator::class);

        // 1. Chế độ ai_draft -> không gửi typing_on ra máy khách.
        $orchestrator->handleConversation($conv->id);
        Http::assertNothingSent();

        // 2. Chế độ ai_auto trong 24h -> gọi typing_on trước rồi mới gửi tin nhắn (kể cả typing_on trả 500 vẫn không gãy luồng gửi).
        $conv->forceFill(['ai_mode' => ConversationAiMode::AiAuto->value])->save();
        $resAuto = $orchestrator->handleConversation($conv->id);

        $this->assertSame('auto_sent', $resAuto['status']);
        $this->assertDatabaseHas('inbox_messages', [
            'id'                  => $resAuto['message_id'],
            'delivery_status'     => MessageDeliveryStatus::Sent->value,
            'external_message_id' => 'm_typing_ok_1',
        ]);

        $sentPayloads = [];
        Http::assertSent(function (\Illuminate\Http\Client\Request $req) use (&$sentPayloads): bool {
            $sentPayloads[] = $req->data();

            return str_contains($req->url(), '/me/messages');
        });

        $this->assertCount(2, $sentPayloads);
        $this->assertSame('PSID_TYPE', $sentPayloads[0]['recipient']['id'] ?? null);
        $this->assertSame('typing_on', $sentPayloads[0]['sender_action'] ?? null);
        $this->assertSame('Dạ namecard 300gsm cán mờ 5 hộp giá 180k ạ!', $sentPayloads[1]['message']['text'] ?? null);

        // 3. Quá 24h -> không gửi thêm typing_on (tổng số request vẫn giữ nguyên 2).
        $conv->forceFill(['last_customer_message_at' => now()->subHours(30)])->save();
        $resExpired = $orchestrator->handleConversation($conv->id);
        $this->assertSame('draft_saved', $resExpired['status']);
        Http::assertSentCount(2);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng lưu & tiêm `first_reply_greeting` (chỉ lượt đầu) và `special_case_scenarios` từ Settings.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_omni_inbox_settings_first_greeting_and_special_scenarios_inject_into_prompt_on_first_turn_only(): void
    {
        $admin = $this->adminUser();
        Sanctum::actingAs($admin, ['*']);

        $getRes = $this->getJson('/api/v1/admin/settings/omni_inbox')->assertOk();
        $version = (int) $getRes->json('data.version');

        $this->putJson('/api/v1/admin/settings/omni_inbox', [
            'expected_version' => $version,
            'values'           => [
                'first_reply_greeting'   => 'Xin chào bạn, mình là trợ lý tư vấn của {channel_name}, mình có thể giúp gì cho bạn?',
                'special_case_scenarios' => [
                    [
                        'title'     => 'Khách cần in gấp',
                        'condition' => 'Khi khách hỏi lấy hàng trong ngày',
                        'guidance'  => 'Báo hỗ trợ in nhanh và xin kích thước + số lượng.',
                        'is_active' => true,
                    ],
                    [
                        'title'     => 'Tình huống đã tắt',
                        'condition' => 'Không bao giờ dùng',
                        'guidance'  => 'Nội dung bị tắt không được đưa vào prompt.',
                        'is_active' => false,
                    ],
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.values.first_reply_greeting', 'Xin chào bạn, mình là trợ lý tư vấn của {channel_name}, mình có thể giúp gì cho bạn?')
            ->assertJsonCount(2, 'data.values.special_case_scenarios');

        $channel = InboxChannel::query()->create([
            'code'     => 'fb-greeting-test',
            'platform' => InboxPlatform::FacebookMessenger->value,
            'name'     => 'Malibu In Ấn',
        ]);
        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_GREET',
            'display_name'     => 'Khách Mới',
        ]);
        $conv = InboxConversation::query()->create([
            'inbox_channel_id'         => $channel->id,
            'inbox_contact_id'         => $contact->id,
            'ai_mode'                  => ConversationAiMode::AiDraft->value,
            'last_customer_message_at' => now(),
        ]);
        InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'content'         => 'Chào shop, bên mình in túi giấy lấy gấp trong ngày được không?',
            'sent_at'         => now()->subMinutes(2),
        ]);

        $capturedPrompts = [];
        $fakeRunner = $this->mock(AgentStudioRunner::class);
        $fakeRunner->shouldReceive('runSync')
            ->twice()
            ->andReturnUsing(function (AgentRunInputDto $input) use (&$capturedPrompts): AgentRunResultDto {
                $capturedPrompts[] = $input->prompt;

                return new AgentRunResultDto(
                    executionId: 'exec-greet-' . count($capturedPrompts),
                    agentId: 1,
                    agentCode: (string) $input->agentCodeOrId,
                    conversationId: null,
                    text: 'Dạ bên mình có hỗ trợ in nhanh ạ!',
                    aiRunId: 'run-greet-' . count($capturedPrompts),
                );
            });

        /** @var ConversationAiOrchestrator $orchestrator */
        $orchestrator = app(ConversationAiOrchestrator::class);

        // Lượt 1 (chưa có tin outbound): prompt chứa lời chào thay {channel_name} và kịch bản đang bật.
        $orchestrator->handleConversation($conv->id);
        $this->assertStringContainsString('Xin chào bạn, mình là trợ lý tư vấn của Malibu In Ấn, mình có thể giúp gì cho bạn?', $capturedPrompts[0]);
        $this->assertStringContainsString('lượt phản hồi ĐẦU TIÊN', $capturedPrompts[0]);
        $this->assertStringContainsString('Khách cần in gấp', $capturedPrompts[0]);
        $this->assertStringNotContainsString('Tình huống đã tắt', $capturedPrompts[0]);

        // Sau khi shop đã có 1 tin outbound, lượt 2 không tiêm lại câu chào mở đầu nữa.
        InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Outbound->value,
            'sender_type'     => MessageSenderType::Staff->value,
            'content'         => 'Dạ chào bạn, bên mình có hỗ trợ in nhanh ạ.',
            'sent_at'         => now()->subMinute(),
        ]);
        InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'content'         => 'Cho mình xin bảng giá nhé',
            'sent_at'         => now(),
        ]);

        $orchestrator->handleConversation($conv->id);
        $this->assertStringNotContainsString('Xin chào bạn, mình là trợ lý tư vấn của Malibu In Ấn', $capturedPrompts[1]);
        $this->assertStringContainsString('không lặp lại lời chào giới thiệu bản thân', $capturedPrompts[1]);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng nền tảng M2 Bước 1 gồm enum `InboxPlatform::ZaloPersonal`,
     * `ChannelAuthType::QrSession`, cấu hình `omniinbox.zca_bridge` và cột `thread_type`
     * trên `inbox_conversations` + `InboxConversationResource`.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_zalo_personal_enums_bridge_config_and_conversation_thread_type(): void
    {
        $this->assertSame('zalo_personal', InboxPlatform::ZaloPersonal->value);
        $this->assertSame('Zalo Cá nhân', InboxPlatform::ZaloPersonal->label());
        $this->assertContains('zalo_personal', InboxPlatform::values());

        $this->assertSame('qr_session', ChannelAuthType::QrSession->value);
        $this->assertSame('Quét mã QR (Zalo Cá nhân)', ChannelAuthType::QrSession->label());
        $this->assertContains('qr_session', ChannelAuthType::values());

        $bridgeConfig = config('omniinbox.zca_bridge');
        $this->assertIsArray($bridgeConfig);
        $this->assertArrayHasKey('url', $bridgeConfig);
        $this->assertArrayHasKey('secret', $bridgeConfig);
        $this->assertArrayHasKey('webhook_hmac_secret', $bridgeConfig);
        $this->assertSame(35, $bridgeConfig['group_grace_seconds']);
        $this->assertSame(20, $bridgeConfig['owner_pause_minutes']);

        $admin = $this->adminUser();
        Sanctum::actingAs($admin);

        $channel = InboxChannel::query()->create([
            'code'      => 'zalo-personal-step1-test',
            'platform'  => InboxPlatform::ZaloPersonal->value,
            'auth_type' => ChannelAuthType::QrSession->value,
            'name'      => 'Trợ lý Zalo Test',
        ]);

        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'g_step1_999',
            'display_name'     => 'Nhóm Đơn Túi Giấy',
        ]);

        $groupConv = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
            'last_message_at'  => now(),
        ]);

        $this->assertSame('group', $groupConv->fresh()->thread_type);

        $showRes = $this->getJson("/api/v1/admin/omni-inbox/conversations/{$groupConv->id}");
        $showRes->assertOk()
            ->assertJsonPath('data.thread_type', 'group')
            ->assertJsonPath('data.linked_threads.0.thread_type', 'group');
    }

    /**
     * CHỨC NĂNG: Kiểm chứng lưu và phân giải cấu hình Model AI riêng của OmniInbox
     * (`chat_ai_model_id`, `analysis_ai_model_id`, `image_ai_model_id`, `ai_timeout_seconds`)
     * truyền đúng `overrideProviderKey`/`overrideModelId` qua `AgentRunInputDto` tới `CoreAi`.
     */
    public function test_omni_inbox_ai_model_settings_override_runner_through_core_ai(): void
    {
        $admin = $this->adminUser();
        Sanctum::actingAs($admin, ['*']);

        $geminiProvider = \Modules\CoreAi\Models\AiProvider::query()->create([
            'key'               => 'gemini-fast',
            'name'              => 'Google Gemini Fast',
            'kind'              => 'official',
            'driver'            => 'gemini',
            'base_url'          => 'https://generativelanguage.googleapis.com',
            'api_key_encrypted' => 'fake-encrypted-key-1',
            'is_active'         => true,
        ]);
        $openaiProvider = \Modules\CoreAi\Models\AiProvider::query()->create([
            'key'               => 'openai-mini',
            'name'              => 'OpenAI Mini',
            'kind'              => 'official',
            'driver'            => 'openai',
            'base_url'          => 'https://api.openai.com/v1',
            'api_key_encrypted' => 'fake-encrypted-key-2',
            'is_active'         => true,
        ]);

        $chatModel = \Modules\CoreAi\Models\AiModel::query()->create([
            'ai_provider_id'    => $geminiProvider->id,
            'remote_model_id'   => 'gemini-2.5-flash',
            'label'             => 'Gemini 2.5 Flash',
            'capabilities_json' => ['text_generation', 'structured_output', 'tool_calling'],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);
        $analysisModel = \Modules\CoreAi\Models\AiModel::query()->create([
            'ai_provider_id'    => $openaiProvider->id,
            'remote_model_id'   => 'gpt-4o-mini',
            'label'             => 'GPT-4o Mini',
            'capabilities_json' => ['text_generation', 'structured_output'],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);
        $imageModel = \Modules\CoreAi\Models\AiModel::query()->create([
            'ai_provider_id'    => $openaiProvider->id,
            'remote_model_id'   => 'gpt-image-1',
            'label'             => 'GPT Image 1',
            'capabilities_json' => ['image_generation'],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);

        $getRes = $this->getJson('/api/v1/admin/settings/omni_inbox')->assertOk();
        $version = (int) $getRes->json('data.version');

        $this->putJson('/api/v1/admin/settings/omni_inbox', [
            'expected_version' => $version,
            'values'           => [
                'chat_ai_model_id'     => $chatModel->id,
                'analysis_ai_model_id' => $analysisModel->id,
                'image_ai_model_id'    => $imageModel->id,
                'ai_timeout_seconds'   => 60,
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.values.chat_ai_model_id', $chatModel->id)
            ->assertJsonPath('data.values.analysis_ai_model_id', $analysisModel->id)
            ->assertJsonPath('data.values.image_ai_model_id', $imageModel->id)
            ->assertJsonPath('data.values.ai_timeout_seconds', 60);

        $channel = InboxChannel::query()->create([
            'code'                => 'fb-model-override',
            'platform'            => InboxPlatform::FacebookMessenger->value,
            'external_channel_id' => 'PAGE_MODEL_OVERRIDE',
            'name'                => 'FB Model Override',
            'default_ai_mode'     => ConversationAiMode::AiDraft->value,
            'created_by'          => $admin->id,
        ]);
        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_MODEL_1',
            'display_name'     => 'Khách Test Model',
        ]);
        $conv = InboxConversation::query()->create([
            'inbox_channel_id'         => $channel->id,
            'inbox_contact_id'         => $contact->id,
            'ai_mode'                  => ConversationAiMode::AiDraft->value,
            'last_customer_message_at' => now()->subMinutes(2),
        ]);
        InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'content'         => 'Cho mình hỏi giá in hộp giấy ạ',
            'sent_at'         => now()->subMinute(),
        ]);

        /** @var list<AgentRunInputDto> $capturedInputs */
        $capturedInputs = [];
        $fakeRunner = $this->mock(AgentStudioRunner::class);
        $fakeRunner->shouldReceive('runSync')
            ->times(3)
            ->withArgs(function (AgentRunInputDto $input) use (&$capturedInputs): bool {
                $capturedInputs[] = $input;

                return true;
            })
            ->andReturn(new AgentRunResultDto(
                executionId: 'exec-model-override',
                agentId: 1,
                agentCode: 'sales_consultant',
                conversationId: null,
                text: (string) json_encode([
                    'reply_text'    => 'Dạ bên mình nhận in hộp giấy theo kích thước bạn cần ạ.',
                    'summary'       => 'Khách hỏi giá in hộp giấy.',
                    'stage_updates' => [
                        'collect_customer_info' => false,
                        'consult_and_close'     => false,
                        'after_sales_care'      => false,
                    ],
                    'next_actions'  => [],
                ], JSON_UNESCAPED_UNICODE),
                aiRunId: 'run-model-override',
            ));

        /** @var ConversationAiOrchestrator $orchestrator */
        $orchestrator = app(ConversationAiOrchestrator::class);

        // 1. Chạy tư vấn chính -> dùng chat_ai_model_id + image_ai_model_id + timeout 60s
        $orchestrator->handleConversation($conv->id, analysisOnly: false);
        $this->assertSame('gemini-fast', $capturedInputs[0]->overrideProviderKey);
        $this->assertSame('gemini-2.5-flash', $capturedInputs[0]->overrideModelId);
        $this->assertSame(60, $capturedInputs[0]->timeout);
        $this->assertSame('openai-mini', $capturedInputs[0]->context->variable('preferred_image_provider'));
        $this->assertSame('gpt-image-1', $capturedInputs[0]->context->variable('preferred_image_model'));

        // 2. Chạy phân tích ngầm -> dùng analysis_ai_model_id (không truyền preferred_image_*)
        $orchestrator->handleConversation($conv->id, analysisOnly: true);
        $this->assertSame('openai-mini', $capturedInputs[1]->overrideProviderKey);
        $this->assertSame('gpt-4o-mini', $capturedInputs[1]->overrideModelId);
        $this->assertNull($capturedInputs[1]->context->variable('preferred_image_provider'));

        // 3. Nếu chatModel bị tắt (is_enabled = false) -> rơi về null an toàn (CoreAi mặc định)
        $chatModel->forceFill(['is_enabled' => false])->save();
        $orchestrator->handleConversation($conv->id, analysisOnly: false);
        $this->assertNull($capturedInputs[2]->overrideProviderKey);
        $this->assertNull($capturedInputs[2]->overrideModelId);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng Phần A & B — `WithoutOverlapping` theo conversationId, double-check sau LLM
     * (chặn tin lỗi thời & chủ shop can thiệp) và debounce cho nhóm + ảnh không kèm chữ.
     */
    public function test_race_condition_guards_without_overlapping_double_check_and_group_image_debounce(): void
    {
        $admin = $this->adminUser();
        $channel = InboxChannel::query()->create([
            'code'                => 'zalo-race-test',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => '617393004545834671',
            'name'                => 'In Ấn Malibu Print',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'settings_json'       => [
                'debounce_seconds'    => 12,
                'group_grace_seconds' => 5,
                'group_ai_mode'       => 'auto',
            ],
            'created_by'          => $admin->id,
        ]);

        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'grp_race_1',
            'display_name'     => 'Nhóm Test Race',
        ]);
        $conv = InboxConversation::query()->create([
            'inbox_channel_id'         => $channel->id,
            'inbox_contact_id'         => $contact->id,
            'thread_type'              => 'group',
            'ai_mode'                  => ConversationAiMode::AiAuto->value,
            'debounce_token'           => 'tok-initial',
            'last_customer_message_at' => now(),
        ]);

        // 1. Middleware WithoutOverlapping khóa theo đúng conversationId khi bật setting, và tắt khi đặt false.
        $job = new ProcessInboundDebounceJob($conv->id, 'tok-initial');
        $middlewares = $job->middleware();
        $this->assertCount(1, $middlewares);
        $this->assertInstanceOf(\Illuminate\Queue\Middleware\WithoutOverlapping::class, $middlewares[0]);
        $this->assertSame("omni_inbox:conv_ai:{$conv->id}", $middlewares[0]->key);

        $settings = app(OmniInboxSettings::class);
        $settings->single_worker_per_conversation = false;
        $settings->save();
        $this->assertSame([], $job->middleware());
        $settings->single_worker_per_conversation = true;
        $settings->save();

        // 2. ScheduleInboundAiDebounce: nhóm lấy max(group_grace=5, debounce=12) = 12s, ảnh trống chữ chờ >= 12s.
        Queue::fake();
        $imgMsg = InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => \Modules\OmniInbox\Enums\MessageType::Image->value,
            'content'         => '',
            'sent_at'         => now(),
        ]);
        app(\Modules\OmniInbox\Listeners\ScheduleInboundAiDebounce::class)
            ->handle(new \Modules\OmniInbox\Events\InboundMessageReceived($conv, $imgMsg));

        Queue::assertPushed(ProcessInboundDebounceJob::class, function (ProcessInboundDebounceJob $pushed) use ($conv): bool {
            if ($pushed->conversationId !== $conv->id || $pushed->delay === null) {
                return false;
            }

            $delaySecs = now()->diffInSeconds($pushed->delay, false);

            return $delaySecs >= 11 && $delaySecs <= 13;
        });

        // 3. Double-check sau LLM: đổi debounce_token trong lúc runSync() đang chạy -> KHÔNG gửi outbound.
        $runner = $this->mock(AgentStudioRunner::class);
        $runner->shouldReceive('runSync')
            ->once()
            ->andReturnUsing(function () use ($conv): AgentRunResultDto {
                $conv->forceFill(['debounce_token' => 'tok-newer'])->save();

                return new AgentRunResultDto(
                    executionId: 'exec-superseded',
                    agentId: 1,
                    agentCode: 'omni_inbox.sales_consultant',
                    conversationId: null,
                    text: 'Anh cho em xin SĐT nha!',
                    aiRunId: 'run-superseded',
                );
            });

        $res1 = app(ConversationAiOrchestrator::class)->handleConversation(
            conversationId: $conv->id,
            expectedDebounceToken: 'tok-initial',
        );
        $this->assertSame('skipped', $res1['status']);
        $this->assertSame('debounce_superseded_after_llm', $res1['reason']);
        $this->assertSame(0, InboxMessage::query()->where('conversation_id', $conv->id)->where('direction', MessageDirection::Outbound->value)->count());

        // 4. Double-check sau LLM: chủ shop nhảy vào nhắn tay (ai_paused_until) trong lúc runSync() -> KHÔNG cướp lời.
        $runner2 = $this->mock(AgentStudioRunner::class);
        $runner2->shouldReceive('runSync')
            ->once()
            ->andReturnUsing(function () use ($conv): AgentRunResultDto {
                $conv->forceFill(['ai_paused_until' => now()->addMinutes(10)])->save();

                return new AgentRunResultDto(
                    executionId: 'exec-human',
                    agentId: 1,
                    agentCode: 'omni_inbox.sales_consultant',
                    conversationId: null,
                    text: 'Câu trả lời bị cướp lời',
                    aiRunId: 'run-human',
                );
            });

        $res2 = app(ConversationAiOrchestrator::class)->handleConversation(
            conversationId: $conv->id,
            expectedDebounceToken: 'tok-newer',
        );
        $this->assertSame('skipped', $res2['status']);
        $this->assertSame('human_intervened_after_llm', $res2['reason']);
        $this->assertSame(0, InboxMessage::query()->where('conversation_id', $conv->id)->where('direction', MessageDirection::Outbound->value)->count());
    }
}
