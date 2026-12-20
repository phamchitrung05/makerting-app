<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Ai\Tools\LoadSkill;
use Laravel\Ai\Tools\Request as ToolRequest;
use Modules\AiAgentStudio\Agents\DynamicStudioAgent;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\StudioSkillContract;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử hệ thống Skills dùng chung cho AI Agent Studio.
 * =====================================================================
 *
 * Kiểm chứng:
 * - `AgentSkillRegistryContract` & `AgentSkillSyncService` bảo toàn chỉnh sửa
 *   của Admin và cho phép khôi phục mặc định (`overwrite=true`).
 * - `DynamicStudioAgent` cài đặt `HasSkills`: nạp kiến thức từ DB (ưu tiên)
 *   hoặc fallback Registry, bỏ qua Skill đang tắt, tương thích `LoadSkill` SDK.
 * - API CRUD `/api/v1/admin/ai-agent-studio/skills`, `/skills/options`,
 *   `/skills/sync` và bảo vệ Skill hệ thống (`is_system = true`).
 * =====================================================================
 */
class AiAgentSkillTest extends TestCase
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

    private function admin(array $perms): User
    {
        static $seq = 0;
        $seq++;

        $user = User::create([
            'name' => "Skill Admin {$seq}",
            'email' => "skill-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    private function authHeader(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    private function seedActiveModel(): void
    {
        /** @var CredentialVault $vault */
        $vault = app(CredentialVault::class);

        $provider = AiProvider::create([
            'key' => 'openai-skill-test',
            'name' => 'OpenAI Test',
            'kind' => AiProvider::KIND_OFFICIAL,
            'driver' => AiProvider::DRIVER_OPENAI,
            'base_url' => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-skill-test-key'),
            'is_active' => true,
        ]);

        AiModel::create([
            'ai_provider_id' => $provider->id,
            'remote_model_id' => 'gpt-4o-mini',
            'label' => 'GPT-4o mini',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_TOOL_CALLING],
            'pricing_json' => ['input_per_mtok' => 0.15, 'output_per_mtok' => 0.60],
            'is_enabled' => true,
            'is_available' => true,
        ]);
    }

    public function test_skill_registry_sync_preserves_admin_customization_and_allows_restore(): void
    {
        app(AgentSkillRegistryContract::class)->register(new class implements StudioSkillContract
        {
            public function code(): string { return 'blog.seo_structure'; }
            public function module(): string { return 'blog'; }
            public function name(): string { return 'Chuẩn cấu trúc SEO Blog'; }
            public function description(): string { return 'Hướng dẫn chia heading H2/H3 chuẩn SEO.'; }
            public function instructions(): string { return 'Nội dung mặc định ban đầu.'; }
            public function files(): array { return []; }
        });

        /** @var AgentSkillSyncService $sync */
        $sync = app(AgentSkillSyncService::class);
        $first = $sync->syncAll();
        $this->assertGreaterThanOrEqual(1, $first['created']);

        $record = AiAgentSkill::query()->where('code', 'blog.seo_structure')->firstOrFail();
        $record->update([
            'instructions' => 'Nội dung đã được Admin tùy chỉnh riêng.',
            'version' => 2,
        ]);

        // Đồng bộ bình thường -> KHÔNG ghi đè.
        $sync->syncAll(false);
        $this->assertSame('Nội dung đã được Admin tùy chỉnh riêng.', $record->fresh()->instructions);

        // Khôi phục mặc định -> đưa về nội dung Registry & tăng version.
        $sync->syncAll(true);
        $restored = $record->fresh();
        $this->assertSame('Nội dung mặc định ban đầu.', $restored->instructions);
        $this->assertSame(3, $restored->version);
    }

    public function test_runner_attaches_db_and_registry_skills_and_respects_disabled_skills(): void
    {
        $this->seedActiveModel();

        AiAgentSkill::create([
            'code' => 'visual_style.color_harmony',
            'name' => 'Phối màu thương hiệu',
            'module_scope' => AiAgent::SCOPE_VISUAL_STYLE,
            'description' => 'Quy tắc phối màu theo vòng tròn màu sắc.',
            'instructions' => 'Luôn dùng tối đa 1 màu nhấn và 2 màu nền.',
            'is_system' => false,
            'is_active' => true,
        ]);

        AiAgentSkill::create([
            'code' => 'visual_style.disabled_skill',
            'name' => 'Skill đang tắt',
            'module_scope' => AiAgent::SCOPE_VISUAL_STYLE,
            'description' => 'Không được phép nạp.',
            'instructions' => 'Secret disabled instructions.',
            'is_system' => false,
            'is_active' => false,
        ]);

        $agent = AiAgent::create([
            'code' => 'visual_style.skill_tester',
            'name' => 'Skill Tester',
            'module_scope' => AiAgent::SCOPE_VISUAL_STYLE,
            'system_prompt' => 'Kiểm tra Skill.',
            'enabled_skills_json' => [
                'visual_style.color_harmony',
                'visual_style.disabled_skill',
                'visual_style.landscape_photography', // Fallback Registry (chưa cần sync DB)
            ],
            'is_active' => true,
        ]);

        DynamicStudioAgent::fake(['OK skills loaded']);

        /** @var AgentStudioRunner $runner */
        $runner = app(AgentStudioRunner::class);
        $result = $runner->runSync(new AgentRunInputDto(
            agentCodeOrId: $agent->id,
            prompt: 'Test nạp skill',
            context: new AgentExecutionContext(),
        ));

        $this->assertSame('OK skills loaded', $result->text);

        DynamicStudioAgent::assertPrompted(function ($prompt): bool {
            $skills = [...$prompt->agent->skills()];
            $names = array_map(static fn ($s) => $s->name, $skills);

            $this->assertContains('visual_style.color_harmony', $names);
            $this->assertContains('visual_style.landscape_photography', $names);
            $this->assertNotContains('visual_style.disabled_skill', $names);

            $mergedTools = LoadSkill::mergeInto([], $prompt->agent);
            $this->assertCount(1, $mergedTools);
            $this->assertInstanceOf(LoadSkill::class, $mergedTools[0]);

            $loaded = (string) $mergedTools[0]->handle(new ToolRequest(['name' => 'visual_style.color_harmony']));
            $this->assertStringContainsString('Luôn dùng tối đa 1 màu nhấn', $loaded);

            return true;
        });
    }

    public function test_skills_http_endpoints_and_system_protection(): void
    {
        $headers = $this->authHeader($this->admin(['agent.view', 'agent.create', 'agent.manage']));

        // 1. Sync Skills hệ thống -> tạo đủ các Skill đang đăng ký trong Registry (bao gồm landscape_photography).
        $expectedCreated = count(app(AgentSkillRegistryContract::class)->all());
        $this->postJson(self::BASE . '/skills/sync', [], $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.created', $expectedCreated);

        // 2. Tạo Skill custom + gắn cho Agent mới.
        $createSkill = $this->postJson(self::BASE . '/skills', [
            'code' => 'visual_style.street_photography',
            'name' => 'Nhiếp ảnh Đường phố',
            'module_scope' => AiAgent::SCOPE_VISUAL_STYLE,
            'description' => 'Khoảnh khắc đời thường, tương phản cao.',
            'instructions' => 'Ưu tiên ống kính 35mm, bắt chuyển động tự nhiên.',
        ], $headers)->assertStatus(201);

        $customSkillId = (int) $createSkill->json('data.id');

        $this->postJson(self::BASE . '/agents', [
            'code' => 'visual_style.street_director',
            'name' => 'Street Director',
            'module_scope' => AiAgent::SCOPE_VISUAL_STYLE,
            'system_prompt' => 'Điều phối ảnh đường phố.',
            'enabled_skills_json' => ['visual_style.street_photography'],
        ], $headers)
            ->assertStatus(201)
            ->assertJsonPath('data.enabled_skills_json.0', 'visual_style.street_photography');

        // 3. Skill hệ thống không được xóa hoặc đổi code.
        $systemSkill = AiAgentSkill::query()->where('code', 'visual_style.landscape_photography')->firstOrFail();

        $this->putJson(self::BASE . "/skills/{$systemSkill->id}", [
            'code' => 'renamed.hack',
        ], $headers)->assertStatus(422);

        $this->deleteJson(self::BASE . "/skills/{$systemSkill->id}", [], $headers)
            ->assertStatus(422);

        // 4. Skill custom cập nhật & xóa bình thường + /skills/options hiển thị đủ.
        $this->getJson(self::BASE . '/skills/options', $headers)
            ->assertStatus(200)
            ->assertJsonFragment(['code' => 'visual_style.landscape_photography'])
            ->assertJsonFragment(['code' => 'visual_style.street_photography']);

        $this->deleteJson(self::BASE . "/skills/{$customSkillId}", [], $headers)
            ->assertStatus(200);
    }

    public function test_files_json_validation_accepts_valid_map_and_rejects_unsafe_or_oversized_entries(): void
    {
        $headers = $this->authHeader($this->admin(['agent.view', 'agent.create', 'agent.manage']));

        $basePayload = [
            'code' => 'custom.files_validation',
            'name' => 'Skill có file đính kèm',
            'module_scope' => AiAgent::SCOPE_GENERAL,
            'description' => 'Kiểm tra validation files_json.',
            'instructions' => 'Đọc tài liệu phụ khi cần.',
        ];

        // 1. Từ chối path traversal, absolute path, backslash, double slash, khoảng trắng thừa, list số, > 256 KB, > 20 file.
        $invalidCases = [
            'traversal' => ['../secret.md' => 'nope'],
            'nested_traversal' => ['references/../secret.md' => 'nope'],
            'leading_slash' => ['/references/a.md' => 'nope'],
            'backslash' => ['references\\a.md' => 'nope'],
            'double_slash' => ['references//a.md' => 'nope'],
            'whitespace_key' => [' references/a.md' => 'nope'],
            'numeric_list' => ['just a string'],
            'oversized' => ['references/big.md' => str_repeat('a', 256 * 1024 + 1)],
            'too_many_files' => array_combine(
                array_map(static fn (int $i): string => "references/f{$i}.md", range(1, 21)),
                array_fill(0, 21, 'ok'),
            ),
        ];

        foreach ($invalidCases as $label => $files) {
            $res = $this->postJson(self::BASE . '/skills', array_merge($basePayload, [
                'files_json' => $files,
            ]), $headers);

            $this->assertSame(422, $res->status(), "Case [{$label}] phải trả 422.");
            $res->assertJsonValidationErrors('files_json');
        }

        // 2. Chấp nhận map hợp lệ khi tạo mới và trả đúng qua API resource.
        $validFiles = [
            'references/banned-calques.md' => "# Tránh văn dịch AI\n- Không dùng 'nhấp vào đây'.",
            'references/locale-formatting.md' => '# Định dạng VND & ngày dd/MM/yyyy',
        ];

        $createRes = $this->postJson(self::BASE . '/skills', array_merge($basePayload, [
            'files_json' => $validFiles,
        ]), $headers)->assertStatus(201);

        $skillId = (int) $createRes->json('data.id');
        $createRes->assertJsonPath('data.files_json', $validFiles);

        // 3. Từ chối cập nhật với path traversal và chấp nhận cập nhật về null.
        $this->putJson(self::BASE . "/skills/{$skillId}", [
            'files_json' => ['../bad.md' => 'nope'],
        ], $headers)->assertStatus(422)->assertJsonValidationErrors('files_json');

        $this->putJson(self::BASE . "/skills/{$skillId}", [
            'files_json' => null,
        ], $headers)->assertStatus(200)->assertJsonPath('data.files_json', null);

        // 4. Trực tiếp kiểm tra UTF-8 lỗi (không qua JSON vì JSON luôn ép UTF-8).
        $validator = \Illuminate\Support\Facades\Validator::make(
            ['files_json' => ['references/bin.md' => "\xB1\x31"]],
            ['files_json' => ['nullable', 'array', new \Modules\AiAgentStudio\Rules\ValidSkillFilesRule]],
        );
        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('files_json'));
    }

    public function test_vietnamese_voice_craft_skill_syncs_files_json_and_loads_via_sdk(): void
    {
        $voiceSkill = new \Modules\WritingStyle\Ai\Skills\VietnameseVoiceCraftSkill();
        $voiceFiles = $voiceSkill->files();

        $expectedVoicePaths = [
            'references/banned-calques.md',
            'references/locale-formatting.md',
            'references/register-matrix.md',
            'channels/long-form.md',
        ];

        $this->assertSame($expectedVoicePaths, array_keys($voiceFiles));

        $validator = \Illuminate\Support\Facades\Validator::make(
            ['files_json' => $voiceFiles],
            ['files_json' => ['required', 'array', new \Modules\AiAgentStudio\Rules\ValidSkillFilesRule]],
        );
        $this->assertTrue($validator->passes(), $validator->errors()->first());

        $voiceRecord = app(AgentSkillSyncService::class)->syncOne($voiceSkill, true);
        $this->assertSame($expectedVoicePaths, array_keys($voiceRecord->fresh()->files_json ?? []));

        $salesSkill = new \Modules\OmniInbox\Ai\Skills\SalesConsultationSkill();
        $expectedSalesPaths = ['references/examples-consultation.md'];
        $salesFiles = $salesSkill->files();
        $this->assertSame($expectedSalesPaths, array_keys($salesFiles));

        $salesValidator = \Illuminate\Support\Facades\Validator::make(
            ['files_json' => $salesFiles],
            ['files_json' => ['required', 'array', new \Modules\AiAgentStudio\Rules\ValidSkillFilesRule]],
        );
        $this->assertTrue($salesValidator->passes(), $salesValidator->errors()->first());

        $salesRecord = app(AgentSkillSyncService::class)->syncOne($salesSkill, true);
        $this->assertSame($expectedSalesPaths, array_keys($salesRecord->fresh()->files_json ?? []));

        $loadTool = new LoadSkill([
            $voiceRecord->fresh()->toSdkSkill(),
            $salesRecord->fresh()->toSdkSkill(),
        ]);

        $voiceInstructionsOutput = (string) $loadTool->handle(new ToolRequest([
            'name' => \Modules\WritingStyle\Ai\Skills\VietnameseVoiceCraftSkill::CODE,
        ]));
        $this->assertStringContainsString('<skill_resources>', $voiceInstructionsOutput);
        foreach ($expectedVoicePaths as $path) {
            $this->assertStringContainsString($path, $voiceInstructionsOutput);
        }
        $this->assertStringNotContainsString('references/examples-consultation.md', $voiceInstructionsOutput);

        $salesInstructionsOutput = (string) $loadTool->handle(new ToolRequest([
            'name' => \Modules\OmniInbox\Ai\Skills\SalesConsultationSkill::CODE,
        ]));
        $this->assertStringContainsString('references/examples-consultation.md', $salesInstructionsOutput);

        $resourceOutput = (string) $loadTool->handle(new ToolRequest([
            'name' => \Modules\OmniInbox\Ai\Skills\SalesConsultationSkill::CODE,
            'path' => 'references/examples-consultation.md',
        ]));
        $this->assertStringContainsString('Chat Tư vấn Bán hàng', $resourceOutput);
    }
}
