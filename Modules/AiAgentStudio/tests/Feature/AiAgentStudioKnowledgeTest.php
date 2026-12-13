<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\AiAgentStudio\Agents\DynamicStudioAgent;
use Modules\AiAgentStudio\Ai\Tools\SaveStudioKnowledgeTool;
use Modules\AiAgentStudio\Ai\Tools\SearchStudioKnowledgeTool;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Enums\KnowledgeType;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiAgentStudio\Services\StudioKnowledgeRepository;
use Modules\AiAgentStudio\Services\StudioPiiAnonymizer;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\CoreAi\Services\LaravelAiProviderBridge;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử T1.4, T1.5 và T1.6 cho Kho Tri thức chung
 * `Modules/AiAgentStudio`.
 * =====================================================================
 *
 * Xác minh:
 * - Enums, Model scopes (`AiAgentKnowledgeItem`) và `AiAgent::allowedKnowledgeDomains()`.
 * - DI binding `StudioKnowledgeRepositoryContract` + `StudioPiiAnonymizer` (giữ giá tiền VNĐ).
 * - Phân vùng SQL theo `knowledge_domain`, chấm điểm có/không dấu, `activeRulesForDomains`,
 *   CRUD (`upsertKnowledge`, `updateById`, `deleteOrDisableById`, `listRecent`, `forSourceRef`).
 * - Tool `studio.search_knowledge` khóa domain & `studio.save_knowledge` chặn cứng ngoài ngữ cảnh training.
 * =====================================================================
 */
class AiAgentStudioKnowledgeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Kiểm tra T1.4 — Enums, Model `AiAgentKnowledgeItem` scopes và `AiAgent::allowedKnowledgeDomains()`.
     */
    public function test_t1_4_enums_model_scopes_and_agent_allowed_domains(): void
    {
        $this->assertSame(
            ['chung_toan_shop', 'chuyen_mon_tu_van', 'chuyen_mon_thiet_ke', 'noi_bo_quan_ly'],
            KnowledgeDomain::values()
        );
        $this->assertSame(['qa', 'guideline', 'rule'], KnowledgeType::values());
        $this->assertContains('studio_lab', KnowledgeSourceType::values());

        $provider = AiProvider::query()->create([
            'key' => 'openai-knowledge-test',
            'name' => 'OpenAI Test',
            'kind' => AiProvider::KIND_OFFICIAL,
            'driver' => AiProvider::DRIVER_OPENAI,
            'base_url' => 'https://api.openai.com/v1',
            'api_key_encrypted' => 'sk-test',
            'is_active' => true,
        ]);
        $model = AiModel::query()->create([
            'ai_provider_id' => $provider->id,
            'remote_model_id' => 'gpt-4o-mini',
            'label' => 'GPT-4o Mini',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION],
            'is_enabled' => true,
            'is_available' => true,
        ]);

        // Mặc định khi chưa cấu hình domain -> fallback về ['chung_toan_shop'].
        $defaultAgent = AiAgent::query()->create([
            'code' => 'test.default_domain',
            'name' => 'Default Domain Agent',
            'module_scope' => AiAgent::SCOPE_OMNI_INBOX,
            'ai_provider_id' => $provider->id,
            'ai_model_id' => $model->id,
            'system_prompt' => 'Test prompt',
            'is_active' => true,
        ]);
        $this->assertSame([KnowledgeDomain::ChungToanShop->value], $defaultAgent->allowedKnowledgeDomains());

        // Khi cấu hình lẫn phần tử rỗng & trùng -> lọc sạch & bỏ trùng.
        $scopedAgent = AiAgent::query()->create([
            'code' => 'test.scoped_domain',
            'name' => 'Scoped Domain Agent',
            'module_scope' => AiAgent::SCOPE_OMNI_INBOX,
            'ai_provider_id' => $provider->id,
            'ai_model_id' => $model->id,
            'system_prompt' => 'Test prompt',
            'allowed_knowledge_domains_json' => ['chuyen_mon_tu_van', '', 'chung_toan_shop', 'chuyen_mon_tu_van'],
            'is_active' => true,
        ]);
        $this->assertSame(['chuyen_mon_tu_van', 'chung_toan_shop'], $scopedAgent->allowedKnowledgeDomains());

        $item = AiAgentKnowledgeItem::query()->create([
            'knowledge_domain' => KnowledgeDomain::ChuyenMonTuVan->value,
            'knowledge_type' => KnowledgeType::Qa->value,
            'source_type' => KnowledgeSourceType::Manual->value,
            'title_or_question' => 'In tem vỡ tối thiểu bao nhiêu?',
            'content_or_answer' => 'Bên em nhận từ 500 tem ạ.',
            'tags_json' => [' tem vỡ ', 'MOQ', 'tem vỡ'],
            'is_approved' => true,
        ]);
        $this->assertSame(['tem vỡ', 'MOQ'], $item->normalizedTags());
        $this->assertCount(1, AiAgentKnowledgeItem::query()->approved()->forDomains(['chuyen_mon_tu_van'])->ofType('qa')->get());
        $this->assertCount(0, AiAgentKnowledgeItem::query()->forDomains([])->get());
    }

    /**
     * CHỨC NĂNG: Kiểm tra T1.5 — `StudioPiiAnonymizer` ẩn danh PII nhưng giữ nguyên giá tiền VNĐ.
     */
    public function test_t1_5_pii_anonymizer_masks_sensitive_data_without_breaking_prices(): void
    {
        /** @var StudioPiiAnonymizer $anonymizer */
        $anonymizer = app(StudioPiiAnonymizer::class);

        $raw = 'Chị Minh Anh (SĐT 0912.345.678, email minhanh@example.com, https://zalo.me/0912345678, địa chỉ 123 Nguyễn Trãi, Q.1) đặt 1.000 tem giá 500.000đ và cọc 1.200.000 VNĐ.';
        $clean = $anonymizer->anonymize($raw, [
            'display_name' => 'Chị Minh Anh',
            'address' => '123 Nguyễn Trãi, Q.1',
            'phone' => '0912345678',
            'email' => 'minhanh@example.com',
        ]);

        $this->assertStringNotContainsString('0912.345.678', $clean);
        $this->assertStringNotContainsString('minhanh@example.com', $clean);
        $this->assertStringNotContainsString('zalo.me', $clean);
        $this->assertStringNotContainsString('123 Nguyễn Trãi, Q.1', $clean);
        $this->assertStringNotContainsString('Minh Anh', $clean);
        $this->assertStringContainsString('[SĐT]', $clean);
        $this->assertStringContainsString('[EMAIL]', $clean);
        $this->assertStringContainsString('[LINK CÁ NHÂN]', $clean);
        $this->assertStringContainsString('[ĐỊA CHỈ]', $clean);
        $this->assertStringContainsString('[TÊN KHÁCH]', $clean);
        $this->assertStringContainsString('500.000đ', $clean);
        $this->assertStringContainsString('1.200.000', $clean);
    }

    /**
     * CHỨC NĂNG: Kiểm tra T1.5 — Repository khóa domain SQL, lọc loại/kênh, hỗ trợ không dấu & CRUD.
     */
    public function test_t1_5_repository_domain_isolation_search_rules_and_crud(): void
    {
        $repo = app(StudioKnowledgeRepositoryContract::class);
        $this->assertInstanceOf(StudioKnowledgeRepository::class, $repo);

        // Tạo 1 mục chung, 1 mục tư vấn riêng kênh 9, 1 mục nội bộ bảo mật, 1 mục chưa duyệt, và 1 rule.
        $qaShop = $repo->upsertKnowledge([
            'knowledge_domain' => KnowledgeDomain::ChungToanShop->value,
            'knowledge_type' => KnowledgeType::Qa->value,
            'title_or_question' => 'Thời gian giao hàng in tem vỡ là bao lâu?',
            'content_or_answer' => 'Thường 2-3 ngày làm việc sau khi duyệt file.',
            'tags' => ['giao hàng', 'tem vỡ'],
            'is_approved' => true,
        ], anonymize: false);

        $qaChannel9 = $repo->upsertKnowledge([
            'knowledge_domain' => KnowledgeDomain::ChuyenMonTuVan->value,
            'knowledge_type' => KnowledgeType::Guideline->value,
            'title_or_question' => 'Báo giá in tem vỡ nhanh kênh Zalo',
            'content_or_answer' => 'Ưu tiên gửi bảng giá gói nhanh kèm mẫu đã in.',
            'channel_scope_id' => 9,
            'is_approved' => true,
        ], anonymize: false);

        $internalSecret = $repo->upsertKnowledge([
            'knowledge_domain' => KnowledgeDomain::NoiBoQuanLy->value,
            'knowledge_type' => KnowledgeType::Guideline->value,
            'title_or_question' => 'Biên lợi nhuận tối thiểu in tem vỡ nội bộ',
            'content_or_answer' => 'Giá vốn tem vỡ nội bộ tuyệt mật 25%.',
            'is_approved' => true,
        ], anonymize: false);

        $repo->upsertKnowledge([
            'knowledge_domain' => KnowledgeDomain::ChungToanShop->value,
            'knowledge_type' => KnowledgeType::Qa->value,
            'title_or_question' => 'Tem vỡ chưa duyệt',
            'content_or_answer' => 'Không được trả về khi chưa duyệt.',
            'is_approved' => false,
        ], anonymize: false);

        $ruleConsult = $repo->upsertKnowledge([
            'knowledge_domain' => KnowledgeDomain::ChuyenMonTuVan->value,
            'knowledge_type' => KnowledgeType::Rule->value,
            'title_or_question' => 'Quy tắc không hứa ngày giao cố định khi chưa chốt file',
            'condition_text' => 'Khách hỏi chốt giờ nhận hàng gấp',
            'content_or_answer' => 'Luôn nói thời gian dự kiến 2-3 ngày sau khi duyệt thiết kế.',
            'is_approved' => true,
        ], anonymize: false);

        // 1. Agent chỉ có domain chung_toan_shop không bao giờ thấy noi_bo_quan_ly hay rule.
        $resChung = $repo->searchForDomains(
            query: 'tem vo',
            domains: [KnowledgeDomain::ChungToanShop->value],
            types: ['qa', 'guideline'],
            limit: 5,
        );
        $this->assertCount(1, $resChung);
        $this->assertSame($qaShop->id, $resChung[0]['id']);
        $this->assertSame(1, $qaShop->fresh()->usage_count);

        // 2. Agent tư vấn ở kênh 9 thấy cả chung và channel_scope_id = 9, vẫn không thấy noi_bo_quan_ly.
        $resConsult = $repo->searchForDomains(
            query: 'in tem vỡ',
            domains: [KnowledgeDomain::ChungToanShop->value, KnowledgeDomain::ChuyenMonTuVan->value],
            types: ['qa', 'guideline'],
            limit: 5,
            channelScopeId: 9,
        );
        $ids = array_column($resConsult, 'id');
        $this->assertContains($qaShop->id, $ids);
        $this->assertContains($qaChannel9->id, $ids);
        $this->assertNotContains($internalSecret->id, $ids);

        // 3. Kênh 10 không thấy mục khóa riêng cho channel_scope_id = 9.
        $resConsultCh10 = $repo->searchForDomains(
            query: 'in tem vỡ',
            domains: [KnowledgeDomain::ChuyenMonTuVan->value],
            types: ['guideline'],
            limit: 5,
            channelScopeId: 10,
        );
        $this->assertCount(0, $resConsultCh10);

        // 4. activeRulesForDomains trả đúng rule theo domain.
        $rules = $repo->activeRulesForDomains([KnowledgeDomain::ChuyenMonTuVan->value]);
        $this->assertCount(1, $rules);
        $this->assertSame($ruleConsult->id, $rules[0]['id']);

        // 5. Upsert theo source_ref, updateById, listRecent, forSourceRef, unapprove, approve, deleteOrDisableById.
        $synced1 = $repo->upsertKnowledge([
            'upsert_by_source_ref' => true,
            'knowledge_domain' => KnowledgeDomain::ChungToanShop->value,
            'knowledge_type' => KnowledgeType::Qa->value,
            'source_type' => KnowledgeSourceType::OwnerTraining->value,
            'source_module' => 'omniinbox',
            'source_ref_type' => 'inbox_qa_example',
            'source_ref_id' => 77,
            'title_or_question' => 'Khách hỏi phí ship',
            'content_or_answer' => 'Đơn 500k freeship.',
            'is_approved' => true,
        ], anonymize: false);

        $synced2 = $repo->upsertKnowledge([
            'upsert_by_source_ref' => true,
            'knowledge_domain' => KnowledgeDomain::ChungToanShop->value,
            'knowledge_type' => KnowledgeType::Qa->value,
            'source_type' => KnowledgeSourceType::OwnerTraining->value,
            'source_module' => 'omniinbox',
            'source_ref_type' => 'inbox_qa_example',
            'source_ref_id' => 77,
            'title_or_question' => 'Khách hỏi phí ship mới',
            'content_or_answer' => 'Đơn từ 400k freeship toàn quốc.',
            'is_approved' => true,
        ], anonymize: false);

        $this->assertSame($synced1->id, $synced2->id);
        $this->assertSame('Đơn từ 400k freeship toàn quốc.', $synced2->content_or_answer);
        $this->assertCount(1, $repo->forSourceRef('omniinbox', 'inbox_qa_example', 77));

        $updated = $repo->updateById($synced2->id, ['category' => 'Vận chuyển'], anonymize: false);
        $this->assertSame('Vận chuyển', $updated?->category);

        $recent = $repo->listRecent(['domains' => [KnowledgeDomain::ChungToanShop->value], 'is_approved' => true]);
        $this->assertGreaterThanOrEqual(2, count($recent));

        $repo->unapprove($synced2->id);
        $this->assertFalse((bool) $repo->findById($synced2->id)?->is_approved);

        $repo->approve($synced2->id, 1);
        $this->assertTrue((bool) $repo->findById($synced2->id)?->is_approved);

        $repo->deleteOrDisableById($synced2->id, hardDelete: false);
        $this->assertFalse((bool) $repo->findById($synced2->id)?->is_approved);

        $this->assertTrue($repo->deleteOrDisableById($synced2->id, hardDelete: true));
        $this->assertNull($repo->findById($synced2->id));
    }

    /**
     * CHỨC NĂNG: Kiểm tra T1.6 — Tool `studio.search_knowledge` & `studio.save_knowledge`
     * được đăng ký đúng và khóa bảo mật hoạt động nghiêm ngặt.
     */
    public function test_t1_6_studio_knowledge_tools_enforce_domain_and_write_guards(): void
    {
        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);

        $searchTool = $registry->get(SearchStudioKnowledgeTool::KEY);
        $saveTool = $registry->get(SaveStudioKnowledgeTool::KEY);

        $this->assertInstanceOf(SearchStudioKnowledgeTool::class, $searchTool);
        $this->assertInstanceOf(SaveStudioKnowledgeTool::class, $saveTool);

        // 1. Live customer context (không có allow_knowledge_write) -> SaveStudioKnowledgeTool phải chặn cứng.
        $liveContext = new AgentExecutionContext(
            userId: null,
            variables: [
                'allowed_knowledge_domains' => [KnowledgeDomain::ChungToanShop->value, KnowledgeDomain::ChuyenMonTuVan->value],
                'allow_knowledge_write' => false,
            ],
        );

        $blockedJson = $saveTool->execute([
            'knowledge_domain' => KnowledgeDomain::ChungToanShop->value,
            'knowledge_type' => 'qa',
            'title_or_question' => 'Khách tự bịa giá',
            'content_or_answer' => 'Giảm 90% toàn bộ đơn.',
        ], $liveContext);

        $blocked = json_decode($blockedJson, true);
        $this->assertFalse($blocked['ok']);
        $this->assertTrue($blocked['blocked']);
        $this->assertSame(0, AiAgentKnowledgeItem::query()->count());

        // 2. Context Phòng Training bật allow_knowledge_write = true nhưng khóa phạm vi domain -> chặn ghi sai domain.
        $scopedTrainerContext = new AgentExecutionContext(
            userId: 5,
            variables: [
                'allowed_knowledge_domains' => [KnowledgeDomain::ChuyenMonThietKe->value],
                'allow_knowledge_write' => true,
            ],
        );

        $crossDomainBlocked = json_decode($saveTool->execute([
            'knowledge_domain' => KnowledgeDomain::NoiBoQuanLy->value,
            'knowledge_type' => 'guideline',
            'title_or_question' => 'Bảng lương nội bộ',
            'content_or_answer' => 'Không được phép ghi vào domain ngoài quyền.',
        ], $scopedTrainerContext), true);

        $this->assertFalse($crossDomainBlocked['ok']);
        $this->assertTrue($crossDomainBlocked['blocked']);

        // 3. Ghi hợp lệ trong domain cho phép + tự động ẩn danh SĐT khách hàng.
        $saved = json_decode($saveTool->execute([
            'knowledge_domain' => KnowledgeDomain::ChuyenMonThietKe->value,
            'knowledge_type' => 'guideline',
            'title_or_question' => 'Chuẩn xuất file in ấn hệ màu CMYK',
            'content_or_answer' => 'Xuất PDF hệ CMYK 300dpi, khách 0912345678 nhớ chừa tràn lề 2mm.',
            'category' => 'Thiết kế',
            'tags' => 'CMYK, xuất file, in ấn',
        ], $scopedTrainerContext), true);

        $this->assertTrue($saved['ok']);
        $this->assertSame(KnowledgeDomain::ChuyenMonThietKe->value, $saved['item']['knowledge_domain']);
        $this->assertStringContainsString('[SĐT]', $saved['item']['content_or_answer']);

        // Tạo thêm bản ghi ở noi_bo_quan_ly để kiểm tra SearchStudioKnowledgeTool không làm lộ.
        AiAgentKnowledgeItem::query()->create([
            'knowledge_domain' => KnowledgeDomain::NoiBoQuanLy->value,
            'knowledge_type' => KnowledgeType::Guideline->value,
            'source_type' => KnowledgeSourceType::Manual->value,
            'title_or_question' => 'Quy trình CMYK nội bộ quản lý',
            'content_or_answer' => 'Chi phí thiết kế nội bộ 50.000đ.',
            'is_approved' => true,
        ]);

        $searchRes = json_decode($searchTool->execute([
            'query' => 'CMYK',
            'types' => 'guideline',
            'limit' => 5,
        ], $scopedTrainerContext), true);

        $this->assertTrue($searchRes['ok']);
        $this->assertSame(1, $searchRes['count']);
        $this->assertSame(KnowledgeDomain::ChuyenMonThietKe->value, $searchRes['items'][0]['knowledge_domain']);
    }

    /**
     * CHỨC NĂNG: Kiểm tra T2.1 — `AgentStudioRunner` tự bơm `agent_code`, `allowed_knowledge_domains`
     * và `DynamicStudioAgent::instructions()` tự tiêm `rule` đúng domain, giới hạn ký tự chống phình token.
     */
    public function test_t2_1_runner_and_dynamic_agent_inject_domains_and_rules_without_leak(): void
    {
        $provider = AiProvider::query()->create([
            'key' => 'openai-t21-test',
            'name' => 'OpenAI T21',
            'kind' => AiProvider::KIND_OFFICIAL,
            'driver' => AiProvider::DRIVER_OPENAI,
            'base_url' => 'https://api.openai.com/v1',
            'api_key_encrypted' => 'sk-test',
            'is_active' => true,
        ]);
        $model = AiModel::query()->create([
            'ai_provider_id' => $provider->id,
            'remote_model_id' => 'gpt-4o-mini',
            'label' => 'GPT-4o Mini',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION],
            'is_enabled' => true,
            'is_available' => true,
        ]);

        $designAgent = AiAgent::query()->create([
            'code' => 'visual_style.art_director_t21',
            'name' => 'Art Director T21',
            'module_scope' => AiAgent::SCOPE_VISUAL_STYLE,
            'ai_provider_id' => $provider->id,
            'ai_model_id' => $model->id,
            'system_prompt' => 'Bạn là giám đốc mỹ thuật.',
            'allowed_knowledge_domains_json' => [
                KnowledgeDomain::ChungToanShop->value,
                KnowledgeDomain::ChuyenMonThietKe->value,
            ],
            'is_active' => true,
        ]);

        /** @var StudioKnowledgeRepositoryContract $repo */
        $repo = app(StudioKnowledgeRepositoryContract::class);

        $repo->upsertKnowledge([
            'knowledge_domain' => KnowledgeDomain::ChungToanShop->value,
            'knowledge_type' => KnowledgeType::Rule->value,
            'title_or_question' => 'Giữ đúng nhận diện thương hiệu',
            'condition_text' => 'Mọi ấn phẩm khách hàng',
            'content_or_answer' => 'Luôn dùng bảng màu chủ đạo của thương hiệu và tránh font khó đọc.',
            'is_approved' => true,
        ], anonymize: false);

        $repo->upsertKnowledge([
            'knowledge_domain' => KnowledgeDomain::ChuyenMonThietKe->value,
            'knowledge_type' => KnowledgeType::Rule->value,
            'title_or_question' => 'Chuẩn tràn lề in ấn',
            'content_or_answer' => 'Mọi file in phải chừa bleed 2mm.',
            'is_approved' => true,
        ], anonymize: false);

        // Rule nội bộ & rule chưa duyệt không bao giờ được lọt vào prompt Art Director.
        $repo->upsertKnowledge([
            'knowledge_domain' => KnowledgeDomain::NoiBoQuanLy->value,
            'knowledge_type' => KnowledgeType::Rule->value,
            'title_or_question' => 'Luật nội bộ bí mật',
            'content_or_answer' => 'TUYỆT MẬT: không chia sẻ chiết khấu 30%.',
            'is_approved' => true,
        ], anonymize: false);

        $repo->upsertKnowledge([
            'knowledge_domain' => KnowledgeDomain::ChuyenMonThietKe->value,
            'knowledge_type' => KnowledgeType::Rule->value,
            'title_or_question' => 'Rule nháp chưa duyệt',
            'content_or_answer' => 'KHÔNG ĐƯỢC XUẤT HIỆN.',
            'is_approved' => false,
        ], anonymize: false);

        $capturedInstructions = null;
        $bridgeMock = \Mockery::mock(LaravelAiProviderBridge::class);
        $bridgeMock->shouldReceive('lastRun')->andReturn(null);
        $bridgeMock->shouldReceive('promptAgent')
            ->once()
            ->withArgs(function (DynamicStudioAgent $sdkAgent) use (&$capturedInstructions): bool {
                $capturedInstructions = (string) $sdkAgent->instructions();

                return true;
            })
            ->andReturn(new \Laravel\Ai\Responses\AgentResponse(
                invocationId: 'inv-t21',
                text: 'Đã hoàn thành thiết kế.',
                usage: new \Laravel\Ai\Responses\Data\TextUsage(10, 5),
                meta: new \Laravel\Ai\Responses\Data\Meta('openai-t21-test', 'gpt-4o-mini'),
            ));

        $this->app->instance(LaravelAiProviderBridge::class, $bridgeMock);
        // Khởi tạo lại singleton Runner với bridge đã mock.
        $this->app->forgetInstance(AgentStudioRunner::class);

        /** @var AgentStudioRunner $runner */
        $runner = app(AgentStudioRunner::class);
        $runner->runSync(new AgentRunInputDto(
            agentCodeOrId: $designAgent->code,
            prompt: 'Hãy thiết kế tem nhãn mới',
            // Cố tình truyền domain nội bộ trái phép để kiểm tra Runner tự chặn & thu hẹp lại đúng quyền Agent.
            context: new AgentExecutionContext(variables: [
                'allowed_knowledge_domains' => [KnowledgeDomain::NoiBoQuanLy->value, KnowledgeDomain::ChuyenMonThietKe->value],
            ]),
        ));

        $this->assertNotNull($capturedInstructions);
        $this->assertStringContainsString('Bạn là giám đốc mỹ thuật.', $capturedInstructions);
        $this->assertStringContainsString('### Nguyên tắc & Kịch bản vận hành', $capturedInstructions);
        $this->assertStringContainsString('Chuẩn tràn lề in ấn', $capturedInstructions);
        $this->assertStringContainsString('visual_style.art_director_t21', $capturedInstructions);
        $this->assertStringNotContainsString('TUYỆT MẬT', $capturedInstructions);
        $this->assertStringNotContainsString('KHÔNG ĐƯỢC XUẤT HIỆN', $capturedInstructions);
        $this->assertStringNotContainsString('noi_bo_quan_ly', $capturedInstructions);
    }
}
