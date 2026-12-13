<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Enums\KnowledgeType;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử HTTP Admin API Kho Tri thức chung (T2.3)
 * cho `Modules/AiAgentStudio`.
 * =====================================================================
 *
 * Kiểm chứng:
 * - Xác thực `401` & phân quyền Spatie `403` (`agent.view`, `agent.create`, `agent.manage`).
 * - Endpoint `/knowledge/options`, CRUD `/knowledge`, lọc đa chiều, duyệt 1 chạm
 *   (`approve`/`unapprove`), tắt mềm `?soft=1` & xóa cứng.
 * - `StoreAiAgentRequest`, `UpdateAiAgentRequest`, `AiAgentResource` & `agents/options`
 *   hỗ trợ `allowed_knowledge_domains_json` và validate domain hợp lệ.
 * =====================================================================
 */
class AiAgentKnowledgeHttpTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/admin/ai-agent-studio';

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['agent.view', 'agent.create', 'agent.manage', 'agent.execute'] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    /**
     * @param  list<string>  $perms
     */
    private function admin(array $perms): User
    {
        $u = User::create([
            'name'     => 'Studio Knowledge Admin',
            'email'    => 'knowledge_' . uniqid() . '@makerting.local',
            'password' => Hash::make('secret12345'),
        ]);

        if ($perms !== []) {
            $u->givePermissionTo($perms);
        }

        return $u;
    }

    /**
     * @return array<string, string>
     */
    private function authHeader(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('knowledge-http')->plainTextToken];
    }

    /**
     * CHỨC NĂNG: Kiểm tra 401 và 403 trên các endpoint Kho Tri thức.
     */
    public function test_knowledge_endpoints_enforce_authentication_and_permissions(): void
    {
        $this->getJson(self::BASE . '/knowledge')->assertUnauthorized();
        $this->getJson(self::BASE . '/knowledge/options')->assertUnauthorized();

        $viewer = $this->admin(['agent.view']);
        $headers = $this->authHeader($viewer);

        $this->getJson(self::BASE . '/knowledge', $headers)->assertOk();
        $this->getJson(self::BASE . '/knowledge/options', $headers)->assertOk();
        $this->postJson(self::BASE . '/knowledge', [
            'knowledge_domain'  => KnowledgeDomain::ChungToanShop->value,
            'knowledge_type'    => KnowledgeType::Qa->value,
            'title_or_question' => 'Test',
            'content_or_answer' => 'Test answer',
        ], $headers)->assertForbidden();
    }

    /**
     * CHỨC NĂNG: Kiểm tra CRUD, lọc đa chiều, options, approve/unapprove & soft/hard delete cho `/knowledge`.
     */
    public function test_knowledge_crud_filters_options_and_approve_lifecycle(): void
    {
        $creator = $this->admin(['agent.view', 'agent.create', 'agent.manage']);
        $headers = $this->authHeader($creator);

        // 1. Validate dữ liệu sai domain/type -> 422.
        $this->postJson(self::BASE . '/knowledge', [
            'knowledge_domain'  => 'sai_domain',
            'knowledge_type'    => 'sai_loai',
            'title_or_question' => 'Test',
            'content_or_answer' => 'Test',
        ], $headers)->assertUnprocessable();

        // 2. Tạo mới mục tri thức (có ẩn danh SĐT mặc định khi anonymize không truyền).
        $createRes = $this->postJson(self::BASE . '/knowledge', [
            'knowledge_domain'  => KnowledgeDomain::ChuyenMonThietKe->value,
            'knowledge_type'    => KnowledgeType::Guideline->value,
            'source_type'       => KnowledgeSourceType::StudioLab->value,
            'category'          => 'Xuất file',
            'title_or_question' => 'Chuẩn xuất file PDF in offset',
            'condition_text'    => 'Mọi đơn hàng in offset',
            'content_or_answer' => 'Hệ màu CMYK 300dpi, gọi anh Tùng 0912345678.',
            'tags_json'         => ['CMYK', 'offset'],
            'is_approved'       => false,
        ], $headers)->assertCreated();

        $itemId = (int) $createRes->json('data.id');
        $this->assertSame(KnowledgeDomain::ChuyenMonThietKe->value, $createRes->json('data.knowledge_domain'));
        $this->assertStringContainsString('[SĐT]', (string) $createRes->json('data.content_or_answer'));
        $this->assertFalse((bool) $createRes->json('data.is_approved'));

        // Tạo thêm mục thứ 2 thuộc domain khác để test filter.
        $this->postJson(self::BASE . '/knowledge', [
            'knowledge_domain'  => KnowledgeDomain::ChungToanShop->value,
            'knowledge_type'    => KnowledgeType::Rule->value,
            'source_type'       => KnowledgeSourceType::Manual->value,
            'title_or_question' => 'Hotline hỗ trợ khách',
            'content_or_answer' => 'Hotline CSKH: 0909888777.',
            'is_approved'       => true,
            'anonymize'         => false,
        ], $headers)->assertCreated()
            ->assertJsonPath('data.content_or_answer', 'Hotline CSKH: 0909888777.');

        // 3. Kiểm tra /knowledge/options trả đủ metadata & summary.
        $this->getJson(self::BASE . '/knowledge/options', $headers)
            ->assertOk()
            ->assertJsonCount(4, 'data.domains')
            ->assertJsonCount(3, 'data.types')
            ->assertJsonPath('data.summary.total', 2)
            ->assertJsonPath('data.summary.approved', 1)
            ->assertJsonPath('data.summary.pending', 1);

        // 4. Lọc đa chiều trên index.
        $this->getJson(self::BASE . '/knowledge?knowledge_domain=chuyen_mon_thiet_ke&knowledge_type=guideline&search=CMYK', $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $itemId);

        // 5. Show, Update, Approve, Unapprove, Soft Delete & Hard Delete.
        $this->getJson(self::BASE . "/knowledge/{$itemId}", $headers)
            ->assertOk()
            ->assertJsonPath('data.id', $itemId);

        $this->patchJson(self::BASE . "/knowledge/{$itemId}", [
            'content_or_answer' => 'Hệ màu CMYK 300dpi, tràn lề 2mm.',
            'tags_json'         => ['CMYK', 'bleed'],
        ], $headers)->assertOk()
            ->assertJsonPath('data.content_or_answer', 'Hệ màu CMYK 300dpi, tràn lề 2mm.')
            ->assertJsonPath('data.tags_json', ['CMYK', 'bleed']);

        $this->postJson(self::BASE . "/knowledge/{$itemId}/approve", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.is_approved', true);
        $this->assertTrue((bool) AiAgentKnowledgeItem::query()->find($itemId)?->is_approved);

        $this->deleteJson(self::BASE . "/knowledge/{$itemId}?soft=1", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.hard_deleted', false);
        $this->assertFalse((bool) AiAgentKnowledgeItem::query()->find($itemId)?->is_approved);

        $this->postJson(self::BASE . "/knowledge/{$itemId}/approve", [], $headers)->assertOk();
        $this->postJson(self::BASE . "/knowledge/{$itemId}/unapprove", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.is_approved', false);

        $this->deleteJson(self::BASE . "/knowledge/{$itemId}", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.hard_deleted', true);
        $this->assertNull(AiAgentKnowledgeItem::query()->find($itemId));
    }

    /**
     * CHỨC NĂNG: `agents/options`, `store`, `update`, `duplicate` nhận, validate & trả về `allowed_knowledge_domains_json`.
     */
    public function test_agent_endpoints_support_allowed_knowledge_domains(): void
    {
        $manager = $this->admin(['agent.view', 'agent.create', 'agent.manage']);
        $headers = $this->authHeader($manager);

        $this->getJson(self::BASE . '/agents/options', $headers)
            ->assertOk()
            ->assertJsonCount(4, 'data.knowledge_domains');

        // Từ chối domain không hợp lệ khi tạo Agent.
        $this->postJson(self::BASE . '/agents', [
            'code'                           => 'test.invalid_domain_agent',
            'name'                           => 'Invalid Domain',
            'system_prompt'                  => 'Prompt',
            'allowed_knowledge_domains_json' => ['khong_ton_tai'],
        ], $headers)->assertUnprocessable();

        // Tạo Agent với đa domain + cập nhật + nhân bản giữ nguyên cấu hình domain.
        $createRes = $this->postJson(self::BASE . '/agents', [
            'code'                           => 'test.multi_domain_agent',
            'name'                           => 'Multi Domain Agent',
            'module_scope'                   => 'omni_inbox',
            'system_prompt'                  => 'Prompt tư vấn',
            'allowed_knowledge_domains_json' => [
                KnowledgeDomain::ChungToanShop->value,
                KnowledgeDomain::ChuyenMonTuVan->value,
                KnowledgeDomain::ChungToanShop->value,
            ],
        ], $headers)->assertCreated()
            ->assertJsonPath('data.allowed_knowledge_domains_json', ['chung_toan_shop', 'chuyen_mon_tu_van']);

        $agentId = (int) $createRes->json('data.id');

        $this->putJson(self::BASE . "/agents/{$agentId}", [
            'allowed_knowledge_domains_json' => [KnowledgeDomain::ChuyenMonThietKe->value],
        ], $headers)->assertOk()
            ->assertJsonPath('data.allowed_knowledge_domains_json', ['chuyen_mon_thiet_ke']);

        $this->postJson(self::BASE . "/agents/{$agentId}/duplicate", [], $headers)
            ->assertCreated()
            ->assertJsonPath('data.allowed_knowledge_domains_json', ['chuyen_mon_thiet_ke']);
    }
}
