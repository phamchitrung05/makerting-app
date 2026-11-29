<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Modules\Identity\Models\User;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Media\Registries\MediaSlotRegistry;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\Taxonomy\Models\Category;
use Modules\Taxonomy\Models\Tag;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Jobs\AnalyzeVisualStyleJob;
use Modules\VisualStyle\Jobs\GenerateVisualStyleImageJob;
use Modules\VisualStyle\Models\VisualStyle;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test HTTP API cho module VisualStyle (T1/T7/T8).
 * =====================================================================
 *
 * Kiểm chứng toàn bộ endpoint nền tảng phục vụ trang Tạo & CRUD VisualStyle:
 * - GET    /v1/admin/visual-style/styles/options
 * - POST   /v1/admin/visual-style/styles/analyze (202 + queue job + task run)
 * - GET    /v1/admin/visual-style/styles
 * - POST   /v1/admin/visual-style/styles
 * - GET    /v1/admin/visual-style/styles/{id}
 * - PUT    /v1/admin/visual-style/styles/{id}
 * - DELETE /v1/admin/visual-style/styles/{id}
 * - Phân quyền visual.style.view / visual.style.create / visual.style.manage.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP requests giả lập kèm Sanctum token + fixtures DB.
 * - OUTPUT: Assertions kiểm chứng HTTP status, JSON schema, DB & queue.
 * =====================================================================
 */
class VisualStyleApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'visual.style.view',
            'visual.style.create',
            'visual.style.manage',
            'visual.generate',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    /**
     * CHỨC NĂNG: Tạo user admin có tập quyền chỉ định.
     * INPUT: string[] $perms. OUTPUT: User.
     */
    private function admin(array $perms = ['visual.style.view', 'visual.style.create', 'visual.style.manage', 'visual.generate']): User
    {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "Visual Admin {$seq}",
            'email'    => "visual-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    /**
     * CHỨC NĂNG: Tạo header Authorization Bearer từ Sanctum token.
     * INPUT: User $user. OUTPUT: array<string, string>.
     */
    private function token(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    /**
     * CHỨC NĂNG: Tạo MediaAsset mẫu (mặc định kind=image, visibility=public).
     * INPUT: string $kind, string $title. OUTPUT: MediaAsset.
     */
    private function makeAsset(string $kind = MediaAsset::KIND_IMAGE, string $title = 'Sample Reference'): MediaAsset
    {
        return MediaAsset::query()->create([
            'kind'            => $kind,
            'visibility'      => MediaAsset::VISIBILITY_PUBLIC,
            'folder'          => 'visual-styles',
            'title'           => $title,
            'checksum_sha256' => hash('sha256', uniqid($title, true)),
        ]);
    }

    /**
     * CHỨC NĂNG: Trả payload DNA 5 nhóm hợp lệ theo v1.php.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    private function validDna(): array
    {
        return [
            'composition' => [
                'camera_angle'   => 'eye_level',
                'framing_rule'   => 'rule_of_thirds',
                'depth_of_field' => 'shallow_dof',
            ],
            'camera' => [
                'lens_type'   => '85mm',
                'shot_medium' => 'photograph',
                'perspective' => 'medium',
            ],
            'lighting' => [
                'tone'      => 'moody_cinematic',
                'key_light' => 'rim_light',
            ],
            'environment' => [
                'setting'    => 'studio',
                'backdrop'   => 'Dark matte slate backdrop with subtle cyan reflection',
                'atmosphere' => 'clean',
            ],
            'color_mood' => [
                'palette_hex' => ['#0f172a', '#38bdf8', '#f59e0b'],
                'temperature' => 'cool',
                'contrast'    => 'high',
                'grade'       => 'teal_orange',
            ],
            'subject_rules' => [
                'preserve'  => ['logo', 'product_shape'],
                'forbidden' => ['watermark', 'deformed_hands'],
            ],
            'style_constraints'   => 'Crisp editorial highlights with clean dark shadows.',
            'confidence'          => 0.92,
            'taxonomy_suggestion' => ['Công nghệ', 'Editorial'],
        ];
    }

    public function test_visual_style_reference_slot_is_registered_as_single_public_image(): void
    {
        /** @var MediaSlotRegistry $slots */
        $slots = app(MediaSlotRegistry::class);
        $rule = $slots->resolve('visual_style.reference');

        $this->assertNotNull($rule);
        $this->assertSame([MediaAsset::KIND_IMAGE], $rule['allowedKinds']);
        $this->assertSame(1, $rule['maxItems']);
        $this->assertSame(MediaAsset::VISIBILITY_PUBLIC, $rule['visibility']);
    }

    public function test_options_returns_dna_fields_aspect_ratios_and_shot_presets(): void
    {
        $admin = $this->admin(['visual.style.view']);

        $res = $this->withHeaders($this->token($admin))
            ->getJson('/api/v1/admin/visual-style/styles/options')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.prompt_version', 1)
            ->assertJsonPath('data.dna_sections', ['composition', 'camera', 'lighting', 'environment', 'color_mood'])
            ->assertJsonPath('data.aspect_ratios', ['16:9', '9:16', '1:1', '4:5']);

        $data = $res->json('data');
        $this->assertArrayHasKey('composition', $data['dna_fields']);
        $this->assertArrayHasKey('color_mood', $data['dna_fields']);
        $this->assertSame(
            'Quy tắc 1/3',
            $data['dna_fields']['composition']['fields']['framing_rule']['value_labels']['rule_of_thirds'] ?? null,
        );
        $this->assertNotEmpty($data['shot_presets']);
        $this->assertSame('hero', $data['shot_presets'][0]['code']);
        $this->assertArrayHasKey('empty_dna', $data);
    }

    public function test_analyze_stateless_does_not_create_visual_style_and_supports_poll_then_save(): void
    {
        Queue::fake();

        $admin = $this->admin(['visual.style.view', 'visual.style.create']);
        $asset = $this->makeAsset(MediaAsset::KIND_IMAGE, 'Cyberpunk Poster');

        $res = $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles/analyze', [
                'reference_media_id' => $asset->id,
                'name'               => 'Neon Cyberpunk Look',
                'description'        => 'Phong cách đèn neon tương phản cao',
            ])
            ->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', SystemTaskRun::STATUS_QUEUED)
            ->assertJsonPath('data.reference_media_id', $asset->id)
            ->assertJsonMissingPath('data.style_id');

        $taskRunId = (string) $res->json('data.task_run_id');

        // Không tạo bản ghi rác trong bảng visual_styles khi chỉ mới giải mã.
        $this->assertSame(0, VisualStyle::query()->count());
        $this->assertDatabaseHas('system_task_runs', [
            'id'          => $taskRunId,
            'module'      => 'visualstyle',
            'task_type'   => 'visual_style.analyze',
            'taskable_id' => (string) $asset->id,
        ]);

        Queue::assertPushedOn('ai-media', AnalyzeVisualStyleJob::class, function (AnalyzeVisualStyleJob $job) use ($asset, $taskRunId) {
            return $job->visualStyleId === null
                && $job->taskRunId === $taskRunId
                && $job->referenceMediaId === $asset->id;
        });

        // Poll khi đang queued.
        $this->withHeaders($this->token($admin))
            ->getJson("/api/v1/admin/visual-style/styles/analyses/{$taskRunId}")
            ->assertOk()
            ->assertJsonPath('data.task_run_id', $taskRunId)
            ->assertJsonPath('data.status', SystemTaskRun::STATUS_QUEUED)
            ->assertJsonPath('data.reference_media_id', $asset->id);

        // Giả lập job hoàn tất và lưu kết quả DNA vào SystemTaskRun.
        $dna = $this->validDna();
        SystemTaskRun::query()->whereKey($taskRunId)->update([
            'status'       => SystemTaskRun::STATUS_COMPLETED,
            'progress'     => 100,
            'completed_at' => now(),
            'meta_json'    => [
                'reference_media_id' => $asset->id,
                'dna_json'           => $dna,
                'analysis_meta_json' => ['model' => 'gemini-2.5-flash', 'provider' => 'gemini'],
            ],
        ]);

        $this->withHeaders($this->token($admin))
            ->getJson("/api/v1/admin/visual-style/styles/analyses/{$taskRunId}")
            ->assertOk()
            ->assertJsonPath('data.status', SystemTaskRun::STATUS_COMPLETED)
            ->assertJsonPath('data.dna_json.lighting.tone', 'moody_cinematic')
            ->assertJsonPath('data.analysis_meta_json.model', 'gemini-2.5-flash');

        // Chỉ khi người dùng bấm Lưu hồ sơ (POST /styles) mới tạo 1 dòng trong visual_styles.
        $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles', [
                'name'                 => 'Neon Cyberpunk Look',
                'slug'                 => 'neon-cyberpunk-look',
                'reference_media_id'   => $asset->id,
                'analysis_task_run_id' => $taskRunId,
                'dna_json'             => $dna,
                'status'               => VisualStyleStatus::Active->value,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.name', 'Neon Cyberpunk Look')
            ->assertJsonPath('data.analysis_meta_json.model', 'gemini-2.5-flash');

        $this->assertSame(1, VisualStyle::query()->count());

        // Poll task không tồn tại -> 404.
        $this->withHeaders($this->token($admin))
            ->getJson('/api/v1/admin/visual-style/styles/analyses/00000000-0000-0000-0000-000000000000')
            ->assertNotFound();
    }

    public function test_analyze_reuses_existing_style_id_and_blocks_archived_style(): void
    {
        Queue::fake();

        $admin = $this->admin(['visual.style.view', 'visual.style.create']);
        $asset1 = $this->makeAsset(MediaAsset::KIND_IMAGE, 'Image 1');
        $asset2 = $this->makeAsset(MediaAsset::KIND_IMAGE, 'Image 2');

        $created = $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles', [
                'name'               => 'Saved Style',
                'reference_media_id' => $asset1->id,
                'dna_json'           => $this->validDna(),
                'status'             => VisualStyleStatus::Active->value,
            ])
            ->assertStatus(201);

        $styleId = (int) $created->json('data.id');

        // Re-analyze với ảnh khác trên hồ sơ đã lưu không tạo thêm bản ghi.
        $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles/analyze', [
                'style_id'           => $styleId,
                'reference_media_id' => $asset2->id,
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.style_id', $styleId)
            ->assertJsonPath('data.style.reference_media_id', $asset2->id);

        $this->assertSame(1, VisualStyle::query()->count());
        $this->assertSame(1, SystemTaskRun::query()->where('taskable_id', (string) $styleId)->count());

        // Đang analyzing bị chặn 422 nếu gọi giải mã song song lần 2.
        $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles/analyze', [
                'style_id'           => $styleId,
                'reference_media_id' => $asset2->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['style_id']);

        // Archived style bị chặn 422 khi gọi analyze lại.
        VisualStyle::query()->whereKey($styleId)->update(['status' => VisualStyleStatus::Archived->value]);

        $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles/analyze', [
                'style_id'           => $styleId,
                'reference_media_id' => $asset2->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['style_id']);
    }

    public function test_analyze_rejects_non_image_media_asset_with_422(): void
    {
        Queue::fake();

        $admin = $this->admin(['visual.style.create']);
        $video = $this->makeAsset(MediaAsset::KIND_VIDEO, 'Sample Video');

        $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles/analyze', [
                'reference_media_id' => $video->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reference_media_id']);

        Queue::assertNothingPushed();
    }

    public function test_store_creates_manual_visual_style_with_dna_slug_taxonomy_reference_and_shots(): void
    {
        $admin = $this->admin(['visual.style.view', 'visual.style.create']);
        $asset = $this->makeAsset(MediaAsset::KIND_IMAGE, 'Noir Studio Ref');
        $cat = Category::query()->create(['name' => 'Công nghệ', 'slug' => 'cong-nghe', 'scope' => 'visual_style']);
        $tag = Tag::query()->create(['name' => 'YouTube', 'slug' => 'youtube', 'scope' => 'visual_style']);

        $res = $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles', [
                'name'               => 'Cinematic Neo-Noir Tech',
                'slug'               => 'cinematic-neo-noir-tech',
                'description'        => 'Phong cách công nghệ tối tương phản cao',
                'reference_media_id' => $asset->id,
                'dna_json'           => $this->validDna(),
                'negative_prompt'    => 'watermark, blurry, deformed hands',
                'status'             => VisualStyleStatus::Active->value,
                'is_enabled'         => true,
                'category_ids'       => [$cat->id],
                'tag_ids'            => [$tag->id],
                'new_tags'           => ['Editorial Dark'],
                'shots'              => [
                    [
                        'code'                   => 'hero',
                        'name'                   => 'Hero Banner',
                        'description'            => 'Ảnh bìa đầu trang',
                        'suggested_aspect_ratio' => '16:9',
                        'prompt_suffix'          => 'ultra crisp hero composition',
                        'sort_order'             => 0,
                        'is_active'              => true,
                    ],
                    [
                        'code'                   => 'social_feed',
                        'name'                   => 'Social Feed',
                        'suggested_aspect_ratio' => '4:5',
                        'sort_order'             => 10,
                        'is_active'              => true,
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Cinematic Neo-Noir Tech')
            ->assertJsonPath('data.slug', 'cinematic-neo-noir-tech')
            ->assertJsonPath('data.status', VisualStyleStatus::Active->value)
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.dna_json.color_mood.palette_hex', ['#0F172A', '#38BDF8', '#F59E0B'])
            ->assertJsonCount(1, 'data.categories')
            ->assertJsonCount(2, 'data.tags')
            ->assertJsonCount(2, 'data.shots');

        $this->assertNotEmpty($res->json('data.compiled_prompt_preview'));
    }

    public function test_store_rejects_invalid_dna_enum_and_duplicate_shot_codes_with_422(): void
    {
        $admin = $this->admin(['visual.style.create']);

        $badDna = $this->validDna();
        $badDna['lighting']['tone'] = 'invalid_tone_value';

        $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles', [
                'name'     => 'Invalid DNA Style',
                'dna_json' => $badDna,
                'shots'    => [
                    ['code' => 'hero', 'name' => 'Hero 1'],
                    ['code' => 'hero', 'name' => 'Hero Duplicate'],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['dna_json', 'shots.1.code']);
    }

    public function test_update_increments_version_preserves_slug_on_name_change_and_syncs_shots(): void
    {
        $admin = $this->admin(['visual.style.view', 'visual.style.create']);
        $asset = $this->makeAsset(MediaAsset::KIND_IMAGE, 'Original Ref');

        $created = $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles', [
                'name'               => 'Studio Minimal',
                'slug'               => 'studio-minimal',
                'reference_media_id' => $asset->id,
                'dna_json'           => $this->validDna(),
                'status'             => VisualStyleStatus::Analyzed->value,
                'shots'              => [
                    ['code' => 'hero', 'name' => 'Hero', 'suggested_aspect_ratio' => '16:9'],
                    ['code' => 'story', 'name' => 'Story', 'suggested_aspect_ratio' => '9:16'],
                ],
            ])
            ->assertStatus(201);

        $styleId = (int) $created->json('data.id');

        // Đổi tên nhưng không gửi slug -> slug giữ nguyên, version tăng lên 2, shots sync lại còn 1.
        $this->withHeaders($this->token($admin))
            ->putJson("/api/v1/admin/visual-style/styles/{$styleId}", [
                'name'   => 'Studio Minimal Updated Name',
                'status' => VisualStyleStatus::Active->value,
                'shots'  => [
                    ['code' => 'hero', 'name' => 'Hero Updated', 'suggested_aspect_ratio' => '16:9'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Studio Minimal Updated Name')
            ->assertJsonPath('data.slug', 'studio-minimal')
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.status', VisualStyleStatus::Active->value)
            ->assertJsonCount(1, 'data.shots')
            ->assertJsonPath('data.shots.0.name', 'Hero Updated');

        // Gửi slug mới tường minh -> slug được cập nhật.
        $this->withHeaders($this->token($admin))
            ->putJson("/api/v1/admin/visual-style/styles/{$styleId}", [
                'slug' => 'studio-minimal-v2',
            ])
            ->assertOk()
            ->assertJsonPath('data.slug', 'studio-minimal-v2')
            ->assertJsonPath('data.version', 3);
    }

    public function test_store_rejects_active_status_when_dna_is_empty_but_allows_draft(): void
    {
        $admin = $this->admin(['visual.style.create']);

        $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles', [
                'name'   => 'Empty Active Style',
                'status' => VisualStyleStatus::Active->value,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['dna_json']);

        $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles', [
                'name'   => 'Empty Draft Style',
                'status' => VisualStyleStatus::Draft->value,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', VisualStyleStatus::Draft->value);
    }

    public function test_index_filters_by_search_status_aspect_ratio_lighting_sort_and_returns_counts(): void
    {
        $admin = $this->admin(['visual.style.view', 'visual.style.create']);

        $noirDna = $this->validDna();
        $noirDna['lighting']['tone'] = 'moody_cinematic';
        $noirDna['confidence'] = 0.95;

        $warmDna = $this->validDna();
        $warmDna['lighting']['tone'] = 'warm_golden';
        $warmDna['confidence'] = 0.72;

        $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles', [
                'name'     => 'Nordic Editorial',
                'dna_json' => $noirDna,
                'status'   => VisualStyleStatus::Active->value,
                'shots'    => [
                    ['code' => 'hero', 'name' => 'Hero', 'suggested_aspect_ratio' => '16:9'],
                ],
            ])
            ->assertStatus(201);

        $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles', [
                'name'     => 'Amber Lifestyle',
                'dna_json' => $warmDna,
                'status'   => VisualStyleStatus::Active->value,
                'shots'    => [
                    ['code' => 'story', 'name' => 'Story', 'suggested_aspect_ratio' => '9:16'],
                ],
            ])
            ->assertStatus(201);

        $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles', [
                'name'   => 'Draft Concept',
                'status' => VisualStyleStatus::Draft->value,
            ])
            ->assertStatus(201);

        // Lọc theo search + status + trả về status_counts toàn bảng.
        $this->withHeaders($this->token($admin))
            ->getJson('/api/v1/admin/visual-style/styles?search=Nordic&status=active')
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.items.0.name', 'Nordic Editorial')
            ->assertJsonPath('data.status_counts.all', 3)
            ->assertJsonPath('data.status_counts.active', 2)
            ->assertJsonPath('data.status_counts.pending', 1);

        // Lọc theo nhóm status=pending.
        $this->withHeaders($this->token($admin))
            ->getJson('/api/v1/admin/visual-style/styles?status=pending')
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.items.0.name', 'Draft Concept');

        // Lọc theo aspect_ratio & lighting_tone.
        $this->withHeaders($this->token($admin))
            ->getJson('/api/v1/admin/visual-style/styles?aspect_ratio=9:16&lighting_tone=warm_golden')
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.items.0.name', 'Amber Lifestyle');

        // Sắp xếp theo tên A-Z & theo độ tin cậy cao nhất.
        $this->withHeaders($this->token($admin))
            ->getJson('/api/v1/admin/visual-style/styles?status=active&sort=name')
            ->assertOk()
            ->assertJsonPath('data.items.0.name', 'Amber Lifestyle')
            ->assertJsonPath('data.items.1.name', 'Nordic Editorial');

        $this->withHeaders($this->token($admin))
            ->getJson('/api/v1/admin/visual-style/styles?status=active&sort=confidence')
            ->assertOk()
            ->assertJsonPath('data.items.0.name', 'Nordic Editorial')
            ->assertJsonPath('data.items.1.name', 'Amber Lifestyle');
    }

    public function test_destroy_deletes_style_releases_slug_and_detaches_media(): void
    {
        $admin = $this->admin(['visual.style.view', 'visual.style.create', 'visual.style.manage']);
        $asset = $this->makeAsset(MediaAsset::KIND_IMAGE, 'To Be Detached');

        $created = $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles', [
                'name'               => 'Temp Style',
                'slug'               => 'temp-style',
                'reference_media_id' => $asset->id,
            ])
            ->assertStatus(201);

        $styleId = (int) $created->json('data.id');

        $this->withHeaders($this->token($admin))
            ->deleteJson("/api/v1/admin/visual-style/styles/{$styleId}")
            ->assertNoContent();

        $this->assertDatabaseMissing('visual_styles', ['id' => $styleId]);
        $this->assertSame(0, MediaAssetUsage::query()->where('linkable_id', $styleId)->count());

        // Slug đã giải phóng có thể dùng lại ngay.
        $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles', [
                'name' => 'Temp Style Again',
                'slug' => 'temp-style',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.slug', 'temp-style');
    }

    public function test_dna_lab_preview_prompt_and_generate_queue_flow(): void
    {
        Queue::fake();

        $admin = $this->admin(['visual.style.view', 'visual.style.create', 'visual.generate']);
        $viewerOnly = $this->admin(['visual.style.view']);

        $created = $this->withHeaders($this->token($admin))
            ->postJson('/api/v1/admin/visual-style/styles', [
                'name'     => 'Lab Style',
                'dna_json' => $this->validDna(),
                'status'   => VisualStyleStatus::Active->value,
                'shots'    => [
                    [
                        'code'                   => 'thumbnail',
                        'name'                   => 'Thumbnail — Ảnh bìa',
                        'suggested_aspect_ratio' => '16:9',
                        'prompt_suffix'          => 'tương phản mạnh, chủ thể nổi bật',
                    ],
                ],
            ])
            ->assertStatus(201);

        $styleId = (int) $created->json('data.id');
        $shotId = (int) $created->json('data.shots.0.id');
        $originalPreview = $created->json('data.compiled_prompt_preview');

        // 1. Preview Prompt 7 lớp đồng bộ, không ghi đè compiled_prompt_preview gốc.
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->token($viewerOnly))
            ->postJson("/api/v1/admin/visual-style/styles/{$styleId}/preview-prompt", [
                'subject'      => 'Ly cà phê sữa đá trên bàn gỗ',
                'shot_id'      => $shotId,
                'aspect_ratio' => '4:5',
                'instructions' => 'chừa khoảng trống bên phải',
            ])
            ->assertOk()
            ->assertJsonPath('data.aspect_ratio', '4:5')
            ->assertJsonPath('data.layers.5_user_instructions', 'chừa khoảng trống bên phải');

        $this->assertSame($originalPreview, VisualStyle::find($styleId)?->compiled_prompt_preview);

        // 2. Thiếu quyền visual.generate bị chặn 403.
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->token($viewerOnly))
            ->postJson("/api/v1/admin/visual-style/styles/{$styleId}/generate", [
                'subject' => 'Ly cà phê sữa đá trên bàn gỗ',
            ])
            ->assertForbidden();

        // 3. Có quyền visual.generate → 202 + đẩy GenerateVisualStyleImageJob lên queue ai-media.
        $this->app['auth']->forgetGuards();
        $gen = $this->withHeaders($this->token($admin))
            ->postJson("/api/v1/admin/visual-style/styles/{$styleId}/generate", [
                'subject'      => 'Ly cà phê sữa đá trên bàn gỗ',
                'shot_id'      => $shotId,
                'aspect_ratio' => '16:9',
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.visual_style_id', $styleId)
            ->assertJsonPath('data.status', SystemTaskRun::STATUS_QUEUED);

        $taskRunId = (string) $gen->json('data.task_run_id');

        Queue::assertPushedOn('ai-media', GenerateVisualStyleImageJob::class, function (GenerateVisualStyleImageJob $job) use ($styleId, $shotId, $taskRunId) {
            return $job->visualStyleId === $styleId
                && $job->shotId === $shotId
                && $job->taskRunId === $taskRunId;
        });

        // 4. Poll trạng thái sinh ảnh qua GET /styles/generations/{taskRun}.
        $this->withHeaders($this->token($admin))
            ->getJson("/api/v1/admin/visual-style/styles/generations/{$taskRunId}")
            ->assertOk()
            ->assertJsonPath('data.task_run_id', $taskRunId)
            ->assertJsonPath('data.status', SystemTaskRun::STATUS_QUEUED);
    }

    public function test_permissions_return_403_when_missing(): void
    {
        $viewerOnly = $this->admin(['visual.style.view']);
        $noPerms = $this->admin([]);
        $asset = $this->makeAsset();

        $this->withHeaders($this->token($noPerms))
            ->getJson('/api/v1/admin/visual-style/styles/options')
            ->assertForbidden();

        $this->withHeaders($this->token($viewerOnly))
            ->postJson('/api/v1/admin/visual-style/styles', ['name' => 'Forbidden Create'])
            ->assertForbidden();

        $this->withHeaders($this->token($viewerOnly))
            ->postJson('/api/v1/admin/visual-style/styles/analyze', ['reference_media_id' => $asset->id])
            ->assertForbidden();
    }
}
