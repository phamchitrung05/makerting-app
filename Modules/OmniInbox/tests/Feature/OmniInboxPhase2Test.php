<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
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
use Modules\OmniInbox\Ai\Tools\SearchApprovedQaTool;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationEscalated;
use Modules\OmniInbox\Jobs\ProcessInboundDebounceJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ChannelTokenService;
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
        $this->assertNotNull($toolRegistry->get(SearchApprovedQaTool::KEY));
        $this->assertNotNull($toolRegistry->get(EscalateToStaffTool::KEY));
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
        $this->assertContains(GetConversationContextTool::KEY, $agent->enabled_tools_json);
        $this->assertContains('writing_style.get_dna', $agent->enabled_tools_json);
        $this->assertContains('visual_style.get_dna', $agent->enabled_tools_json);
        $this->assertContains('media.generate_image', $agent->enabled_tools_json);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng 3 tools (`GetConversationContextTool`, `SearchApprovedQaTool`, `EscalateToStaffTool`).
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

        // Won conversation for SearchApprovedQaTool fallback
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

        $qaJson = json_decode(app(SearchApprovedQaTool::class)->execute(['query' => 'tem decal'], $ctx), true);
        $this->assertTrue($qaJson['ok']);
        $this->assertCount(1, $qaJson['examples']);
        $this->assertStringContainsString('250k', $qaJson['examples'][0]['answer']);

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
}
