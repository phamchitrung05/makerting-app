<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Ai\Memory\AgentMemoryAssembler;
use Modules\OmniInbox\Ai\Memory\ConversationWindowMemory;
use Modules\OmniInbox\Ai\Memory\CustomerProfileMemory;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\OmniInbox\Ai\Rules\AgentRuleAssembler;
use Modules\OmniInbox\Ai\Rules\ContactExtractionRule;
use Modules\OmniInbox\Ai\Rules\ConversationClosureRule;
use Modules\OmniInbox\Ai\Rules\FirstReplyGreetingRule;
use Modules\OmniInbox\Ai\Rules\GroupChatBehaviorRule;
use Modules\OmniInbox\Ai\Rules\ReplyQuoteRule;
use Modules\OmniInbox\Ai\Rules\SalesPolicyRule;
use Modules\OmniInbox\Contracts\AgentRuleContract;
use Modules\OmniInbox\DTOs\AgentRuleContextDto;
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
use Modules\OmniInbox\Services\ConversationAiOrchestrator;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\OmniInbox\Services\Orchestrator\AgentArtifactSyncer;
use Modules\OmniInbox\Settings\OmniInboxSettings;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử độc lập tầng `Modules\OmniInbox\Ai\Rules\*`
 * sau khi tách các quy tắc hành vi ra khỏi `AgentMemoryAssembler`.
 * =====================================================================
 */
class OmniInboxAiRulesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{channel: InboxChannel, contact: InboxContact, conversation: InboxConversation}
     */
    private function seedConversation(array $convOverrides = []): array
    {
        static $seq = 0;
        $seq++;

        $channel = InboxChannel::query()->create([
            'code'                => "rule_ch_{$seq}",
            'name'                => "Kênh Rule Test {$seq}",
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => "rule_ch_{$seq}",
            'status'              => ChannelStatus::Active->value,
            'ai_mode'             => ConversationAiMode::AiAuto->value,
            'settings_json'       => [],
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => "rule_user_{$seq}",
            'display_name'     => 'Anh Minh',
        ]);

        $conversation = InboxConversation::query()->create(array_merge([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'thread_type'      => 'user',
            'context_json'     => [],
        ], $convOverrides));

        $conversation->setRelation('channel', $channel);
        $conversation->setRelation('contact', $contact);

        return compact('channel', 'contact', 'conversation');
    }

    private function makeContext(
        InboxChannel $channel,
        InboxConversation $conversation,
        bool $analysisOnly = false,
        bool $isFirstOutboundReply = true,
        ?string $latestSenderRole = null,
    ): AgentRuleContextDto {
        return new AgentRuleContextDto(
            channel: $channel,
            conversation: $conversation,
            windowBundle: [
                'seen'   => new Collection(),
                'unseen' => new Collection(),
                'all'    => new Collection(),
                'meta'   => [],
            ],
            analysisOnly: $analysisOnly,
            isGroup: $conversation->thread_type === 'group',
            isFirstOutboundReply: $isFirstOutboundReply,
            latestSenderRole: $latestSenderRole,
        );
    }

    public function test_rule_assembler_registers_default_rules_in_priority_order_and_supports_custom_rules(): void
    {
        /** @var AgentRuleAssembler $assembler */
        $assembler = app(AgentRuleAssembler::class);

        $keys = array_map(static fn (AgentRuleContract $rule): string => $rule->key(), $assembler->rules());

        $this->assertSame([
            'boss_directive',
            'sales_policy',
            'first_reply_greeting',
            'reply_quote',
            'group_chat_behavior',
            'conversation_closure',
            'contact_extraction',
        ], $keys);

        // Kiểm chứng khả năng cắm thêm rule mới (vd: reply_quote) mà không sửa MemoryAssembler.
        $customAssembler = new AgentRuleAssembler([
            app(ContactExtractionRule::class),
            new class implements AgentRuleContract
            {
                public function key(): string
                {
                    return 'reply_quote';
                }

                public function priority(): int
                {
                    return 25;
                }

                public function appliesTo(AgentRuleContextDto $context): bool
                {
                    return $context->isGroup && ! $context->analysisOnly;
                }

                public function render(AgentRuleContextDto $context): ?string
                {
                    return "### Quy tắc Reply Quote\n- Trong nhóm chat có nhiều câu hỏi, hãy trích dẫn đúng tin nhắn khách.";
                }
            },
        ]);

        ['channel' => $channel, 'conversation' => $groupConv] = $this->seedConversation(['thread_type' => 'group']);
        $ctx = $this->makeContext($channel, $groupConv, analysisOnly: false);

        $this->assertSame(['reply_quote', 'contact_extraction'], $customAssembler->activeRuleKeys($ctx));

        $section = (string) $customAssembler->formatSection($ctx);
        $this->assertStringContainsString('## 2. QUY TẮC & CHỈ DẪN HÀNH VI BOX CHAT', $section);
        $this->assertStringContainsString('### Quy tắc Reply Quote', $section);
        $this->assertTrue(strpos($section, '### Quy tắc Reply Quote') < strpos($section, '### Quy tắc trích xuất thông tin khách hàng'));
    }

    public function test_group_chat_behavior_and_contact_extraction_rules_adapt_to_group_and_owner_summon(): void
    {
        ['channel' => $channel, 'conversation' => $directConv] = $this->seedConversation(['thread_type' => 'user']);
        ['channel' => $groupChannel, 'conversation' => $groupConv] = $this->seedConversation(['thread_type' => 'group']);

        $groupRule = app(GroupChatBehaviorRule::class);
        $contactRule = app(ContactExtractionRule::class);

        $directCtx = $this->makeContext($channel, $directConv);
        $this->assertFalse($groupRule->appliesTo($directCtx));
        $this->assertStringNotContainsString('tuyệt đối KHÔNG lấy SĐT từ danh thiếp hay chữ ký của Chủ shop', (string) $contactRule->render($directCtx));

        $groupOwnerCtx = $this->makeContext($groupChannel, $groupConv, analysisOnly: false, latestSenderRole: 'owner');
        $this->assertTrue($groupRule->appliesTo($groupOwnerCtx));
        $groupText = (string) $groupRule->render($groupOwnerCtx);
        $this->assertStringContainsString('Quy tắc Nhóm 3 bên', $groupText);
        $this->assertStringContainsString('Chủ shop vừa @tag gọi trực tiếp bạn vào nhóm', $groupText);

        $groupContactText = (string) $contactRule->render($groupOwnerCtx);
        $this->assertStringContainsString('omni_inbox.update_contact_info', $groupContactText);
        $this->assertStringContainsString('tuyệt đối KHÔNG lấy SĐT từ danh thiếp hay chữ ký của Chủ shop', $groupContactText);
    }

    public function test_sales_policy_and_first_reply_greeting_rules_integrate_into_memory_assembler_prompt(): void
    {
        $this->artisan('migrate', ['--path' => 'Modules/OmniInbox/database/settings', '--realpath' => true]);

        /** @var OmniInboxSettings $settings */
        $settings = app(OmniInboxSettings::class);
        $settings->global_sales_instructions = 'Luôn hỏi số lượng in và kích thước trước khi báo giá.';
        $settings->first_reply_greeting = 'Chào anh/chị, em là trợ lý của {channel_name}!';
        $settings->special_case_scenarios = [
            [
                'title'     => 'Khách cần gấp',
                'condition' => 'Khách hỏi giao trong ngày',
                'guidance'  => 'Báo rõ thời gian sản xuất tiêu chuẩn và gợi ý phương án ưu tiên.',
                'is_active' => true,
            ],
        ];
        $settings->save();

        ['channel' => $channel, 'conversation' => $conv] = $this->seedConversation(['thread_type' => 'group']);

        InboxMessage::query()->create([
            'conversation_id'       => $conv->id,
            'direction'             => MessageDirection::Inbound->value,
            'sender_type'           => MessageSenderType::Customer->value,
            'message_type'          => MessageType::Text->value,
            'content'               => 'Mình cần gấp 300 hộp giao trong ngày được không?',
            'platform_payload_json' => ['sender_role' => 'owner'],
            'delivery_status'       => MessageDeliveryStatus::Sent->value,
            'sent_at'               => now(),
        ]);

        /** @var ConversationWindowMemory $windowMemory */
        $windowMemory = app(ConversationWindowMemory::class);
        /** @var AgentMemoryAssembler $memoryAssembler */
        $memoryAssembler = app(AgentMemoryAssembler::class);

        $bundle = $windowMemory->resolve($conv);
        $prompt = $memoryAssembler->buildPrompt(
            channel: $channel,
            conversation: $conv,
            writingProfile: null,
            visualStyle: null,
            autoImageAllowed: false,
            windowBundle: $bundle,
            analysisOnly: false,
        );

        $this->assertStringContainsString('## 2. QUY TẮC & CHỈ DẪN HÀNH VI BOX CHAT', $prompt);
        $this->assertStringContainsString('Luôn hỏi số lượng in và kích thước trước khi báo giá.', $prompt);
        $this->assertStringContainsString('Khách cần gấp', $prompt);
        $this->assertStringContainsString("Chào anh/chị, em là trợ lý của {$channel->name}!", $prompt);
        $this->assertStringContainsString('Quy tắc Nhóm 3 bên', $prompt);
        $this->assertStringContainsString('Chủ shop vừa @tag gọi trực tiếp bạn vào nhóm', $prompt);
        $this->assertStringContainsString('omni_inbox.update_contact_info', $prompt);

        // Khi đã có 1 tin Outbound trước đó -> FirstReplyGreetingRule nhắc không lặp lại lời chào.
        InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Outbound->value,
            'sender_type'     => MessageSenderType::AiAuto->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Dạ chào anh, em gửi thông tin ạ.',
            'delivery_status' => MessageDeliveryStatus::Sent->value,
            'sent_at'         => now()->addSecond(),
        ]);

        $secondPrompt = $memoryAssembler->buildPrompt(
            channel: $channel,
            conversation: $conv,
            writingProfile: null,
            visualStyle: null,
            autoImageAllowed: false,
            windowBundle: $windowMemory->resolve($conv),
            analysisOnly: false,
        );

        $this->assertStringContainsString('không lặp lại lời chào giới thiệu bản thân', $secondPrompt);
    }

    public function test_reply_quote_rule_respects_enabled_flag_mode_and_custom_instructions(): void
    {
        $this->artisan('migrate', ['--path' => 'Modules/OmniInbox/database/settings', '--realpath' => true]);

        /** @var OmniInboxSettings $settings */
        $settings = app(OmniInboxSettings::class);
        $settings->reply_quote_enabled = false;
        $settings->reply_quote_mode = 'group_only';
        $settings->reply_quote_instructions = 'Chỉ trích dẫn khi khách hỏi tách nhiều câu.';
        $settings->save();

        ['channel' => $directCh, 'conversation' => $directConv] = $this->seedConversation(['thread_type' => 'user']);
        ['channel' => $groupCh, 'conversation' => $groupConv] = $this->seedConversation(['thread_type' => 'group']);

        $rule = app(ReplyQuoteRule::class);

        // Khi tắt -> không áp dụng cho cả 1-1 lẫn nhóm.
        $this->assertFalse($rule->appliesTo($this->makeContext($directCh, $directConv)));
        $this->assertFalse($rule->appliesTo($this->makeContext($groupCh, $groupConv)));

        // Bật ở chế độ `group_only` -> chỉ áp dụng cho Nhóm, bỏ qua 1-1 và analysis_only.
        $settings->reply_quote_enabled = true;
        $settings->save();

        $this->assertFalse($rule->appliesTo($this->makeContext($directCh, $directConv)));
        $this->assertFalse($rule->appliesTo($this->makeContext($groupCh, $groupConv, analysisOnly: true)));
        $this->assertTrue($rule->appliesTo($this->makeContext($groupCh, $groupConv, analysisOnly: false)));

        $rendered = (string) $rule->render($this->makeContext($groupCh, $groupConv, analysisOnly: false));
        $this->assertStringContainsString('Quy tắc Reply Quote (Trả lời trích dẫn)', $rendered);
        $this->assertStringContainsString('Chỉ sử dụng Reply Quote', $rendered);
        $this->assertStringContainsString('Chỉ trích dẫn khi khách hỏi tách nhiều câu.', $rendered);

        // Đổi sang `multi_topic` -> áp dụng cho cả chat 1-1.
        $settings->reply_quote_mode = 'multi_topic';
        $settings->save();

        $this->assertTrue($rule->appliesTo($this->makeContext($directCh, $directConv)));
    }

    public function test_channel_ai_persona_name_wires_into_memory_greeting_mention_and_api(): void
    {
        $this->artisan('migrate', ['--path' => 'Modules/OmniInbox/database/settings', '--realpath' => true]);

        $admin = User::query()->create([
            'name'     => 'Persona Admin',
            'email'    => 'persona-admin@example.test',
            'password' => Hash::make('secret123'),
        ]);
        Sanctum::actingAs($admin, ['*']);

        // 1. Tạo kênh kèm settings_json.ai_persona_name (trim tự động).
        $createRes = $this->postJson('/api/v1/admin/omni-inbox/channels', [
            'name'            => 'Zalo CSKH Sài Gòn',
            'code'            => 'zalo-persona-sg',
            'platform'        => 'zalo_personal',
            'auth_type'       => 'qr_session',
            'default_ai_mode' => 'ai_auto',
            'settings_json'   => [
                'ai_persona_name' => '  Hoa  ',
            ],
        ])->assertStatus(201);

        $channelId = (int) $createRes->json('data.id');
        $createRes->assertJsonPath('data.ai_persona_name', 'Hoa');
        $createRes->assertJsonPath('data.settings_json.ai_persona_name', 'Hoa');

        // 2. Reject nếu vượt quá 60 ký tự.
        $this->putJson("/api/v1/admin/omni-inbox/channels/{$channelId}", [
            'settings_json' => [
                'ai_persona_name' => str_repeat('a', 61),
            ],
        ])->assertStatus(422);

        /** @var InboxChannel $channel */
        $channel = InboxChannel::query()->findOrFail($channelId);
        $config = app(OmniInboxConfigService::class);

        $this->assertSame('Hoa', $config->aiPersonaName($channel));
        $this->assertTrue($config->messageMentionsBot($channel, [
            'content' => 'Nhờ @hoa báo giá giúp anh đơn này nhé',
            'payload' => [],
        ]));

        // 3. Kiểm tra CustomerProfileMemory & FirstReplyGreetingRule.
        ['conversation' => $conv] = $this->seedConversation();
        $conv->setRelation('channel', $channel);

        $profileSection = app(CustomerProfileMemory::class)->formatSection($channel, $conv);
        $this->assertStringContainsString('Tên xưng hô của bạn trên kênh này: Hoa', $profileSection);
        $this->assertStringContainsString('giữ đúng cặp đại từ xưng hô của WritingStyle', $profileSection);

        /** @var OmniInboxSettings $settings */
        $settings = app(OmniInboxSettings::class);
        $settings->first_reply_greeting = 'Dạ chào anh/chị, {channel_name} có thể hỗ trợ gì ạ?';
        $settings->save();

        $greetingRule = app(FirstReplyGreetingRule::class);
        $ctx = $this->makeContext($channel, $conv, analysisOnly: false, isFirstOutboundReply: true);
        $renderedWithoutPlaceholder = (string) $greetingRule->render($ctx);
        $this->assertStringContainsString('giới thiệu tên xưng hô của bạn là "Hoa"', $renderedWithoutPlaceholder);

        // Khi template đã có sẵn {assistant_name} hoặc {ten_AI}, thay thế đúng tên persona và không lặp gợi ý.
        $settings->first_reply_greeting = 'Chào anh/chị, em là {assistant_name} từ {channel_name} đây ạ!';
        $settings->save();

        $renderedWithPlaceholder = (string) $greetingRule->render($ctx);
        $this->assertStringContainsString('Chào anh/chị, em là Hoa từ Zalo CSKH Sài Gòn đây ạ!', $renderedWithPlaceholder);
        $this->assertStringNotContainsString('giới thiệu tên xưng hô của bạn là', $renderedWithPlaceholder);

        $settings->first_reply_greeting = 'Xin chào, mình là {ten_AI} từ {channel_name}!';
        $settings->save();
        $renderedTenAi = (string) $greetingRule->render($ctx);
        $this->assertStringContainsString('Xin chào, mình là Hoa từ Zalo CSKH Sài Gòn!', $renderedTenAi);

        // 4. Clear về chuỗi rỗng qua PUT -> lưu null sạch sẽ.
        $this->putJson("/api/v1/admin/omni-inbox/channels/{$channelId}", [
            'settings_json' => [
                'ai_persona_name' => '   ',
            ],
        ])->assertOk()
            ->assertJsonPath('data.ai_persona_name', null)
            ->assertJsonPath('data.settings_json.ai_persona_name', null);
    }

    public function test_conversation_closure_rule_silence_decision_and_schema_sync(): void
    {
        Queue::fake();
        $this->artisan('migrate', ['--path' => 'Modules/OmniInbox/database/settings', '--realpath' => true]);

        ['channel' => $groupCh, 'conversation' => $groupConv] = $this->seedConversation(['thread_type' => 'group']);

        // 1. ConversationClosureRule chỉ bật ở luồng tự động (không bật ở analysisOnly hay forceDraftOnly).
        $closureRule = app(ConversationClosureRule::class);
        $this->assertFalse($closureRule->appliesTo($this->makeContext($groupCh, $groupConv, analysisOnly: true)));
        $this->assertFalse($closureRule->appliesTo(new AgentRuleContextDto(
            channel: $groupCh,
            conversation: $groupConv,
            windowBundle: ['seen' => new Collection(), 'unseen' => new Collection(), 'all' => new Collection(), 'meta' => []],
            analysisOnly: false,
            isGroup: true,
            isFirstOutboundReply: false,
            latestSenderRole: 'customer',
            forceDraftOnly: true,
        )));

        $autoCtx = $this->makeContext($groupCh, $groupConv, analysisOnly: false, isFirstOutboundReply: false, latestSenderRole: 'customer');
        $this->assertTrue($closureRule->appliesTo($autoCtx));
        $renderedRule = (string) $closureRule->render($autoCtx);
        $this->assertStringContainsString('should_reply: false', $renderedRule);
        $this->assertStringContainsString('Chống tự lặp ý', $renderedRule);
        $this->assertStringContainsString('Nhóm chat 3 bên', $renderedRule);

        // 2. AgentArtifactSyncer tự nâng cấp output_schema_json bổ sung should_reply nhưng giữ nguyên system_prompt đã tùy biến.
        app(AgentArtifactSyncer::class)->ensureSynced();
        $agent = AiAgent::query()->where('code', SalesConsultantPreset::CODE)->firstOrFail();
        $legacySchema = SalesConsultantPreset::structuredOutputSchema();
        unset($legacySchema['properties']['should_reply'], $legacySchema['properties']['silence_reason']);
        $legacySchema['required'] = ['reply_text', 'summary', 'stage_updates', 'next_actions'];
        $agent->forceFill([
            'system_prompt'      => 'Prompt tuy chinh rieng cua shop',
            'output_schema_json' => $legacySchema,
        ])->save();

        app(AgentArtifactSyncer::class)->ensureSynced();
        $refreshedAgent = $agent->fresh();
        $this->assertSame('Prompt tuy chinh rieng cua shop', $refreshedAgent->system_prompt);
        $this->assertArrayHasKey('should_reply', $refreshedAgent->output_schema_json['properties'] ?? []);
        $this->assertArrayHasKey('silence_reason', $refreshedAgent->output_schema_json['properties'] ?? []);

        // 3. Tái hiện ca khách nhắn "Dạ" sau khi AI đã hẹn kiểm tra -> AI quyết định should_reply = false:
        //    không gửi tin, không lưu nháp rỗng, nhưng vẫn cập nhật ai_insights_json.
        InboxMessage::query()->create([
            'conversation_id' => $groupConv->id,
            'direction'       => MessageDirection::Outbound->value,
            'sender_type'     => MessageSenderType::AiAuto->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Dạ để em kiểm tra lại giờ xe giao với shop rồi báo chị nha.',
            'delivery_status' => MessageDeliveryStatus::Sent->value,
            'sent_at'         => now()->subMinutes(2),
        ]);
        InboxMessage::query()->create([
            'conversation_id' => $groupConv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Dạ',
            'delivery_status' => MessageDeliveryStatus::Sent->value,
            'sent_at'         => now()->subMinute(),
        ]);

        $runner = $this->mock(AgentStudioRunner::class);
        $runner->shouldReceive('runSync')->once()->andReturn(new AgentRunResultDto(
            executionId: 'exec-silence',
            agentId: $agent->id,
            agentCode: SalesConsultantPreset::CODE,
            conversationId: null,
            text: json_encode([
                'should_reply'   => false,
                'silence_reason' => 'Khách chỉ nhắn Dạ xác nhận sau khi AI đã hẹn kiểm tra với shop.',
                'reply_text'     => '',
                'summary'        => 'Khách đã xác nhận "Dạ", chờ nhân viên kiểm tra giờ xe.',
                'stage_updates'  => [
                    'collect_customer_info' => true,
                    'consult_and_close'     => true,
                    'after_sales_care'      => false,
                ],
                'next_actions'   => [
                    [
                        'title'     => 'Kiểm tra giờ xe giao và báo lại khách',
                        'stage_key' => 'after_sales_care',
                        'category'  => 'ops',
                        'priority'  => 'high',
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE),
            structuredData: [],
            aiRunId: 'run-silence',
        ));

        $result = app(ConversationAiOrchestrator::class)->handleConversation($groupConv->id);

        $this->assertSame('skipped', $result['status']);
        $this->assertSame('ai_decided_no_reply', $result['reason']);
        $this->assertSame('Khách chỉ nhắn Dạ xác nhận sau khi AI đã hẹn kiểm tra với shop.', $result['silence_reason']);
        $this->assertSame(
            1,
            InboxMessage::query()->where('conversation_id', $groupConv->id)->where('direction', MessageDirection::Outbound->value)->count()
        );
        $freshConv = $groupConv->fresh();
        $this->assertNull($freshConv->pending_ai_draft_text);
        $this->assertSame(
            'Khách đã xác nhận "Dạ", chờ nhân viên kiểm tra giờ xe.',
            $freshConv->ai_insights_json['summary'] ?? null
        );
    }

    /**
     * CHỨC NĂNG: Kiểm chứng `ConversationAiOrchestrator` luôn ép `overrideOutputSchema`
     * chuẩn cho mọi bản sao Agent (kể cả khi `output_schema_json = null`) và tôn trọng
     * công tắc `allow_ai_silence = false`.
     */
    public function test_orchestrator_enforces_canonical_schema_on_cloned_agent_and_respects_allow_ai_silence(): void
    {
        $this->artisan('migrate', ['--path' => 'Modules/OmniInbox/database/settings', '--realpath' => true]);

        ['channel' => $channel, 'conversation' => $conversation] = $this->seedConversation(['thread_type' => 'user']);

        // Tạo bản sao Agent không có output_schema_json trong DB.
        $clonedCode = 'omni_inbox.sales_consultant_clone_test';
        $clonedAgent = AiAgent::query()->create([
            'code'               => $clonedCode,
            'name'               => 'Nhân viên Tư vấn Bản sao Test',
            'module_scope'       => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt'      => 'Bạn là nhân viên tư vấn bán hàng thân thiện.',
            'temperature'        => 0.5,
            'max_steps'          => 6,
            'max_tokens'         => 1024,
            'enabled_tools_json' => [],
            'output_schema_json' => null,
            'is_system'          => false,
            'is_active'          => true,
        ]);

        $channel->forceFill([
            'settings_json' => array_merge((array) $channel->settings_json, [
                'ai_agent_preset_key' => $clonedCode,
            ]),
        ])->save();

        /** @var OmniInboxSettings $settings */
        $settings = app(OmniInboxSettings::class);
        $settings->allow_ai_silence = false;
        $settings->save();

        $closureRule = app(ConversationClosureRule::class);
        $autoCtx = $this->makeContext($channel, $conversation, analysisOnly: false, isFirstOutboundReply: false, latestSenderRole: 'customer');
        $this->assertFalse($closureRule->appliesTo($autoCtx));

        InboxMessage::query()->create([
            'conversation_id' => $conversation->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Ok shop',
            'delivery_status' => MessageDeliveryStatus::Sent->value,
            'sent_at'         => now(),
        ]);

        $capturedSchema = null;
        $runner = $this->mock(AgentStudioRunner::class);
        $runner->shouldReceive('runSync')->once()->andReturnUsing(function ($input) use (&$capturedSchema, $clonedAgent, $clonedCode) {
            $capturedSchema = $input->overrideOutputSchema;

            return new AgentRunResultDto(
                executionId: 'exec-clone-schema',
                agentId: $clonedAgent->id,
                agentCode: $clonedCode,
                conversationId: null,
                text: json_encode([
                    'should_reply'   => false,
                    'silence_reason' => 'Khách chỉ xác nhận ngắn',
                    'reply_text'     => 'Dạ cảm ơn anh/chị đã phản hồi ạ!',
                    'summary'        => 'Khách xác nhận ngắn.',
                    'stage_updates'  => [
                        'collect_customer_info' => false,
                        'consult_and_close'     => false,
                        'after_sales_care'      => false,
                    ],
                    'next_actions'   => [
                        ['title' => 'Theo dõi phản hồi tiếp theo', 'stage_key' => 'consult_and_close', 'category' => 'sales', 'priority' => 'normal'],
                    ],
                ], JSON_UNESCAPED_UNICODE),
                structuredData: [],
                aiRunId: 'run-clone-schema',
            );
        });

        $result = app(ConversationAiOrchestrator::class)->handleConversation($conversation->id);

        // 1. Bản sao dù output_schema_json = null vẫn được ép schema chuẩn ở runtime.
        $this->assertSame(SalesConsultantPreset::structuredOutputSchema(), $capturedSchema);
        $this->assertNull($clonedAgent->fresh()->output_schema_json);

        // 2. Khi allow_ai_silence = false, hệ thống bỏ qua should_reply = false và vẫn gửi phản hồi tự động.
        $this->assertNotSame('ai_decided_no_reply', $result['reason'] ?? null);
        $this->assertSame('auto_sent', $result['status']);
        $this->assertSame(
            'Dạ cảm ơn anh/chị đã phản hồi ạ!',
            InboxMessage::query()
                ->where('conversation_id', $conversation->id)
                ->where('direction', MessageDirection::Outbound->value)
                ->value('content')
        );
    }

    public function test_pending_owner_summon_survives_trailing_customer_sticker_and_blocks_silence_rule(): void
    {
        Queue::fake();

        ['channel' => $channel, 'conversation' => $conversation] = $this->seedConversation([
            'thread_type'   => 'group',
            'settings_json' => [
                'group_enabled'    => true,
                'group_reply_mode' => 'mention_only',
                'ai_persona_name'  => 'Hoa',
                'allow_ai_silence' => true,
            ],
        ]);
        $channel->forceFill(['name' => 'In Ấn Malibu Print'])->save();

        $ownerMsg = InboxMessage::query()->create([
            'conversation_id'       => $conversation->id,
            'direction'             => MessageDirection::Outbound->value,
            'sender_type'           => MessageSenderType::Staff->value,
            'message_type'          => MessageType::Text->value,
            'content'               => '@In Ấn Malibu Print chốt đơn nha em combo 500c - 6cm lên đơn cho anh khách duyệt nhé',
            'platform_payload_json' => ['sender_role' => 'owner'],
            'delivery_status'       => MessageDeliveryStatus::Sent->value,
            'sent_at'               => now()->subSeconds(10),
        ]);

        // Khách thả Sticker ngay sau tin @tag của Chủ shop (đúng kịch bản KHÁCH TÚ CÁ #1461 -> #1462).
        $stickerMsg = InboxMessage::query()->create([
            'conversation_id'       => $conversation->id,
            'direction'             => MessageDirection::Inbound->value,
            'sender_type'           => MessageSenderType::Customer->value,
            'message_type'          => MessageType::Sticker->value,
            'content'               => '[Đã gửi sticker]',
            'platform_payload_json' => ['sender_role' => 'customer'],
            'delivery_status'       => MessageDeliveryStatus::Delivered->value,
            'sent_at'               => now()->subSeconds(3),
        ]);
        $conversation->forceFill([
            'debounce_token'           => 'tok-sticker-after-summon',
            'staff_last_seen_message_id' => $ownerMsg->id,
        ])->save();

        $config = app(OmniInboxConfigService::class);
        $this->assertTrue($config->hasPendingOwnerSummon($channel, $conversation));

        // 1. ScheduleInboundAiDebounce giữ analysisOnly = false ngay cả khi group_reply_mode = mention_only.
        app(\Modules\OmniInbox\Listeners\ScheduleInboundAiDebounce::class)->handle(
            new \Modules\OmniInbox\Events\InboundMessageReceived($conversation->fresh(), $stickerMsg),
        );
        Queue::assertPushed(\Modules\OmniInbox\Jobs\ProcessInboundDebounceJob::class, function ($job): bool {
            return $job->analysisOnly === false;
        });

        // 2. AgentMemoryAssembler bật chỉ thị lệnh triệu hồi đang chờ và tắt ConversationClosureRule.
        $windowBundle = app(ConversationWindowMemory::class)->resolve($conversation->fresh());
        $prompt = app(AgentMemoryAssembler::class)->buildPrompt(
            channel: $channel,
            conversation: $conversation->fresh(),
            writingProfile: null,
            visualStyle: null,
            autoImageAllowed: false,
            windowBundle: $windowBundle,
            analysisOnly: false,
        );
        $this->assertStringContainsString('LỆNH TRIỆU HỒI ĐANG CHỜ TỪ CHỦ SHOP', $prompt);
        $this->assertStringNotContainsString('### Quy tắc Kết thúc hội thoại & Chống lặp', $prompt);

        // 3. Orchestrator khóa allow_ai_silence = false khi còn lệnh triệu hồi đang chờ → vẫn gửi phản hồi dù LLM đề xuất should_reply = false.
        $this->mock(AgentStudioRunner::class, function ($mock): void {
            $mock->shouldReceive('runSync')->once()->andReturn(new AgentRunResultDto(
                executionId: 'exec-owner-summon-sticker',
                agentId: 1,
                agentCode: 'omni_inbox.sales_consultant',
                conversationId: 'conv-summon-sticker',
                text: json_encode([
                    'should_reply'   => false,
                    'silence_reason' => 'Khách chỉ gửi sticker',
                    'reply_text'     => 'Dạ em chốt đơn combo 500 tem 6x6cm giá 350.000đ cho anh duyệt ạ.',
                    'summary'        => 'Chủ shop @tag chốt đơn 500 tem 6cm.',
                    'stage_updates'  => [
                        'collect_customer_info' => true,
                        'consult_and_close'     => true,
                        'after_sales_care'      => false,
                    ],
                    'next_actions'   => [
                        ['title' => 'Lên đơn combo 500 tem 6x6cm', 'stage_key' => 'consult_and_close', 'category' => 'sales', 'priority' => 'high'],
                    ],
                ], JSON_UNESCAPED_UNICODE),
                structuredData: [],
                aiRunId: 'run-summon-sticker',
            ));
        });

        $result = app(ConversationAiOrchestrator::class)->handleConversation($conversation->id);
        $this->assertSame('auto_sent', $result['status']);

        // 4. Sau khi AI đã trả lời, lệnh cũ được xem là đã xử lý (sticker kế tiếp không bị coi là đang chờ).
        $this->assertFalse($config->hasPendingOwnerSummon($channel, $conversation->fresh()));

        // 5. Các case biên: tin /ai off hoặc tin @tag quá hạn 10 phút đều trả false.
        InboxMessage::query()->create([
            'conversation_id'       => $conversation->id,
            'direction'             => MessageDirection::Outbound->value,
            'sender_type'           => MessageSenderType::Staff->value,
            'message_type'          => MessageType::Text->value,
            'content'               => '@In Ấn Malibu Print kiểm tra giá giúp anh',
            'platform_payload_json' => ['sender_role' => 'owner'],
            'delivery_status'       => MessageDeliveryStatus::Sent->value,
            'sent_at'               => now()->subMinutes(15),
        ]);
        $this->assertFalse($config->hasPendingOwnerSummon($channel, $conversation->fresh()));

        InboxMessage::query()->create([
            'conversation_id'       => $conversation->id,
            'direction'             => MessageDirection::Outbound->value,
            'sender_type'           => MessageSenderType::Staff->value,
            'message_type'          => MessageType::Text->value,
            'content'               => '@In Ấn Malibu Print báo giá giúp anh',
            'platform_payload_json' => ['sender_role' => 'owner'],
            'delivery_status'       => MessageDeliveryStatus::Sent->value,
            'sent_at'               => now()->subSeconds(20),
        ]);
        InboxMessage::query()->create([
            'conversation_id'       => $conversation->id,
            'direction'             => MessageDirection::Outbound->value,
            'sender_type'           => MessageSenderType::Staff->value,
            'message_type'          => MessageType::Text->value,
            'content'               => '/ai off',
            'platform_payload_json' => ['sender_role' => 'owner'],
            'delivery_status'       => MessageDeliveryStatus::Sent->value,
            'sent_at'               => now()->subSeconds(5),
        ]);
        $this->assertFalse($config->hasPendingOwnerSummon($channel, $conversation->fresh()));
    }
}
