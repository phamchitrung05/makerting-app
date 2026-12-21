<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Ai\Tools\SearchStudioKnowledgeTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Ai\Learning\ApprovedQaRepository;
use Modules\OmniInbox\Ai\Learning\PiiAnonymizer;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Bước 1 của tầng `Modules\OmniInbox\Ai\Learning\*`
 * (bảng `inbox_qa_examples`, `PiiAnonymizer`, `ApprovedQaRepository`,
 * và tích hợp `SearchStudioKnowledgeTool`).
 * =====================================================================
 */
class OmniInboxAiLearningFoundationTest extends TestCase
{
    use RefreshDatabase;

    private function createChannel(string $suffix): InboxChannel
    {
        return InboxChannel::query()->create([
            'code'                => "learn_ch_{$suffix}",
            'name'                => "Kênh Learn {$suffix}",
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => "learn_ext_{$suffix}",
            'status'              => ChannelStatus::Active->value,
            'ai_mode'             => ConversationAiMode::AiAuto->value,
            'settings_json'       => [],
        ]);
    }

    public function test_pii_anonymizer_masks_sensitive_data_without_corrupting_prices(): void
    {
        $channel = $this->createChannel('pii');
        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'pii_u1',
            'display_name'     => 'Chị Minh Anh',
            'phone'            => '0909123456',
            'email'            => 'minhanh@gmail.com',
            'address'          => '45 Nguyễn Huệ, Quận 1, TP.HCM',
        ]);

        /** @var PiiAnonymizer $anonymizer */
        $anonymizer = app(PiiAnonymizer::class);

        $raw = 'Dạ Chị Minh Anh ơi, 500 hộp Ivory giá 1.250.000đ nhé, Minh Anh gọi 0909 123 456 hoặc +84 912-345-678, gửi file qua minhanh@gmail.com, giao về 45 Nguyễn Huệ, Quận 1, TP.HCM, xem thêm zalo.me/0909123456.';
        $masked = $anonymizer->anonymize($raw, $contact);

        $this->assertStringNotContainsString('Minh Anh', $masked);
        $this->assertStringNotContainsString('0909 123 456', $masked);
        $this->assertStringNotContainsString('912-345-678', $masked);
        $this->assertStringNotContainsString('minhanh@gmail.com', $masked);
        $this->assertStringNotContainsString('45 Nguyễn Huệ', $masked);
        $this->assertStringNotContainsString('zalo.me/', $masked);

        $this->assertStringContainsString('500 hộp Ivory giá 1.250.000đ', $masked);
        $this->assertStringContainsString(PiiAnonymizer::TOKEN_NAME, $masked);
        $this->assertStringContainsString(PiiAnonymizer::TOKEN_PHONE, $masked);
        $this->assertStringContainsString(PiiAnonymizer::TOKEN_EMAIL, $masked);
        $this->assertStringContainsString(PiiAnonymizer::TOKEN_ADDRESS, $masked);
        $this->assertStringContainsString(PiiAnonymizer::TOKEN_PROFILE_LINK, $masked);
    }

    public function test_repository_creates_anonymizes_approves_and_ranks_qa_examples(): void
    {
        $channelA = $this->createChannel('a');
        $channelB = $this->createChannel('b');

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channelA->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'repo_u1',
            'display_name'     => 'Anh Tuấn',
            'phone'            => '0988777666',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channelA->id,
            'inbox_contact_id' => $contact->id,
            'ai_mode'          => ConversationAiMode::AiAuto->value,
        ]);

        $approver = User::query()->create([
            'name'     => 'QA Approver',
            'email'    => 'qa-approver@example.test',
            'password' => Hash::make('secret123'),
        ]);

        /** @var ApprovedQaRepository $repo */
        $repo = app(ApprovedQaRepository::class);

        // 1. Mẫu chưa duyệt (kèm SĐT để kiểm tra tự ẩn danh).
        $pending = $repo->createExample([
            'inbox_channel_id'       => $channelA->id,
            'source_conversation_id' => $conversation->id,
            'source_type'            => QaExampleSourceType::DraftEdit->value,
            'category'               => 'bao_gia',
            'customer_question'      => 'In 500 hộp giấy Ivory bao nhiêu tiền, gọi Anh Tuấn 0988777666',
            'staff_answer'           => 'Hộp giấy Ivory 350gsm 500 cái giá 4.500đ/hộp, miễn phí thiết kế.',
            'tags_json'              => ['hộp giấy', 'ivory', 'báo giá'],
            'is_approved'            => false,
        ], $contact);

        $this->assertFalse(Schema::hasTable('inbox_qa_examples'));
        $this->assertFalse($pending->is_approved);
        $this->assertStringNotContainsString('0988777666', $pending->title_or_question);
        $this->assertStringNotContainsString('Anh Tuấn', $pending->title_or_question);
        $this->assertCount(1, $repo->forConversation($conversation->id));
        $this->assertSame([], $repo->searchApproved('bao gia hop giay ivory', 5, $channelA->id));

        // 2. Mẫu thuộc kênh B (đã duyệt) -> không được xuất hiện khi tìm cho kênh A.
        $repo->createExample([
            'inbox_channel_id'  => $channelB->id,
            'source_type'       => QaExampleSourceType::Manual->value,
            'category'          => 'bao_gia',
            'customer_question' => 'In hộp giấy Ivory kênh B',
            'staff_answer'      => 'Giá riêng kênh B.',
            'is_approved'       => true,
        ]);

        // 3. Duyệt mẫu kênh A -> tìm không dấu vẫn ra và tự tăng usage_count.
        $repo->approve($pending, $approver->id);

        $matches = $repo->searchApproved('bao gia hop giay ivory', 5, $channelA->id);
        $this->assertCount(1, $matches);
        $this->assertSame($pending->id, $matches[0]['id']);
        $this->assertSame('bao_gia', $matches[0]['category']);
        $this->assertSame(1, $pending->fresh()->usage_count);

        // 4. Bỏ duyệt -> không còn xuất hiện trong kết quả duyệt.
        $repo->unapprove($pending);
        $this->assertSame([], $repo->searchApproved('bao gia hop giay ivory', 5, $channelA->id));
    }

    public function test_search_studio_knowledge_tool_returns_only_approved_items_and_skips_unapproved_conversations(): void
    {
        $channel = $this->createChannel('tool');
        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'tool_u1',
            'display_name'     => 'Chị Hằng',
            'phone'            => '0933444555',
        ]);

        $wonConv = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'outcome'          => ConversationOutcome::Won->value,
            'last_message_at'  => now(),
        ]);

        InboxMessage::query()->create([
            'conversation_id' => $wonConv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'In tem nhãn decal số lượng 1000 con, SĐT Chị Hằng là 0933444555',
            'delivery_status' => MessageDeliveryStatus::Sent->value,
            'sent_at'         => now()->subMinutes(5),
        ]);

        InboxMessage::query()->create([
            'conversation_id' => $wonConv->id,
            'direction'       => MessageDirection::Outbound->value,
            'sender_type'     => MessageSenderType::Staff->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Dạ Chị Hằng, tem nhãn decal 1000 con giá 350.000đ giao trong 2 ngày ạ.',
            'delivery_status' => MessageDeliveryStatus::Sent->value,
            'sent_at'         => now()->subMinutes(4),
        ]);

        $ctx = new AgentExecutionContext(variables: [
            'inbox_channel_id' => $channel->id,
            'allowed_knowledge_domains' => [
                KnowledgeDomain::ChungToanShop->value,
                KnowledgeDomain::ChuyenMonTuVan->value,
            ],
        ]);
        $tool = new SearchStudioKnowledgeTool();

        // Chưa có tri thức đã duyệt -> KHÔNG fallback đọc hội thoại won/resolved chưa duyệt.
        $emptyJson = json_decode($tool->execute(['query' => 'tem nhãn decal'], $ctx), true);
        $this->assertTrue($emptyJson['ok']);
        $this->assertSame(0, $emptyJson['count']);
        $this->assertSame([], $emptyJson['items']);

        // Khi đã có mẫu được duyệt trong ai_agent_knowledge_items -> trả về đúng mẫu đã duyệt.
        /** @var ApprovedQaRepository $repo */
        $repo = app(ApprovedQaRepository::class);
        $repo->createExample([
            'inbox_channel_id'  => null,
            'source_type'       => QaExampleSourceType::OwnerShadow->value,
            'category'          => 'tem_nhan',
            'customer_question' => 'Báo giá in tem nhãn decal cán màng',
            'staff_answer'      => 'Tem nhãn decal 1000 con 350.000đ, miễn phí bế demi.',
            'tags_json'         => ['tem nhãn', 'decal'],
            'is_approved'       => true,
        ]);

        $approvedJson = json_decode($tool->execute(['query' => 'tem nhãn decal'], $ctx), true);
        $this->assertTrue($approvedJson['ok']);
        $this->assertSame(1, $approvedJson['count']);
        $this->assertCount(1, $approvedJson['items']);
        $this->assertSame('owner_shadow', $approvedJson['items'][0]['source_type']);
    }
}
