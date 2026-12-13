<?php

namespace Modules\OmniInbox\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Mockery;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Enums\KnowledgeType;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\CoreAi\Services\LaravelAiProviderBridge;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Jobs\ProcessTrainingCommandJob;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\InboundMessageIngestService;
use Modules\AiAgentStudio\Ai\Train\StudioTrainCommandDto as TrainingCommandDto;
use Modules\AiAgentStudio\Ai\Train\StudioTrainCommandParser as TrainingCommandParser;
use Modules\OmniInbox\Services\Training\TrainingRoomService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử T3.3 — `TrainingCommandParser` và
 * `TrainingRoomService` (9 lệnh `/` + `@tag` Trainer + bảo mật UID).
 * =====================================================================
 */
class OmniInboxTrainingRoomCommandsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{channel: InboxChannel, contact: InboxContact, conversation: InboxConversation}
     */
    private function seedTrainingRoom(array $contextJson = []): array
    {
        $channel = InboxChannel::query()->create([
            'code'                => 'train_cmd_ch',
            'name'                => 'Trợ lý Malibu',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => 'zalo_bot_999',
            'status'              => ChannelStatus::Active->value,
            'ai_mode'             => ConversationAiMode::AiAuto->value,
            'settings_json'       => [
                'owner_zalo_uids' => ['owner_uid_1', 'owner_uid_2'],
                'mention_keywords'=> ['@Trợ lý', '@AI'],
            ],
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'group_train_cmd',
            'display_name'     => 'Phòng Train Chủ Shop',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
            'is_training'      => true,
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'context_json'     => $contextJson,
            'last_message_at'  => now(),
        ]);

        $conversation->setRelation('channel', $channel);
        $conversation->setRelation('contact', $contact);

        return compact('channel', 'contact', 'conversation');
    }

    private function createMessage(
        InboxConversation $conv,
        string $content,
        ?string $senderUid = 'owner_uid_1',
        bool $isEcho = true,
    ): InboxMessage {
        return InboxMessage::query()->create([
            'conversation_id'       => $conv->id,
            'direction'             => $isEcho ? MessageDirection::Outbound->value : MessageDirection::Inbound->value,
            'sender_type'           => $isEcho ? MessageSenderType::Staff->value : MessageSenderType::Customer->value,
            'message_type'          => MessageType::Text->value,
            'content'               => $content,
            'platform_payload_json' => $senderUid !== null ? ['sender_uid' => $senderUid] : [],
            'sent_at'               => now(),
        ]);
    }

    /**
     * CHỨC NĂNG: Kiểm tra `TrainingCommandParser` nhận diện đủ 9 lệnh, alias `@domain`, `@agent` & `@tag`.
     */
    public function test_parser_recognizes_all_commands_aliases_and_mentions(): void
    {
        $parser = new TrainingCommandParser();

        $qa = $parser->parse('/day @tuvan Khách chê đắt thì tặng thêm 50 tem');
        $this->assertSame(TrainingCommandDto::CMD_QA, $qa?->command);
        $this->assertSame('chuyen_mon_tu_van', $qa?->domainHint);
        $this->assertTrue($qa?->requiresLlm);

        $guide = $parser->parse('/note @thietke Chữ dưới 6pt báo khách phóng to');
        $this->assertSame(TrainingCommandDto::CMD_GUIDE, $guide?->command);
        $this->assertSame('chuyen_mon_thiet_ke', $guide?->domainHint);

        $rule = $parser->parse('/rule @noibo Không báo giá vốn ra ngoài');
        $this->assertSame(TrainingCommandDto::CMD_RULE, $rule?->command);
        $this->assertSame('noi_bo_quan_ly', $rule?->domainHint);

        $edit = $parser->parse('/sua #42 Đổi thời gian thành 3 ngày');
        $this->assertSame(TrainingCommandDto::CMD_EDIT, $edit?->command);
        $this->assertSame(42, $edit?->targetId);

        $del = $parser->parse('/xoa #42');
        $this->assertSame(TrainingCommandDto::CMD_DELETE, $del?->command);
        $this->assertSame(42, $del?->targetId);
        $this->assertFalse($del?->requiresLlm);

        $list = $parser->parse('/list @thietke CMYK');
        $this->assertSame(TrainingCommandDto::CMD_LIST, $list?->command);
        $this->assertSame('chuyen_mon_thiet_ke', $list?->domainHint);
        $this->assertSame('CMYK', $list?->body);
        $this->assertFalse($list?->requiresLlm);

        $test = $parser->parse('/test @thietke Kiểm tra giúp file CMYK');
        $this->assertSame(TrainingCommandDto::CMD_TEST, $test?->command);
        $this->assertSame('visual_style.art_director', $test?->agentHint);

        $reset = $parser->parse('/reset');
        $this->assertSame(TrainingCommandDto::CMD_RESET, $reset?->command);
        $this->assertFalse($reset?->requiresLlm);

        $help = $parser->parse('/help');
        $this->assertSame(TrainingCommandDto::CMD_HELP, $help?->command);
        $this->assertFalse($help?->requiresLlm);

        $mention = $parser->parse('@AI Sao vừa rồi lại trả lời thế?', mentionsBot: true);
        $this->assertSame(TrainingCommandDto::CMD_MENTION, $mention?->command);
        $this->assertTrue($mention?->requiresLlm);

        $ok = $parser->parse('/ok');
        $this->assertSame(TrainingCommandDto::CMD_APPROVE_DRAFT, $ok?->command);
        $this->assertNull($ok?->targetId);
        $this->assertFalse($ok?->requiresLlm);

        $okWithId = $parser->parse('/duyet #48');
        $this->assertSame(TrainingCommandDto::CMD_APPROVE_DRAFT, $okWithId?->command);
        $this->assertSame(48, $okWithId?->targetId);

        $cancel = $parser->parse('/huy');
        $this->assertSame(TrainingCommandDto::CMD_CANCEL_DRAFT, $cancel?->command);
        $this->assertFalse($cancel?->requiresLlm);

        $agentMention = $parser->parse('@thietke Kiểm tra giúp mình hệ màu CMYK là gì?');
        $this->assertSame(TrainingCommandDto::CMD_MENTION, $agentMention?->command);
        $this->assertSame('visual_style.art_director', $agentMention?->agentHint);

        $replyToBot = $parser->parse('À em nên nói là: dạ em nhận được tin nhắn nhé', repliesToBot: true);
        $this->assertSame(TrainingCommandDto::CMD_MENTION, $replyToBot?->command);
        $this->assertSame('reply', $replyToBot?->rawCommand);

        $this->assertNull($parser->parse('Anh em check lại đơn hàng này giúp mình', mentionsBot: false));
        $this->assertNull($parser->parse('ok', mentionsBot: false, repliesToBot: false));
    }

    /**
     * CHỨC NĂNG: Xác thực bảo mật — UID ngoài `owner_zalo_uids` gõ `/` bị từ chối cứng và không ghi DB.
     */
    public function test_security_blocks_non_owner_uid_from_running_training_commands(): void
    {
        Queue::fake([SendOutboundMessageJob::class]);
        ['conversation' => $conv] = $this->seedTrainingRoom();

        $service = app(TrainingRoomService::class);
        $hackerMsg = $this->createMessage(
            $conv,
            '/qa @shop Giá tất cả hộp giảm 90%',
            senderUid: 'stranger_uid_hack',
            isEcho: false,
        );

        $result = $service->handleMessage($conv, $hackerMsg);

        $this->assertSame('denied', $result['status']);
        $this->assertSame(0, AiAgentKnowledgeItem::query()->count());
        Queue::assertPushed(SendOutboundMessageJob::class, 1);
    }

    /**
     * CHỨC NĂNG: Kiểm tra trọn vẹn vòng lặp 0-LLM (`/help`, `/list`, `/reset`, `/xoa`)
     * và nhóm gọi LLM (`/qa`, `/guide`, `/rule`, `/sua`, `/test`, `@tag`) + Ingest hook.
     */
    public function test_end_to_end_nine_commands_and_mention_trainer(): void
    {
        Queue::fake([SendOutboundMessageJob::class]);
        ['channel' => $channel, 'conversation' => $conv] = $this->seedTrainingRoom();

        // Seed 2 tin trao đổi làm ngữ cảnh cho /qa đọc phía trên.
        $this->createMessage($conv, 'Em ơi tem vỡ 1000 con mình chốt giá bao nhiêu nhỉ?', 'owner_uid_2');
        $this->createMessage($conv, 'Chốt 350.000đ, miễn phí bế demi anh ơi.', 'owner_uid_1');

        // Mock CoreAiGatewayContract cho 5 lượt LLM: /qa, /guide, /rule, /sua, @tag mention.
        $gateway = Mockery::mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')
            ->times(5)
            ->andReturn(
                new AiStructuredResponse(
                    text: '',
                    data: [
                        'title_or_question' => 'In 1000 tem vỡ giá bao nhiêu?',
                        'condition_text'    => null,
                        'content_or_answer' => 'Tem vỡ 1000 con giá 350.000đ, miễn phí bế demi (SĐT khách 0912345678 cần che).',
                        'category'          => 'bao_gia',
                        'tags'              => ['tem vỡ', '1000 con', 'bế demi'],
                    ],
                    remoteModelId: 'gpt-4o-mini',
                    providerKey: 'openai',
                ),
                new AiStructuredResponse(
                    text: '',
                    data: [
                        'title_or_question' => 'Chuẩn font chữ in lụa',
                        'condition_text'    => null,
                        'content_or_answer' => 'Chữ in lụa dưới 6pt phải nhắc khách tăng size tránh bít mực.',
                        'category'          => 'thiet_ke',
                        'tags'              => ['in lụa', 'font 6pt'],
                    ],
                    remoteModelId: 'gpt-4o-mini',
                    providerKey: 'openai',
                ),
                new AiStructuredResponse(
                    text: '',
                    data: [
                        'title_or_question' => 'Không chốt ngày giao cứng',
                        'condition_text'    => 'Khách hỏi giao gấp',
                        'content_or_answer' => 'Luôn báo thời gian dự kiến 2-3 ngày sau khi duyệt file.',
                        'category'          => 'giao_hang',
                        'tags'              => ['giao gấp', 'thời gian'],
                    ],
                    remoteModelId: 'gpt-4o-mini',
                    providerKey: 'openai',
                ),
                new AiStructuredResponse(
                    text: '',
                    data: [
                        'title_or_question' => 'In 1000 tem vỡ giá bao nhiêu?',
                        'condition_text'    => null,
                        'content_or_answer' => 'Tem vỡ 1000 con giá 380.000đ (đã cập nhật).',
                    ],
                    remoteModelId: 'gpt-4o-mini',
                    providerKey: 'openai',
                ),
                new AiStructuredResponse(
                    text: 'Tôi trả lời vậy vì đang áp dụng mục #1 về giá tem vỡ 380.000đ. Anh có thể dùng /sua #1 để chỉnh lại.',
                    data: [],
                    remoteModelId: 'gpt-4o-mini',
                    providerKey: 'openai',
                ),
            );
        $this->app->instance(CoreAiGatewayContract::class, $gateway);

        // Seed Agent để chạy lệnh /test @tuvan.
        $provider = AiProvider::query()->create([
            'key'               => 'openai-train-test',
            'name'              => 'OpenAI Train',
            'kind'              => AiProvider::KIND_OFFICIAL,
            'driver'            => AiProvider::DRIVER_OPENAI,
            'base_url'          => 'https://api.openai.com/v1',
            'api_key_encrypted' => 'sk-test',
            'is_active'         => true,
        ]);
        $model = AiModel::query()->create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'gpt-4o-mini',
            'label'             => 'GPT-4o Mini',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);
        AiAgent::query()->create([
            'code'                           => 'omni_inbox.sales_consultant',
            'name'                           => 'Sales Consultant Test',
            'module_scope'                   => AiAgent::SCOPE_OMNI_INBOX,
            'ai_provider_id'                 => $provider->id,
            'ai_model_id'                    => $model->id,
            'system_prompt'                  => 'Bạn là trợ lý bán hàng.',
            'allowed_knowledge_domains_json' => ['chung_toan_shop', 'chuyen_mon_tu_van'],
            'is_active'                      => true,
        ]);

        $bridgeMock = Mockery::mock(LaravelAiProviderBridge::class);
        $bridgeMock->shouldReceive('lastRun')->andReturn(null);
        $bridgeMock->shouldReceive('promptAgent')
            ->once()
            ->andReturn(new AgentResponse(
                invocationId: 'inv-test-cmd',
                text: 'Dạ tem vỡ 1000 con giá 380.000đ ạ!',
                usage: new TextUsage(15, 10),
                meta: new Meta('openai-train-test', 'gpt-4o-mini'),
            ));
        $this->app->instance(LaravelAiProviderBridge::class, $bridgeMock);
        $this->app->forgetInstance(TrainingRoomService::class);

        /** @var TrainingRoomService $service */
        $service = app(TrainingRoomService::class);

        // 1. /help (0 LLM)
        $resHelp = $service->handleMessage($conv, $this->createMessage($conv, '/help'));
        $this->assertSame('ok', $resHelp['status']);
        $this->assertStringContainsString('/qa', $resHelp['reply']);

        // 2. /qa -> lưu DB với source_type = owner_training, is_approved = true & che SĐT.
        $resQa = $service->handleMessage($conv, $this->createMessage($conv, '/qa @tuvan Giá tem vỡ 1000 con 350k'));
        $qaId = (int) $resQa['item_id'];
        $qaItem = AiAgentKnowledgeItem::query()->findOrFail($qaId);
        $this->assertSame(KnowledgeDomain::ChuyenMonTuVan->value, $qaItem->knowledge_domain);
        $this->assertSame(KnowledgeType::Qa->value, $qaItem->knowledge_type);
        $this->assertSame(KnowledgeSourceType::OwnerTraining->value, $qaItem->source_type);
        $this->assertTrue($qaItem->is_approved);
        $this->assertStringContainsString('[SĐT]', $qaItem->content_or_answer);

        // 3. /guide
        $resGuide = $service->handleMessage($conv, $this->createMessage($conv, '/guide @thietke Chữ dưới 6pt báo khách phóng to'));
        $this->assertSame(KnowledgeDomain::ChuyenMonThietKe->value, AiAgentKnowledgeItem::query()->findOrFail($resGuide['item_id'])->knowledge_domain);

        // 4. /rule
        $resRule = $service->handleMessage($conv, $this->createMessage($conv, '/rule Không chốt giờ giao gấp cứng'));
        $this->assertSame(KnowledgeType::Rule->value, AiAgentKnowledgeItem::query()->findOrFail($resRule['item_id'])->knowledge_type);

        // 5. /sua #id
        $resEdit = $service->handleMessage($conv, $this->createMessage($conv, "/sua #{$qaId} Sửa giá thành 380k"));
        $this->assertSame('ok', $resEdit['status']);
        $this->assertStringContainsString('380.000đ', (string) $qaItem->fresh()->content_or_answer);

        // 6. /list (0 LLM)
        $resList = $service->handleMessage($conv, $this->createMessage($conv, '/list @tuvan'));
        $this->assertSame('ok', $resList['status']);
        $this->assertCount(1, $resList['items']);
        $this->assertStringContainsString("#{$qaId}", $resList['reply']);

        // 7. /reset (0 LLM) -> ghi training_reset_after_message_id
        $resetMsg = $this->createMessage($conv, '/reset');
        $resReset = $service->handleMessage($conv, $resetMsg);
        $this->assertSame((int) $resetMsg->id, (int) data_get($conv->fresh()->context_json, 'training_reset_after_message_id'));
        $this->assertSame('ok', $resReset['status']);

        // 8. /test @tuvan
        $resTest = $service->handleMessage($conv, $this->createMessage($conv, '/test @tuvan 1000 tem vỡ giá sao em?'));
        $this->assertSame('ok', $resTest['status']);
        $this->assertSame('omni_inbox.sales_consultant', $resTest['agent_code']);
        $this->assertStringContainsString('[TEST @omni_inbox.sales_consultant]', $resTest['reply']);

        // 9. @tag Bot (Trainer explain, 0 ghi DB)
        $beforeCount = AiAgentKnowledgeItem::query()->count();
        $resMention = $service->handleMessage($conv, $this->createMessage($conv, '@AI Sao vừa rồi báo 380k vậy?'));
        $this->assertSame('ok', $resMention['status']);
        $this->assertStringContainsString('[Trainer]', $resMention['reply']);
        $this->assertSame($beforeCount, AiAgentKnowledgeItem::query()->count());

        // 10. /xoa #id (0 LLM -> tắt duyệt is_approved = false)
        $resDel = $service->handleMessage($conv, $this->createMessage($conv, "/xoa #{$qaId}"));
        $this->assertSame('ok', $resDel['status']);
        $this->assertFalse((bool) $qaItem->fresh()->is_approved);
    }

    /**
     * CHỨC NĂNG: `InboundMessageIngestService` đẩy `ProcessTrainingCommandJob` khi gặp lệnh `/`
     * trong Phòng Train và không đẩy với tin chat thường.
     */
    public function test_ingest_dispatches_training_command_job_only_on_commands_or_mentions(): void
    {
        Queue::fake([ProcessTrainingCommandJob::class]);
        ['channel' => $channel, 'conversation' => $conv] = $this->seedTrainingRoom();

        /** @var InboundMessageIngestService $ingest */
        $ingest = app(InboundMessageIngestService::class);

        $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'group_train_cmd',
            externalMessageId: 'tr_casual_1',
            messageType: MessageType::Text->value,
            content: 'Chat bình thường không có lệnh',
            sentAt: CarbonImmutable::now(),
            isEcho: true,
            threadType: 'group',
            senderRole: 'owner',
            senderUid: 'owner_uid_1',
        ));
        Queue::assertNotPushed(ProcessTrainingCommandJob::class);

        $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'group_train_cmd',
            externalMessageId: 'tr_cmd_1',
            messageType: MessageType::Text->value,
            content: '/list',
            sentAt: CarbonImmutable::now()->addSecond(),
            isEcho: true,
            threadType: 'group',
            senderRole: 'owner',
            senderUid: 'owner_uid_1',
        ));
        Queue::assertPushed(ProcessTrainingCommandJob::class, 1);

        // Tin "ok" bình thường (không có `/`) -> không kích hoạt.
        $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'group_train_cmd',
            externalMessageId: 'tr_casual_ok',
            messageType: MessageType::Text->value,
            content: 'ok',
            sentAt: CarbonImmutable::now()->addSeconds(2),
            isEcho: true,
            threadType: 'group',
            senderRole: 'owner',
            senderUid: 'owner_uid_1',
        ));
        Queue::assertPushed(ProcessTrainingCommandJob::class, 1);

        // Lệnh `/ok` -> đẩy job duyệt.
        $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'group_train_cmd',
            externalMessageId: 'tr_cmd_ok',
            messageType: MessageType::Text->value,
            content: '/ok',
            sentAt: CarbonImmutable::now()->addSeconds(3),
            isEcho: true,
            threadType: 'group',
            senderRole: 'owner',
            senderUid: 'owner_uid_1',
        ));
        Queue::assertPushed(ProcessTrainingCommandJob::class, 2);

        // Tag đích danh Agent (@thietke) hoặc Reply tin Bot -> đẩy job.
        $botMsg = InboxMessage::query()->create([
            'conversation_id'     => $conv->id,
            'direction'           => MessageDirection::Outbound->value,
            'sender_type'         => MessageSenderType::AiAuto->value,
            'external_message_id' => 'bot_reply_999',
            'message_type'        => MessageType::Text->value,
            'content'             => 'Em gửi báo giá mẫu ạ.',
            'sent_at'             => now(),
        ]);

        $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'group_train_cmd',
            externalMessageId: 'tr_reply_bot',
            messageType: MessageType::Text->value,
            content: 'À em nên nói là dạ em nhận được tin nhắn nhé',
            sentAt: CarbonImmutable::now()->addSeconds(4),
            isEcho: true,
            threadType: 'group',
            senderRole: 'owner',
            senderUid: 'owner_uid_1',
            rawPayload: ['inbound_quote' => ['msg_id' => $botMsg->external_message_id]],
        ));
        Queue::assertPushed(ProcessTrainingCommandJob::class, 3);
    }

    /**
     * CHỨC NĂNG: Kiểm thử trọn vẹn luồng Train bằng ngôn ngữ tự nhiên qua `Modules\AiAgentStudio\Ai\Train`:
     * `@tag` hỏi thử -> Reply dạy thành bản nháp (`is_approved = false`) -> Reply sửa nháp (không trùng)
     * -> tin `"ok"` thường bị bỏ qua -> `/ok` duyệt áp dụng (`is_approved = true`) -> `/huy` xóa nháp khác.
     */
    public function test_natural_language_training_flow_with_reply_draft_refine_ok_and_cancel(): void
    {
        Queue::fake([SendOutboundMessageJob::class]);
        ['conversation' => $conv] = $this->seedTrainingRoom();

        $provider = AiProvider::query()->create([
            'key'               => 'openai-nat-train',
            'name'              => 'OpenAI Nat Train',
            'kind'              => AiProvider::KIND_OFFICIAL,
            'driver'            => AiProvider::DRIVER_OPENAI,
            'base_url'          => 'https://api.openai.com/v1',
            'api_key_encrypted' => 'sk-test',
            'is_active'         => true,
        ]);
        $model = AiModel::query()->create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'gpt-4o-mini',
            'label'             => 'GPT-4o Mini',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);
        AiAgent::query()->create([
            'code'                           => 'omni_inbox.sales_consultant',
            'name'                           => 'Sales Consultant',
            'module_scope'                   => AiAgent::SCOPE_OMNI_INBOX,
            'ai_provider_id'                 => $provider->id,
            'ai_model_id'                    => $model->id,
            'system_prompt'                  => 'Bạn là trợ lý tư vấn.',
            'allowed_knowledge_domains_json' => ['chung_toan_shop', 'chuyen_mon_tu_van'],
            'is_active'                      => true,
        ]);
        AiAgent::query()->create([
            'code'                           => 'visual_style.art_director',
            'name'                           => 'Art Director',
            'module_scope'                   => 'visual_style',
            'ai_provider_id'                 => $provider->id,
            'ai_model_id'                    => $model->id,
            'system_prompt'                  => 'Bạn là giám đốc thiết kế.',
            'allowed_knowledge_domains_json' => ['chuyen_mon_thiet_ke', 'chung_toan_shop'],
            'is_active'                      => true,
        ]);

        $bridgeMock = Mockery::mock(LaravelAiProviderBridge::class);
        $bridgeMock->shouldReceive('lastRun')->andReturn(null);
        $bridgeMock->shouldReceive('promptAgent')
            ->once()
            ->andReturn(new AgentResponse(
                invocationId: 'inv-nat-sim-1',
                text: 'Dạ chai 700ml bên em nhận in từ 500 chai ạ.',
                usage: new TextUsage(10, 12),
                meta: new Meta('openai-nat-train', 'gpt-4o-mini'),
            ));
        $this->app->instance(LaravelAiProviderBridge::class, $bridgeMock);

        $gateway = Mockery::mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')
            ->times(7)
            ->andReturn(
                // 1. Intent classify: @AI nếu khách hỏi in 700ml... -> simulate_consult
                new AiStructuredResponse(
                    text: '',
                    data: [
                        'intent'                      => 'simulate_consult',
                        'knowledge_type'              => null,
                        'knowledge_domain'            => 'chuyen_mon_tu_van',
                        'refines_pending_draft'       => false,
                        'simulated_customer_question' => 'In 700ml giá sao shop?',
                    ],
                    remoteModelId: 'gpt-4o-mini',
                    providerKey: 'openai',
                ),
                // 2. Intent classify: Reply dạy lại -> teach_or_correct
                new AiStructuredResponse(
                    text: '',
                    data: [
                        'intent'                => 'teach_or_correct',
                        'knowledge_type'        => 'qa',
                        'knowledge_domain'      => 'chuyen_mon_tu_van',
                        'refines_pending_draft' => false,
                    ],
                    remoteModelId: 'gpt-4o-mini',
                    providerKey: 'openai',
                ),
                // 3. Extract QA cho bản nháp đầu
                new AiStructuredResponse(
                    text: '',
                    data: [
                        'title_or_question' => 'Khách hỏi báo giá in 700ml',
                        'condition_text'    => null,
                        'content_or_answer' => 'Dạ em nhận được tin nhắn của anh/chị rồi ạ, anh/chị in số lượng bao nhiêu để em báo giá chi tiết nhé.',
                        'category'          => 'bao_gia',
                        'tags'              => ['700ml', 'báo giá'],
                    ],
                    remoteModelId: 'gpt-4o-mini',
                    providerKey: 'openai',
                ),
                // 4. Intent classify: Reply chỉnh sửa tiếp nháp -> teach_or_correct + refines_pending_draft
                new AiStructuredResponse(
                    text: '',
                    data: [
                        'intent'                => 'teach_or_correct',
                        'knowledge_type'        => 'qa',
                        'knowledge_domain'      => 'chuyen_mon_tu_van',
                        'refines_pending_draft' => true,
                    ],
                    remoteModelId: 'gpt-4o-mini',
                    providerKey: 'openai',
                ),
                // 5. Rewrite bản nháp hiện có
                new AiStructuredResponse(
                    text: '',
                    data: [
                        'title_or_question' => 'Khách hỏi báo giá in 700ml',
                        'condition_text'    => null,
                        'content_or_answer' => 'Dạ em nhận được tin nhắn của anh/chị rồi ạ, bên em nhận in tối thiểu 100 chai/ly 700ml ạ.',
                    ],
                    remoteModelId: 'gpt-4o-mini',
                    providerKey: 'openai',
                ),
                // 6. Intent classify: @thietke dạy quy chuẩn thiết kế mới -> teach_or_correct
                new AiStructuredResponse(
                    text: '',
                    data: [
                        'intent'                => 'teach_or_correct',
                        'knowledge_type'        => 'guideline',
                        'knowledge_domain'      => null,
                        'refines_pending_draft' => false,
                    ],
                    remoteModelId: 'gpt-4o-mini',
                    providerKey: 'openai',
                ),
                // 7. Extract guideline cho visual_style.art_director
                new AiStructuredResponse(
                    text: '',
                    data: [
                        'title_or_question' => 'Xuất file in hệ màu CMYK',
                        'condition_text'    => null,
                        'content_or_answer' => 'Luôn xuất file in hệ CMYK 300dpi.',
                        'category'          => 'thiet_ke',
                        'tags'              => ['CMYK', '300dpi'],
                    ],
                    remoteModelId: 'gpt-4o-mini',
                    providerKey: 'openai',
                ),
            );
        $this->app->instance(CoreAiGatewayContract::class, $gateway);
        $this->app->forgetInstance(TrainingRoomService::class);

        /** @var TrainingRoomService $service */
        $service = app(TrainingRoomService::class);

        // Bước 1: @AI hỏi thử -> mô phỏng trả lời, 0 ghi DB.
        $resSim = $service->handleMessage($conv, $this->createMessage($conv, '@AI Nếu khách hỏi in 700ml cần báo giá thì em trả lời ntn?'));
        $this->assertSame('ok', $resSim['status']);
        $this->assertSame('simulate_consult', $resSim['intent']);
        $this->assertStringContainsString('Thử trả lời', $resSim['reply']);
        $this->assertSame(0, AiAgentKnowledgeItem::query()->count());

        $botSimMsg = InboxMessage::query()
            ->where('conversation_id', $conv->id)
            ->where('sender_type', MessageSenderType::AiAuto->value)
            ->latest('id')
            ->firstOrFail();

        // Bước 2: Chủ shop Reply trực tiếp vào tin Bot (không cần @tag) -> tạo bản nháp chờ /ok.
        $teachMsg = InboxMessage::query()->create([
            'conversation_id'       => $conv->id,
            'direction'             => MessageDirection::Outbound->value,
            'sender_type'           => MessageSenderType::Staff->value,
            'reply_to_message_id'   => $botSimMsg->id,
            'message_type'          => MessageType::Text->value,
            'content'               => 'À em nên nói là: dạ em nhận được tin nhắn của anh/chị rồi ạ, anh/chị in số lượng bao nhiêu?',
            'platform_payload_json' => ['sender_uid' => 'owner_uid_1'],
            'sent_at'               => now(),
        ]);

        $resDraft = $service->handleMessage($conv, $teachMsg);
        $this->assertSame('ok', $resDraft['status']);
        $this->assertSame('teach_or_correct', $resDraft['intent']);
        $draftId = (int) $resDraft['item_id'];
        $this->assertGreaterThan(0, $draftId);
        $this->assertStringContainsString('/ok', $resDraft['reply']);

        $draft = AiAgentKnowledgeItem::query()->findOrFail($draftId);
        $this->assertFalse((bool) $draft->is_approved);
        $this->assertSame($draftId, (int) data_get($conv->fresh()->context_json, 'pending_training_draft.item_id'));

        $botDraftMsg = InboxMessage::query()
            ->where('conversation_id', $conv->id)
            ->where('sender_type', MessageSenderType::AiAuto->value)
            ->latest('id')
            ->firstOrFail();

        // Bước 3: Chủ shop Reply góp ý sửa tiếp -> cập nhật đúng $draftId, KHÔNG sinh thêm bản ghi trùng.
        $refineMsg = InboxMessage::query()->create([
            'conversation_id'       => $conv->id,
            'direction'             => MessageDirection::Outbound->value,
            'sender_type'           => MessageSenderType::Staff->value,
            'reply_to_message_id'   => $botDraftMsg->id,
            'message_type'          => MessageType::Text->value,
            'content'               => 'Bổ sung thêm bên em nhận tối thiểu 100 chai/ly nha',
            'platform_payload_json' => ['sender_uid' => 'owner_uid_1'],
            'sent_at'               => now(),
        ]);

        $resRefine = $service->handleMessage($conv, $refineMsg);
        $this->assertSame($draftId, (int) $resRefine['item_id']);
        $this->assertSame(1, AiAgentKnowledgeItem::query()->count());
        $this->assertFalse((bool) $draft->fresh()->is_approved);
        $this->assertStringContainsString('100 chai/ly', (string) $draft->fresh()->content_or_answer);

        // Bước 4: Tin "ok" thường bị bỏ qua, không tự duyệt.
        $resCasualOk = $service->handleMessage($conv, $this->createMessage($conv, 'ok'));
        $this->assertSame('ignored', $resCasualOk['status']);
        $this->assertFalse((bool) $draft->fresh()->is_approved);

        // Bước 5: Lệnh `/ok` -> duyệt chính thức & xóa pointer nháp.
        $resApprove = $service->handleMessage($conv, $this->createMessage($conv, '/ok'));
        $this->assertSame('ok', $resApprove['status']);
        $this->assertSame($draftId, (int) $resApprove['item_id']);
        $this->assertTrue((bool) $draft->fresh()->is_approved);
        $this->assertNull(data_get($conv->fresh()->context_json, 'pending_training_draft'));

        // Bước 6: Tag thẳng @thietke -> tự định tuyến domain chuyen_mon_thiet_ke, rồi dùng `/huy` xóa nháp.
        $resDesign = $service->handleMessage($conv, $this->createMessage($conv, '@thietke Nhớ xuất file in hệ màu CMYK 300dpi nhé'));
        $designDraftId = (int) $resDesign['item_id'];
        $this->assertSame('visual_style.art_director', $resDesign['agent_code']);
        $this->assertSame(KnowledgeDomain::ChuyenMonThietKe->value, AiAgentKnowledgeItem::query()->findOrFail($designDraftId)->knowledge_domain);

        $resCancel = $service->handleMessage($conv, $this->createMessage($conv, '/huy'));
        $this->assertSame('ok', $resCancel['status']);
        $this->assertNull(AiAgentKnowledgeItem::query()->find($designDraftId));
        $this->assertNull(data_get($conv->fresh()->context_json, 'pending_training_draft'));
    }
}
