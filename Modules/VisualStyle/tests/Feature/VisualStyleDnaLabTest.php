<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Agents\DynamicStudioAgent;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Jobs\RunStudioAgentJob;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\CoreAi\Models\AiRun;
use Modules\Identity\Models\User;
use Modules\Media\Actions\UploadMediaAssetAction;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Tests\Concerns\UsesIsolatedMediaDisks;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\VisualStyle\Ai\Presets\VisualStyleArtDirectorPreset;
use Modules\VisualStyle\Ai\Skills\LandscapePhotographySkill;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\VisualStyleLabService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test Phòng thử DNA (`POST/GET /styles/.../dna-lab`).
 * =====================================================================
 *
 * Kiểm chứng toàn bộ luồng Backend + Agent + Polling của Tab 2:
 * - Dispatch job lên queue `ai-agent`, tự đồng bộ `visual_style.art_director`
 *   cùng Skill `visual_style.landscape_photography`, truyền đúng biến ngữ cảnh
 *   (`visual_style_id`, `preferred_image_provider`, `preferred_image_model`,
 *   `preferred_image_folder`, `use_reference`, `reference_media_id`).
 * - Validate trạng thái khả dụng của VisualStyle, tỷ lệ chuẩn từ Media, model ảnh
 *   và phân quyền Spatie (`visual.style.create`, `visual.style.view`).
 * - Endpoint poll bóc tách đúng `MediaAsset` (kể cả khi `result_preview` bị cắt
 *   ngắn 500 ký tự), prompt từ `AiRun`/`arguments.prompt` và cảnh báo
 *   khi Agent chưa gọi `media.generate_image`.
 * - Thực thi thật `RunStudioAgentJob` với `DynamicStudioAgent::fake()`.
 * =====================================================================
 */
class VisualStyleDnaLabTest extends TestCase
{
    use RefreshDatabase;
    use UsesIsolatedMediaDisks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIsolatedMediaDisks();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'visual.style.view',
            'visual.style.create',
            'visual.style.manage',
            'media.view',
            'media.manage',
            'task-center.view',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownIsolatedMediaDisks();
        parent::tearDown();
    }

    private function admin(array $perms = ['visual.style.view', 'visual.style.create']): User
    {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "Lab Admin {$seq}",
            'email'    => "lab-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    private function token(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    private function makeImageAsset(User $owner, string $title = 'Sample Image', string $folder = 'root'): MediaAsset
    {
        $file = UploadedFile::fake()->image(Str::slug($title) . '.png', 1024, 768);

        return app(UploadMediaAssetAction::class)->execute($file, [
            'title'      => $title,
            'folder'     => $folder,
            'visibility' => MediaAsset::VISIBILITY_PUBLIC,
            'created_by' => $owner->id,
            'dedupe'     => false,
        ]);
    }

    private function makeUsableStyle(User $owner, array $overrides = []): VisualStyle
    {
        $ref = $this->makeImageAsset($owner, 'Style Ref');

        return VisualStyle::query()->create(array_merge([
            'name'               => 'Warm Film Editorial',
            'description'        => 'Phong cách film ấm áp',
            'reference_media_id' => $ref->id,
            'dna_json'           => [
                'composition' => ['camera_angle' => 'eye_level', 'framing_rule' => 'rule_of_thirds', 'depth_of_field' => 'shallow_dof'],
                'camera'      => ['lens_type' => '50mm', 'shot_medium' => 'photograph', 'perspective' => 'medium'],
                'lighting'    => ['tone' => 'warm_golden', 'key_light' => 'rim_light'],
                'environment' => ['setting' => 'interior', 'backdrop' => 'Quán cà phê ánh nắng chiều.', 'atmosphere' => 'clean'],
                'color_mood'  => ['palette_hex' => ['#0F172A', '#D97706'], 'temperature' => 'warm', 'contrast' => 'high', 'grade' => 'teal_orange'],
                'subject_rules' => ['preserve' => ['Giữ đúng chất liệu'], 'forbidden' => ['Không watermark']],
                'confidence'  => 0.9,
            ],
            'negative_prompt'    => 'watermark, blurry',
            'status'             => VisualStyleStatus::Active->value,
            'is_enabled'         => true,
        ], $overrides));
    }

    private function seedImageModel(): array
    {
        /** @var CredentialVault $vault */
        $vault = app(CredentialVault::class);

        $provider = AiProvider::create([
            'key'               => 'lab-gemini',
            'name'              => 'Lab Gemini',
            'kind'              => AiProvider::KIND_OFFICIAL,
            'driver'            => AiProvider::DRIVER_GEMINI,
            'base_url'          => 'https://generativelanguage.googleapis.com/v1beta',
            'api_key_encrypted' => $vault->encrypt('AIza-test-lab-key'),
            'is_active'         => true,
        ]);

        $imageModel = AiModel::create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'imagen-4-lab',
            'label'             => 'Imagen 4 Lab',
            'capabilities_json' => [AiModel::CAP_IMAGE_GENERATION],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);

        return [$provider, $imageModel];
    }

    public function test_dna_lab_dispatch_syncs_agent_and_queues_job_with_model_and_reference_context(): void
    {
        Queue::fake();

        $admin = $this->admin(['visual.style.view', 'visual.style.create']);
        $style = $this->makeUsableStyle($admin);
        [$provider, $imageModel] = $this->seedImageModel();

        // Options endpoint cũng trả danh sách image_models cho Tab 2.
        $this->withHeaders($this->token($admin))
            ->getJson('/api/v1/admin/visual-style/styles/options')
            ->assertOk()
            ->assertJsonPath('data.image_models.0.id', $imageModel->id)
            ->assertJsonPath('data.image_models.0.remote_model_id', 'imagen-4-lab');

        $res = $this->withHeaders($this->token($admin))
            ->postJson("/api/v1/admin/visual-style/styles/{$style->id}/dna-lab", [
                'subject'       => 'Ly cà phê sữa đá đặt trên bàn gỗ sáng sớm',
                'aspect_ratio'  => '16:9',
                'use_reference' => true,
                'ai_model_id'   => $imageModel->id,
                'instructions'  => 'Nhấn ánh sáng xiên bên phải',
            ])
            ->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', SystemTaskRun::STATUS_QUEUED)
            ->assertJsonPath('data.visual_style_id', $style->id)
            ->assertJsonPath('data.agent_code', VisualStyleArtDirectorPreset::CODE);

        $taskRunId = (string) $res->json('data.task_run_id');

        $this->assertDatabaseHas('ai_agents', ['code' => VisualStyleArtDirectorPreset::CODE]);
        $this->assertDatabaseHas('ai_agent_skills', ['code' => LandscapePhotographySkill::CODE]);

        $taskRun = SystemTaskRun::query()->findOrFail($taskRunId);
        $this->assertSame($style->id, $taskRun->meta_json['visual_style_id'] ?? null);
        $this->assertSame($provider->key, $taskRun->meta_json['preferred_image_provider'] ?? null);
        $this->assertSame($imageModel->remote_model_id, $taskRun->meta_json['preferred_image_model'] ?? null);

        Queue::assertPushedOn('ai-agent', RunStudioAgentJob::class, function (RunStudioAgentJob $job) use ($taskRunId, $style, $provider, $imageModel) {
            $vars = $job->inputPayload['context']['variables'] ?? [];

            return $job->taskRunId === $taskRunId
                && ($vars['visual_style_id'] ?? null) === $style->id
                && ($vars['preferred_image_provider'] ?? null) === $provider->key
                && ($vars['preferred_image_model'] ?? null) === $imageModel->remote_model_id
                && ($vars['preferred_image_folder'] ?? null) === 'dna-lab'
                && ($vars['use_reference'] ?? null) === true
                && ($vars['reference_media_id'] ?? null) === $style->reference_media_id;
        });
    }

    public function test_dna_lab_validates_usable_style_aspect_ratio_and_permissions(): void
    {
        Queue::fake();

        $creator = $this->admin(['visual.style.view', 'visual.style.create']);
        $viewerOnly = $this->admin(['visual.style.view']);
        $draftStyle = $this->makeUsableStyle($creator, ['status' => VisualStyleStatus::Draft->value]);
        $activeStyle = $this->makeUsableStyle($creator);

        // Style ở trạng thái draft -> 422.
        $this->withHeaders($this->token($creator))
            ->postJson("/api/v1/admin/visual-style/styles/{$draftStyle->id}/dna-lab", [
                'subject' => 'Bàn làm việc tối giản',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['visual_style_id']);

        // Tỷ lệ ngoài cấu hình Media (vd 4:5) -> 422.
        $this->withHeaders($this->token($creator))
            ->postJson("/api/v1/admin/visual-style/styles/{$activeStyle->id}/dna-lab", [
                'subject'      => 'Bàn làm việc tối giản',
                'aspect_ratio' => '4:5',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['aspect_ratio']);

        // Thiếu quyền visual.style.create -> 403.
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->token($viewerOnly))
            ->postJson("/api/v1/admin/visual-style/styles/{$activeStyle->id}/dna-lab", [
                'subject' => 'Bàn làm việc tối giản',
            ])
            ->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_dna_lab_status_recovers_full_media_and_prompt_even_when_preview_is_truncated(): void
    {
        Queue::fake();

        $admin = $this->admin(['visual.style.view', 'visual.style.create']);
        $style = $this->makeUsableStyle($admin);
        [$provider, $imageModel] = $this->seedImageModel();

        $dispatchRes = $this->withHeaders($this->token($admin))
            ->postJson("/api/v1/admin/visual-style/styles/{$style->id}/dna-lab", [
                'subject'      => 'Chai nước hoa thủy tinh trên nền đá cẩm thạch',
                'aspect_ratio' => '3:4',
                'ai_model_id'  => $imageModel->id,
            ])
            ->assertStatus(202);

        $taskRunId = (string) $dispatchRes->json('data.task_run_id');
        $executionId = (string) $dispatchRes->json('data.execution_id');

        $generatedAsset = $this->makeImageAsset($admin, 'Perfume DNA Output', 'dna-lab');
        $longPrompt = trim('Warm golden hour editorial product photography of a crystal perfume bottle on travertine stone, ' . str_repeat('crisp studio specular highlights, ', 15));
        $truncatedTracePrompt = Str::limit($longPrompt, 300);

        $imageAiRun = AiRun::query()->create([
            'module'                   => 'media',
            'operation'                => 'agent_tool_generate_image',
            'status'                   => AiRun::STATUS_READY,
            'input_json'               => [
                'prompt'          => $longPrompt,
                'negative_prompt' => 'watermark, blurry, oversaturated neon colors',
            ],
            'connection_snapshot_json' => [
                'provider_key'    => $provider->key,
                'remote_model_id' => $imageModel->remote_model_id,
            ],
        ]);

        \Modules\CoreAi\Models\AiProvenance::record(
            target: $generatedAsset,
            field: 'generated_image',
            value: $longPrompt,
            run: $imageAiRun,
            appliedBy: $admin->id,
        );

        // Giả lập result_preview bị ToolTraceCollector cắt cụt tại 500 ký tự nhưng vẫn giữ media_asset_id ở đầu JSON.
        $truncatedPreview = substr((string) json_encode([
            'ok'             => true,
            'media_asset_id' => $generatedAsset->id,
            'title'          => $generatedAsset->title,
            'url'            => 'https://example.test/very-long-url/' . str_repeat('a', 460),
        ]), 0, 500);

        $agentRun = AiRun::query()->create([
            'module'                   => 'visual_style',
            'operation'                => 'visual_style.dna_lab',
            'status'                   => AiRun::STATUS_READY,
            'input_json'               => ['subject' => 'Perfume DNA test'],
            'connection_snapshot_json' => [
                'provider_key'    => 'openai-lab',
                'remote_model_id' => 'gpt-test-tools',
            ],
            'diagnostics_json' => [
                'latency_ms' => 1850,
            ],
        ]);

        AiAgentExecution::query()->whereKey($executionId)->update([
            'status'      => AiAgentExecution::STATUS_COMPLETED,
            'ai_run_id'   => $agentRun->id,
            'output_text' => 'Đã tạo ảnh thử DNA thành công vào Media #' . $generatedAsset->id,
            'tool_trace_json' => [
                [
                    'tool_key'       => 'studio.query_data',
                    'status'         => 'ok',
                    'latency_ms'     => 18,
                    'arguments'      => ['entity' => 'visual_style', 'id' => $style->id],
                    'result_preview' => '{"ok":true}',
                    'error'          => null,
                    'at'             => now()->toIso8601String(),
                ],
                [
                    'tool_key'       => 'media.generate_image',
                    'status'         => 'ok',
                    'latency_ms'     => 1450,
                    'arguments'      => [
                        'prompt'          => $truncatedTracePrompt,
                        'aspect_ratio'    => '3:4',
                        'negative_prompt' => 'watermark, blurry',
                        'visual_style_id' => $style->id,
                        'folder'          => 'dna-lab',
                    ],
                    'result_preview' => $truncatedPreview,
                    'error'          => null,
                    'at'             => now()->toIso8601String(),
                ],
            ],
            'completed_at' => now(),
        ]);

        SystemTaskRun::query()->whereKey($taskRunId)->update([
            'status'       => SystemTaskRun::STATUS_COMPLETED,
            'progress'     => 100,
            'completed_at' => now(),
        ]);

        $statusRes = $this->withHeaders($this->token($admin))
            ->getJson("/api/v1/admin/visual-style/styles/dna-lab/{$taskRunId}")
            ->assertOk()
            ->assertJsonPath('data.status', SystemTaskRun::STATUS_COMPLETED)
            ->assertJsonPath('data.generated.media_asset_id', $generatedAsset->id)
            ->assertJsonPath('data.generated.compiled_prompt', $longPrompt)
            ->assertJsonPath('data.generated.negative_prompt', 'watermark, blurry, oversaturated neon colors')
            ->assertJsonPath('data.generated.aspect_ratio', '3:4')
            ->assertJsonPath('data.generated.folder', 'dna-lab')
            ->assertJsonPath('data.generated.provider', $provider->key)
            ->assertJsonPath('data.generated.model', $imageModel->remote_model_id)
            ->assertJsonPath('data.warning', null)
            ->assertJsonMissingPath('data.tool_traces')
            ->assertJsonMissingPath('data.input_prompt')
            ->assertJsonMissingPath('data.output_text')
            ->assertJsonMissingPath('data.usage');

        $this->assertNotEmpty($statusRes->json('data.generated.url'));
    }

    public function test_dna_lab_status_warns_when_no_image_generated_and_returns_404_for_non_lab_task(): void
    {
        Queue::fake();

        $admin = $this->admin(['visual.style.view', 'visual.style.create']);
        $style = $this->makeUsableStyle($admin);

        $dispatchRes = $this->withHeaders($this->token($admin))
            ->postJson("/api/v1/admin/visual-style/styles/{$style->id}/dna-lab", [
                'subject' => 'Cảnh biển bình minh',
            ])
            ->assertStatus(202);

        $taskRunId = (string) $dispatchRes->json('data.task_run_id');
        $executionId = (string) $dispatchRes->json('data.execution_id');

        AiAgentExecution::query()->whereKey($executionId)->update([
            'status'          => AiAgentExecution::STATUS_COMPLETED,
            'output_text'     => 'Trả lời text thuần không gọi tool.',
            'tool_trace_json' => [],
            'completed_at'    => now(),
        ]);

        SystemTaskRun::query()->whereKey($taskRunId)->update([
            'status'       => SystemTaskRun::STATUS_COMPLETED,
            'progress'     => 100,
            'completed_at' => now(),
        ]);

        $statusRes = $this->withHeaders($this->token($admin))
            ->getJson("/api/v1/admin/visual-style/styles/dna-lab/{$taskRunId}")
            ->assertOk()
            ->assertJsonPath('data.status', SystemTaskRun::STATUS_COMPLETED)
            ->assertJsonPath('data.generated', null);

        $this->assertStringContainsString('media.generate_image', (string) $statusRes->json('data.warning'));

        // Một SystemTaskRun khác không phải Phòng thử DNA -> 404.
        $agent = AiAgent::query()->where('code', VisualStyleArtDirectorPreset::CODE)->firstOrFail();
        $unrelatedRun = app(AgentStudioRunner::class)->dispatchJob(new AgentRunInputDto(
            agentCodeOrId: $agent->code,
            prompt: 'Chạy studio thông thường',
            context: new AgentExecutionContext(userId: $admin->id),
        ));

        $this->withHeaders($this->token($admin))
            ->getJson("/api/v1/admin/visual-style/styles/dna-lab/{$unrelatedRun->id}")
            ->assertNotFound();
    }

    public function test_dna_lab_runs_through_run_studio_agent_job_with_fake_agent(): void
    {
        /** @var CredentialVault $vault */
        $vault = app(CredentialVault::class);
        $provider = AiProvider::create([
            'key'               => 'fake-text-provider',
            'name'              => 'Fake Text Provider',
            'kind'              => AiProvider::KIND_OFFICIAL,
            'driver'            => AiProvider::DRIVER_OPENAI,
            'base_url'          => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-fake-text'),
            'is_active'         => true,
        ]);
        AiModel::create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'gpt-test-tools',
            'label'             => 'GPT Test Tools',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_TOOL_CALLING],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);

        DynamicStudioAgent::fake(['Đã phân tích DNA và hoàn tất thử nghiệm.']);

        $admin = $this->admin(['visual.style.view', 'visual.style.create']);
        $style = $this->makeUsableStyle($admin);

        // Dùng sync dispatch + chạy trực tiếp handle() của Job qua Fake Agent.
        Queue::fake();
        $dispatched = app(VisualStyleLabService::class)->dispatch($style, [
            'subject'       => 'Đồi chè lúc bình minh',
            'aspect_ratio'  => '16:9',
            'use_reference' => false,
        ], $admin->id);

        $pushed = Queue::pushed(RunStudioAgentJob::class);
        $this->assertCount(1, $pushed);

        /** @var RunStudioAgentJob $job */
        $job = $pushed->first();
        app()->call([$job, 'handle']);

        $status = app(VisualStyleLabService::class)->status($dispatched['task_run_id']);
        $this->assertNotNull($status);
        $this->assertSame(SystemTaskRun::STATUS_COMPLETED, $status['status']);
        $this->assertFalse($status['use_reference']);

        $execution = AiAgentExecution::query()->findOrFail($dispatched['execution_id']);
        $this->assertSame('Đã phân tích DNA và hoàn tất thử nghiệm.', $execution->output_text);
    }

    public function test_task_center_show_exposes_dna_lab_generated_image_preview_in_left_column(): void
    {
        Queue::fake();

        $admin = $this->admin(['visual.style.view', 'visual.style.create', 'task-center.view']);
        $style = $this->makeUsableStyle($admin);
        [$provider, $imageModel] = $this->seedImageModel();

        $dispatchRes = $this->withHeaders($this->token($admin))
            ->postJson("/api/v1/admin/visual-style/styles/{$style->id}/dna-lab", [
                'subject'      => 'Đèn lồng Hội An phản chiếu mặt sông',
                'aspect_ratio' => '3:4',
                'ai_model_id'  => $imageModel->id,
            ])
            ->assertStatus(202);

        $taskRunId = (string) $dispatchRes->json('data.task_run_id');
        $executionId = (string) $dispatchRes->json('data.execution_id');

        // Khi đang queued/running vẫn phải có ui.hasImageColumn=true để UI mở đúng bố cục 3 cột ngay lập tức.
        $this->withHeaders($this->token($admin))
            ->getJson("/api/v1/admin/task-center/tasks/{$taskRunId}")
            ->assertOk()
            ->assertJsonPath('data.ui.hasImageColumn', true)
            ->assertJsonPath('data.image_preview.status', 'pending')
            ->assertJsonPath('data.image_preview.aspect_ratio', '3:4');

        $generatedAsset = $this->makeImageAsset($admin, 'Lantern DNA Output', 'dna-lab');

        AiAgentExecution::query()->whereKey($executionId)->update([
            'status'          => AiAgentExecution::STATUS_COMPLETED,
            'output_text'     => 'Đã sinh ảnh thành công',
            'tool_trace_json' => [
                [
                    'tool_key'       => 'media.generate_image',
                    'status'         => 'ok',
                    'latency_ms'     => 1100,
                    'arguments'      => [
                        'prompt'       => 'Hoi An lanterns over river at dusk',
                        'aspect_ratio' => '3:4',
                        'folder'       => 'dna-lab',
                    ],
                    'result_preview' => json_encode([
                        'ok'             => true,
                        'media_asset_id' => $generatedAsset->id,
                        'provider'       => $provider->key,
                        'model'          => $imageModel->remote_model_id,
                    ]),
                    'error'          => null,
                    'at'             => now()->toIso8601String(),
                ],
            ],
            'completed_at' => now(),
        ]);

        SystemTaskRun::query()->whereKey($taskRunId)->update([
            'status'       => SystemTaskRun::STATUS_COMPLETED,
            'progress'     => 100,
            'completed_at' => now(),
        ]);

        $showRes = $this->withHeaders($this->token($admin))
            ->getJson("/api/v1/admin/task-center/tasks/{$taskRunId}")
            ->assertOk()
            ->assertJsonPath('data.ui.hasImageColumn', true)
            ->assertJsonPath('data.image_preview.status', 'ready')
            ->assertJsonPath('data.image_preview.title', 'Ảnh vừa mới tạo')
            ->assertJsonPath('data.image_preview.media_asset_id', $generatedAsset->id)
            ->assertJsonPath('data.image_preview.aspect_ratio', '3:4')
            ->assertJsonPath('data.image_preview.caption', 'Hoi An lanterns over river at dusk');

        $this->assertNotEmpty($showRes->json('data.image_preview.url'));

        $steps = $showRes->json('data.steps') ?? [];
        $executeStep = collect($steps)->firstWhere('id', 'execute');
        $this->assertIsArray($executeStep);
        $toolBranch = collect($executeStep['children'] ?? [])->firstWhere('id', 'tool-trace-1');
        $this->assertIsArray($toolBranch);
        $this->assertSame('Gọi Tool', $toolBranch['title']);
        $this->assertSame('media.generate_image (1100ms)', $toolBranch['value']);
        $this->assertSame('done', $toolBranch['status']);
    }
}
