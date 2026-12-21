<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiAgentStudio\Ai\Tools\SearchStudioKnowledgeTool;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeType;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\OmniInbox\Ai\Rules\SalesPolicyRule;
use Modules\OmniInbox\DTOs\AgentRuleContextDto;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Settings\OmniInboxSettings;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử T1.8 & T1.9 — cầu nối OmniInbox sang Kho
 * Tri thức chung `AiAgentStudio` (`ai_agent_knowledge_items`).
 * =====================================================================
 *
 * Xác minh:
 * - `SearchStudioKnowledgeTool` đọc trực tiếp từ `StudioKnowledgeRepositoryContract`
 *   theo phạm vi domain hợp lệ (`chung_toan_shop`, `chuyen_mon_tu_van`) và không
 *   bao giờ lộ `noi_bo_quan_ly`.
 * - `QaExampleController` đọc/ghi/duyệt/bỏ duyệt/xóa trực tiếp bản ghi
 *   `ai_agent_knowledge_items` (kể cả khi ID khác bảng `inbox_qa_examples`) và
 *   trả nguyên vẹn cấu trúc JSON cho `OmniChatContextLearningTab.vue`.
 * - `SalesConsultantPreset` đồng bộ `allowed_knowledge_domains_json` qua
 *   `AgentPresetSyncService`.
 * =====================================================================
 */
class OmniInboxStudioKnowledgeBridgeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: `SearchStudioKnowledgeTool` tìm thấy tri thức mới trong `ai_agent_knowledge_items`
     * kể cả khi không tồn tại bản ghi trong `inbox_qa_examples`, và chặn domain nội bộ.
     */
    public function test_search_studio_knowledge_tool_reads_studio_knowledge_and_blocks_internal_domain(): void
    {
        /** @var StudioKnowledgeRepositoryContract $studioRepo */
        $studioRepo = app(StudioKnowledgeRepositoryContract::class);

        $consultItem = $studioRepo->upsertKnowledge([
            'knowledge_domain'  => KnowledgeDomain::ChuyenMonTuVan->value,
            'knowledge_type'    => KnowledgeType::Qa->value,
            'title_or_question' => 'In hộp cứng nam châm tối thiểu bao nhiêu hộp?',
            'content_or_answer' => 'Hộp cứng nam châm nhận từ 100 hộp, hỗ trợ làm mẫu thử.',
            'tags'              => ['hộp cứng', 'nam châm'],
            'is_approved'       => true,
        ], anonymize: false);

        $studioRepo->upsertKnowledge([
            'knowledge_domain'  => KnowledgeDomain::NoiBoQuanLy->value,
            'knowledge_type'    => KnowledgeType::Guideline->value,
            'title_or_question' => 'Chiết khấu tối đa nội bộ hộp cứng nam châm',
            'content_or_answer' => 'Không được giảm quá 15% giá vốn hộp cứng nam châm.',
            'is_approved'       => true,
        ], anonymize: false);

        $ctx = new AgentExecutionContext(variables: [
            'allowed_knowledge_domains' => [
                KnowledgeDomain::ChungToanShop->value,
                KnowledgeDomain::ChuyenMonTuVan->value,
            ],
        ]);
        $tool = new SearchStudioKnowledgeTool();
        $res = json_decode($tool->execute(['query' => 'hộp cứng nam châm', 'limit' => 5], $ctx), true);

        $this->assertTrue($res['ok']);
        $this->assertSame(1, $res['count']);
        $this->assertCount(1, $res['items']);
        $this->assertSame($consultItem->id, $res['items'][0]['id']);
        $this->assertSame('Hộp cứng nam châm nhận từ 100 hộp, hỗ trợ làm mẫu thử.', $res['items'][0]['content_or_answer']);
    }

    /**
     * CHỨC NĂNG: `QaExampleController` thao tác trực tiếp trên `ai_agent_knowledge_items`
     * kể cả bản ghi có sẵn trong Studio (không cần bản ghi `inbox_qa_examples` khớp ID).
     */
    public function test_qa_example_controller_operates_on_studio_knowledge_items_directly(): void
    {
        $admin = User::query()->create([
            'name'     => 'Bridge Admin',
            'email'    => 'bridge-admin@example.test',
            'password' => Hash::make('secret123'),
        ]);
        $headers = ['Authorization' => 'Bearer ' . $admin->createToken('t')->plainTextToken];

        $channel = InboxChannel::query()->create([
            'code'                => 'bridge_ch_1',
            'name'                => 'Kênh Bridge',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => 'bridge_ext_1',
            'status'              => ChannelStatus::Active->value,
            'ai_mode'             => ConversationAiMode::AiAuto->value,
            'settings_json'       => [],
        ]);
        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'bridge_u1',
            'display_name'     => 'Chị Hoa',
        ]);
        $conv = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'last_message_at'  => now(),
        ]);

        // Tạo trực tiếp mục tri thức Studio gắn với hội thoại (ID = 1, không có trong inbox_qa_examples).
        $studioItem = AiAgentKnowledgeItem::query()->create([
            'knowledge_domain'  => KnowledgeDomain::ChungToanShop->value,
            'knowledge_type'    => KnowledgeType::Qa->value,
            'source_type'       => 'studio_lab',
            'title_or_question' => 'Thời gian thiết kế hộp giấy mất bao lâu?',
            'content_or_answer' => 'Thiết kế mất 1-2 ngày làm việc.',
            'tags_json'         => ['thiết kế'],
            'source_module'     => 'omni_inbox',
            'source_ref_type'   => 'inbox_conversation',
            'source_ref_id'     => $conv->id,
            'channel_scope_id'  => $channel->id,
            'is_approved'       => false,
        ]);

        $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/qa-examples", $headers)
            ->assertOk()
            ->assertJsonPath('data.counts.all', 1)
            ->assertJsonPath('data.counts.pending', 1)
            ->assertJsonPath('data.items.0.id', $studioItem->id)
            ->assertJsonPath('data.items.0.customer_question', 'Thời gian thiết kế hộp giấy mất bao lâu?');

        $this->patchJson("/api/v1/admin/omni-inbox/qa-examples/{$studioItem->id}", [
            'staff_answer' => 'Thiết kế demo 24h, duyệt xong 2 ngày giao.',
            'category'     => 'thiết_kế',
        ], $headers)->assertOk()
            ->assertJsonPath('data.staff_answer', 'Thiết kế demo 24h, duyệt xong 2 ngày giao.')
            ->assertJsonPath('data.category', 'thiết_kế');

        $this->postJson("/api/v1/admin/omni-inbox/qa-examples/{$studioItem->id}/approve", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.is_approved', true);
        $this->assertTrue((bool) $studioItem->fresh()->is_approved);

        $this->postJson("/api/v1/admin/omni-inbox/qa-examples/{$studioItem->id}/unapprove", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.is_approved', false);
        $this->assertFalse((bool) $studioItem->fresh()->is_approved);

        $this->deleteJson("/api/v1/admin/omni-inbox/qa-examples/{$studioItem->id}", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.id', $studioItem->id);
        $this->assertNull(AiAgentKnowledgeItem::query()->find($studioItem->id));
    }

    /**
     * CHỨC NĂNG: `SalesConsultantPreset` tự động đồng bộ `allowed_knowledge_domains_json`
     * = `['chung_toan_shop', 'chuyen_mon_tu_van']` qua `AgentPresetSyncService`.
     */
    public function test_sales_consultant_preset_syncs_default_allowed_knowledge_domains(): void
    {
        /** @var AgentPresetSyncService $syncService */
        $syncService = app(AgentPresetSyncService::class);
        $agent = $syncService->syncOne(new SalesConsultantPreset());

        $this->assertSame(
            ['chung_toan_shop', 'chuyen_mon_tu_van'],
            $agent->allowedKnowledgeDomains()
        );
        $this->assertSame(
            ['chung_toan_shop', 'chuyen_mon_tu_van'],
            $agent->allowed_knowledge_domains_json
        );
    }

    /**
     * CHỨC NĂNG: Kiểm tra T2.2 — `SalesPolicyRule` tự bỏ qua chỉ dẫn/kịch bản
     * đã có trong Kho Tri thức Studio (`knowledge_type = 'rule'`) để tránh nhắc lặp 2 lần.
     */
    public function test_t2_2_sales_policy_rule_deduplicates_studio_injected_rules(): void
    {
        $this->artisan('migrate', ['--path' => 'Modules/OmniInbox/database/settings', '--realpath' => true]);

        /** @var OmniInboxSettings $settings */
        $settings = app(OmniInboxSettings::class);
        $settings->global_sales_instructions = 'Luôn hỏi số lượng in và kích thước trước khi báo giá.';
        $settings->special_case_scenarios = [
            [
                'title'     => 'Khách cần gấp',
                'condition' => 'Khách hỏi giao trong ngày',
                'guidance'  => 'Báo rõ thời gian sản xuất tiêu chuẩn và gợi ý gói ưu tiên.',
                'is_active' => true,
            ],
            [
                'title'     => 'Khách hỏi chiết khấu sỉ',
                'condition' => 'Đơn từ 5.000 cái trở lên',
                'guidance'  => 'Chuyển nhân viên kinh doanh báo giá sỉ riêng.',
                'is_active' => true,
            ],
        ];
        $settings->save();

        /** @var StudioKnowledgeRepositoryContract $studioRepo */
        $studioRepo = app(StudioKnowledgeRepositoryContract::class);
        // Rule 1 trùng với global_sales_instructions, Rule 2 trùng tiêu đề/nội dung "Khách cần gấp".
        $studioRepo->upsertKnowledge([
            'knowledge_domain'  => KnowledgeDomain::ChungToanShop->value,
            'knowledge_type'    => KnowledgeType::Rule->value,
            'title_or_question' => 'Quy tắc báo giá theo quy cách',
            'content_or_answer' => 'Luôn hỏi số lượng in và kích thước trước khi báo giá.',
            'is_approved'       => true,
        ], anonymize: false);

        $studioRepo->upsertKnowledge([
            'knowledge_domain'  => KnowledgeDomain::ChuyenMonTuVan->value,
            'knowledge_type'    => KnowledgeType::Rule->value,
            'title_or_question' => 'Khách cần gấp',
            'condition_text'    => 'Khách hỏi giao trong ngày',
            'content_or_answer' => 'Báo rõ thời gian sản xuất tiêu chuẩn và gợi ý gói ưu tiên.',
            'is_approved'       => true,
        ], anonymize: false);

        $channel = InboxChannel::query()->create([
            'code'                => 'dedupe_ch_1',
            'name'                => 'Kênh Dedupe',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => 'dedupe_ext_1',
            'status'              => ChannelStatus::Active->value,
            'ai_mode'             => ConversationAiMode::AiAuto->value,
            'settings_json'       => [],
        ]);
        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'dedupe_u1',
            'display_name'     => 'Anh Nam',
        ]);
        $conv = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'last_message_at'  => now(),
        ]);

        $ctx = new AgentRuleContextDto(
            channel: $channel,
            conversation: $conv,
            windowBundle: [
                'seen'   => collect(),
                'unseen' => collect(),
                'all'    => collect(),
                'meta'   => [],
            ],
            analysisOnly: false,
            isGroup: false,
            isFirstOutboundReply: true,
        );

        /** @var SalesPolicyRule $policyRule */
        $policyRule = app(SalesPolicyRule::class);
        $rendered = (string) $policyRule->render($ctx);

        // 2 rule đã có trên Studio bị loại trùng; chỉ còn lại "Khách hỏi chiết khấu sỉ".
        $this->assertStringNotContainsString('Luôn hỏi số lượng in và kích thước trước khi báo giá.', $rendered);
        $this->assertStringNotContainsString('Khách cần gấp', $rendered);
        $this->assertStringContainsString('Khách hỏi chiết khấu sỉ', $rendered);
    }
}
