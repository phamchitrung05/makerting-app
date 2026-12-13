<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\Core\Registries\SlugRegistry;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\CoreAi\Models\AiRun;
use Modules\Identity\Registries\PermissionRegistry;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 1 & Task 2 — nền tảng `Modules/AiAgentStudio`.
 * =====================================================================
 *
 * Xác minh:
 * - Module `AiAgentStudio` khởi động đúng, đăng ký `PermissionRegistry`
 *   (`agent.view`, `agent.create`, `agent.manage`, `agent.execute`) và
 *   `SlugRegistry` (`ai_agent` → `AiAgent::class`).
 * - 2 bảng `ai_agents` và `ai_agent_executions` migrate & rollback sạch.
 * - Model `AiAgent` (HasSlug, scopes, casts, cascade) và `AiAgentExecution`
 *   (UUID PK, vòng đời queued/running/completed/failed) hoạt động đúng.
 * =====================================================================
 */
class AiAgentStudioFoundationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Kiểm tra service provider đăng ký config, SlugRegistry và PermissionRegistry.
     */
    public function test_module_registers_config_slug_and_permissions(): void
    {
        $this->assertSame('AiAgentStudio', config('aiagentstudio.name'));
        $this->assertSame(6, config('aiagentstudio.default_max_steps'));

        /** @var PermissionRegistry $permissions */
        $permissions = app(PermissionRegistry::class);
        $modules = $permissions->all();

        $this->assertArrayHasKey('aiagentstudio', $modules);
        $this->assertSame(
            ['agent.view', 'agent.create', 'agent.manage', 'agent.execute'],
            array_keys($modules['aiagentstudio']['permissions'])
        );

        /** @var SlugRegistry $slugs */
        $slugs = app(SlugRegistry::class);
        $this->assertSame(AiAgent::class, $slugs->resolve('ai_agent'));
    }

    /**
     * CHỨC NĂNG: Kiểm tra bảng `ai_agents` và `ai_agent_executions` có đủ cột,
     * model `AiAgent` tự tạo slug và model `AiAgentExecution` theo dõi đúng vòng đời.
     */
    public function test_ai_agent_and_execution_models_work_with_slug_and_lifecycle(): void
    {
        $this->assertTrue(Schema::hasTable('ai_agents'));
        $this->assertTrue(Schema::hasTable('ai_agent_executions'));

        /** @var CredentialVault $vault */
        $vault = app(CredentialVault::class);
        $provider = AiProvider::create([
            'key' => 'openai-studio-test',
            'name' => 'OpenAI Test',
            'kind' => AiProvider::KIND_OFFICIAL,
            'driver' => AiProvider::DRIVER_OPENAI,
            'base_url' => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-test'),
            'is_active' => true,
        ]);

        $model = AiModel::create([
            'ai_provider_id' => $provider->id,
            'remote_model_id' => 'gpt-4o-mini',
            'label' => 'GPT-4o Mini',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_TOOL_CALLING],
            'is_enabled' => true,
            'is_available' => true,
        ]);

        $agent = AiAgent::create([
            'code' => 'writing.article_composer',
            'name' => 'Trợ lý Viết Bài SEO',
            'module_scope' => AiAgent::SCOPE_WRITING_STYLE,
            'description' => 'Viết bài chuẩn DNA và tự tạo ảnh minh họa.',
            'system_prompt' => 'Bạn là biên tập viên SEO chuyên nghiệp.',
            'ai_provider_id' => $provider->id,
            'ai_model_id' => $model->id,
            'temperature' => 0.45,
            'max_steps' => 8,
            'max_tokens' => 4096,
            'enabled_tools_json' => ['visual_style.list', 'visual_style.generate_image', 'visual_style.list'],
            'output_schema_json' => ['title' => ['type' => 'string']],
            'is_system' => true,
            'is_active' => true,
            'version' => 1,
        ]);

        $this->assertSame('tro-ly-viet-bai-seo', $agent->slug_text);
        $this->assertSame(['visual_style.list', 'visual_style.generate_image'], $agent->enabledTools());
        $this->assertTrue($agent->hasStructuredOutput());
        $this->assertSame($provider->id, $agent->provider?->id);
        $this->assertSame($model->id, $agent->model?->id);
        $this->assertSame(1, AiAgent::query()->active()->forModule(AiAgent::SCOPE_WRITING_STYLE)->count());

        $aiRun = AiRun::create([
            'id' => (string) Str::uuid(),
            'session_id' => (string) Str::uuid(),
            'module' => 'ai_agent_studio',
            'operation' => 'run_agent',
            'status' => 'ready',
            'progress' => 100,
            'input_json' => ['prompt' => 'Viết bài'],
        ]);

        $execution = AiAgentExecution::create([
            'ai_agent_id' => $agent->id,
            'conversation_id' => (string) Str::uuid(),
            'status' => AiAgentExecution::STATUS_QUEUED,
            'input_summary' => 'Viết bài blog về AI marketing',
        ]);

        $this->assertNotEmpty($execution->id);
        $this->assertTrue($execution->markRunning());
        $this->assertSame(AiAgentExecution::STATUS_RUNNING, $execution->status);
        $this->assertNotNull($execution->started_at);

        $this->assertTrue($execution->markCompleted(
            outputText: 'Nội dung hoàn chỉnh',
            outputData: ['title' => 'AI Marketing 2026'],
            toolTrace: [['tool' => 'visual_style.generate_image', 'status' => 'ok']],
            aiRunId: $aiRun->id,
        ));

        $execution->refresh();
        $this->assertSame(AiAgentExecution::STATUS_COMPLETED, $execution->status);
        $this->assertSame($aiRun->id, $execution->aiRun?->id);
        $this->assertSame('Nội dung hoàn chỉnh', $execution->output_text);
        $this->assertSame('AI Marketing 2026', $execution->output_data_json['title']);
        $this->assertNotNull($execution->completed_at);

        // Kiểm tra nhánh failed.
        $failedExec = AiAgentExecution::create([
            'ai_agent_id' => $agent->id,
            'status' => AiAgentExecution::STATUS_RUNNING,
            'input_summary' => 'Test fail',
        ]);
        $failedExec->markFailed('max_steps_exceeded', 'Vượt quá giới hạn bước gọi Tool.');
        $failedExec->refresh();
        $this->assertSame(AiAgentExecution::STATUS_FAILED, $failedExec->status);
        $this->assertSame('max_steps_exceeded', $failedExec->error_code);

        // Xóa Agent phải xóa cascade executions & dọn slugs.
        $agent->delete();
        $this->assertSame(0, AiAgentExecution::query()->where('ai_agent_id', $agent->id)->count());
    }

    /**
     * CHỨC NĂNG: Kiểm tra rollback & migrate lại riêng 2 migration của `AiAgentStudio` sạch sẽ.
     */
    public function test_migrations_can_rollback_and_reapply_cleanly(): void
    {
        $migrationPath = 'Modules/AiAgentStudio/database/migrations';

        Artisan::call('migrate:rollback', [
            '--path' => $migrationPath,
            '--force' => true,
        ]);

        $this->assertFalse(Schema::hasTable('ai_agent_executions'));
        $this->assertFalse(Schema::hasTable('ai_agents'));

        Artisan::call('migrate', [
            '--path' => $migrationPath,
            '--force' => true,
        ]);

        $this->assertTrue(Schema::hasTable('ai_agents'));
        $this->assertTrue(Schema::hasTable('ai_agent_executions'));
        $this->assertTrue(Schema::hasTable('ai_agent_knowledge_items'));
        $this->assertTrue(Schema::hasColumn('ai_agents', 'allowed_knowledge_domains_json'));
    }

    /**
     * CHỨC NĂNG: Kiểm tra T1.2 & T1.3 — cột `allowed_knowledge_domains_json` trên `ai_agents`
     * và migration backfill zero-downtime từ `inbox_qa_examples` sang `ai_agent_knowledge_items` (idempotent).
     */
    public function test_backfill_migration_copies_inbox_qa_examples_idempotently(): void
    {
        $this->assertTrue(Schema::hasColumn('ai_agents', 'allowed_knowledge_domains_json'));
        $this->assertTrue(Schema::hasTable('ai_agent_knowledge_items'));
        // Bảng cũ inbox_qa_examples đã được drop sau khi chuyển sang ai_agent_knowledge_items.
        $this->assertFalse(Schema::hasTable('inbox_qa_examples'));

        $dropMigration = require base_path('Modules/OmniInbox/database/migrations/2026_12_18_000001_drop_inbox_qa_examples_table.php');
        $dropMigration->down();
        $this->assertTrue(Schema::hasTable('inbox_qa_examples'));

        $channelId = \Illuminate\Support\Facades\DB::table('inbox_channels')->insertGetId([
            'code'                => 'backfill-ch-1',
            'name'                => 'Kênh Backfill Test',
            'platform'            => 'zalo_personal',
            'external_channel_id' => 'backfill-ext-1',
            'status'              => 'active',
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        $contactId = \Illuminate\Support\Facades\DB::table('inbox_contacts')->insertGetId([
            'inbox_channel_id' => $channelId,
            'platform'         => 'zalo_personal',
            'external_user_id' => 'backfill-usr-1',
            'display_name'     => 'Khách Backfill',
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $convId = \Illuminate\Support\Facades\DB::table('inbox_conversations')->insertGetId([
            'inbox_channel_id' => $channelId,
            'inbox_contact_id' => $contactId,
            'ai_mode'          => 'ai_auto',
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $approvedAt = now()->subDay()->startOfSecond();
        $createdAt = now()->subDays(2)->startOfSecond();

        \Illuminate\Support\Facades\DB::table('inbox_qa_examples')->insert([
            [
                'inbox_channel_id'       => $channelId,
                'source_conversation_id' => $convId,
                'source_type'            => 'draft_edit',
                'category'               => 'bao_gia',
                'customer_question'      => 'In 500 hộp giấy giá bao nhiêu?',
                'ai_original_answer'     => 'Giá tùy kích thước ạ.',
                'staff_answer'           => 'Hộp Ivory 500 cái khoảng 1.850đ/hộp bạn nhé.',
                'tags_json'              => json_encode(['hộp giấy', '500 cái'], JSON_UNESCAPED_UNICODE),
                'is_approved'            => true,
                'usage_count'            => 7,
                'approved_by'            => 1,
                'approved_at'            => $approvedAt,
                'created_at'             => $createdAt,
                'updated_at'             => $createdAt,
            ],
            [
                'inbox_channel_id'       => null,
                'source_conversation_id' => null,
                'source_type'            => 'manual',
                'category'               => 'giao_hang',
                'customer_question'      => 'Có giao tỉnh không?',
                'ai_original_answer'     => null,
                'staff_answer'           => 'Bên mình ship toàn quốc qua chành xe và GHTK ạ.',
                'tags_json'              => null,
                'is_approved'            => false,
                'usage_count'            => 0,
                'approved_by'            => null,
                'approved_at'            => null,
                'created_at'             => $createdAt,
                'updated_at'             => $createdAt,
            ],
        ]);

        $migration = require base_path('Modules/AiAgentStudio/database/migrations/2026_12_16_000003_backfill_inbox_qa_examples_to_studio_knowledge.php');
        $migration->up();

        // Chạy lại lần 2 để kiểm chứng idempotent — không được tạo trùng dòng.
        $migration->up();

        $rows = \Illuminate\Support\Facades\DB::table('ai_agent_knowledge_items')->orderBy('id')->get();
        $this->assertCount(2, $rows);

        $first = $rows[0];
        $this->assertSame('chung_toan_shop', $first->knowledge_domain);
        $this->assertSame('qa', $first->knowledge_type);
        $this->assertSame('draft_edit', $first->source_type);
        $this->assertSame('omni_inbox', $first->source_module);
        $this->assertSame('inbox_conversation', $first->source_ref_type);
        $this->assertSame($convId, (int) $first->source_ref_id);
        $this->assertSame($channelId, (int) $first->channel_scope_id);
        $this->assertTrue((bool) $first->is_approved);
        $this->assertSame(7, (int) $first->usage_count);
        $this->assertSame(1, (int) $first->approved_by);

        $second = $rows[1];
        $this->assertNull($second->source_ref_type);
        $this->assertNull($second->source_ref_id);
        $this->assertNull($second->channel_scope_id);
        $this->assertFalse((bool) $second->is_approved);

        // Migration xóa bảng chạy xong sẽ dọn sạch inbox_qa_examples mà vẫn giữ nguyên dữ liệu đã backfill.
        $dropMigration->up();
        $this->assertFalse(Schema::hasTable('inbox_qa_examples'));
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('ai_agent_knowledge_items')->count());
    }
}
