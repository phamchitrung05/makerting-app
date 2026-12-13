<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Modules\OmniInbox\Ai\Memory\AgentMemoryAssembler;
use Modules\OmniInbox\Ai\Memory\ConversationWindowMemory;
use Modules\OmniInbox\Ai\Rules\AgentRuleAssembler;
use Modules\OmniInbox\Ai\Rules\ContactExtractionRule;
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
            'sales_policy',
            'first_reply_greeting',
            'reply_quote',
            'group_chat_behavior',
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
}
