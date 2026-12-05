<?php

namespace Modules\WritingStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Modules\AiAgentStudio\Agents\DynamicStudioAgent;
use Modules\AiAgentStudio\Agents\DynamicStructuredStudioAgent;
use Modules\AiAgentStudio\Jobs\RunStudioAgentJob;
use Modules\Core\Contracts\SafeRemoteFetcherContract;
use Modules\Core\DTOs\RemoteFetchResultDto;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\Identity\Models\User;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\Taxonomy\Models\Category;
use Modules\Taxonomy\Models\Tag;
use Modules\WritingStyle\Enums\SampleSourceType;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Jobs\AnalyzeWritingProfileJob;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\DnaBlueprintService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test Phase 4 — REST API `/api/v1/admin/writing-style`.
 * =====================================================================
 */
class WritingStylePhase4ApiTest extends TestCase
{
    use RefreshDatabase;

    private const PREFIX = '/api/v1/admin/writing-style';

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'writing.profile.view',
            'writing.profile.create',
            'writing.profile.manage',
            'writing.evaluate',
        ] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    private function makeUser(array $perms = []): User
    {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "WS API User {$seq}",
            'email'    => "ws-api-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    private function authHeaders(User $user): array
    {
        app('auth')->forgetGuards();

        return [
            'Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken,
            'Accept'        => 'application/json',
        ];
    }

    /**
     * @return array{0: AiProvider, 1: AiModel}
     */
    private function seedTextModel(): array
    {
        /** @var CredentialVault $vault */
        $vault = app(CredentialVault::class);
        $provider = AiProvider::query()->create([
            'key'               => 'openai-ws-phase4',
            'name'              => 'OpenAI Phase 4',
            'kind'              => AiProvider::KIND_OFFICIAL,
            'driver'            => AiProvider::DRIVER_OPENAI,
            'base_url'          => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-ws-phase4-fake'),
            'is_active'         => true,
        ]);

        $model = AiModel::query()->create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'gpt-4o-mini-api',
            'label'             => 'GPT-4o Mini API',
            'capabilities_json' => [
                AiModel::CAP_TEXT_GENERATION,
                AiModel::CAP_STRUCTURED_OUTPUT,
                AiModel::CAP_TOOL_CALLING,
            ],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);

        return [$provider, $model];
    }

    private function makeFakeDnaPayload(string $quote): array
    {
        $dna = app(DnaBlueprintService::class)->emptyDna();
        $dna['persona_stance']['author_role'] = [
            'value'        => 'brand_host',
            'state'        => 'observed',
            'scope'        => 'single_sample',
            'evidence_ids' => ['ev_01'],
        ];
        $dna['persona_stance']['self_pronouns'] = [
            'value'        => ['nhà em'],
            'state'        => 'observed',
            'scope'        => 'single_sample',
            'evidence_ids' => ['ev_01'],
        ];
        $dna['persona_stance']['audience_pronouns'] = [
            'value'        => ['cả nhà'],
            'state'        => 'observed',
            'scope'        => 'single_sample',
            'evidence_ids' => ['ev_01'],
        ];
        $dna['guardrails_anchors']['source_specific_items'] = ['Tiệm Trà Hoa Cúc', '99k'];
        $dna['guardrails_anchors']['style_anchors'] = [
            ['role' => 'Mở bài', 'excerpt' => $quote],
        ];
        $dna['style_summary'] = 'Giọng chủ tiệm gần gũi, xưng nhà em thân mật.';
        $dna['confidence'] = 0.89;
        $dna['evidence'] = [
            ['id' => 'ev_01', 'sample_index' => 0, 'excerpt' => $quote],
        ];

        return $dna;
    }

    public function test_endpoints_enforce_authentication_and_spatie_permissions(): void
    {
        $this->getJson(self::PREFIX . '/options')->assertUnauthorized();

        $noPermUser = $this->makeUser([]);
        $this->getJson(self::PREFIX . '/options', $this->authHeaders($noPermUser))->assertForbidden();
        $this->getJson(self::PREFIX . '/profiles', $this->authHeaders($noPermUser))->assertForbidden();

        $viewOnlyUser = $this->makeUser(['writing.profile.view']);
        $this->getJson(self::PREFIX . '/options', $this->authHeaders($viewOnlyUser))->assertOk();
        $this->postJson(self::PREFIX . '/profiles', ['name' => 'Test'], $this->authHeaders($viewOnlyUser))->assertForbidden();
        $this->postJson(self::PREFIX . '/profiles/analyze', ['samples' => []], $this->authHeaders($viewOnlyUser))->assertForbidden();

        $profile = WritingProfile::query()->create([
            'name'   => 'Hồ sơ thử quyền',
            'status' => WritingProfileStatus::Draft->value,
        ]);
        $this->deleteJson(self::PREFIX . '/profiles/' . $profile->id, [], $this->authHeaders($viewOnlyUser))->assertForbidden();
    }

    public function test_options_and_sample_extract_work_for_file_and_url(): void
    {
        // Bind fetcher giả lập trước khi route /samples/extract khởi tạo Controller lần đầu.
        $this->instance(SafeRemoteFetcherContract::class, new class implements SafeRemoteFetcherContract
        {
            public function fetch(string $url, array $options = []): RemoteFetchResultDto
            {
                return new RemoteFetchResultDto(
                    status:      200,
                    body:        '<html><head><title>Bài viết từ Blog</title></head><body><article><p>Đoạn văn thứ nhất trích từ web công khai.</p><p>Đoạn thứ hai giữ nguyên ngắt đoạn.</p></article></body></html>',
                    headers:     ['content-type' => 'text/html; charset=utf-8'],
                    finalUrl:    $url,
                    contentType: 'text/html; charset=utf-8',
                );
            }
        });

        [, $model] = $this->seedTextModel();
        $user = $this->makeUser(['writing.profile.view', 'writing.profile.create']);
        $headers = $this->authHeaders($user);

        // 1. GET /options
        $optRes = $this->getJson(self::PREFIX . '/options', $headers);
        $optRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    'prompt_version',
                    'dna_blueprint' => ['schema_version', 'blueprint_hash', 'sections', 'extra_fields'],
                    'empty_dna',
                    'content_types',
                    'statuses',
                    'sample_source_types',
                    'text_models',
                ],
            ]);
        $this->assertSame($model->id, $optRes->json('data.text_models.0.id'));

        // 2. POST /samples/extract với file .txt
        $file = UploadedFile::fake()->createWithContent(
            'bai-mau.txt',
            "Chào cả nhà, hôm nay nhà em có mẻ trà mới thơm lừng luôn nha.\n\nUống một ngụm là tỉnh táo cả ngày."
        );
        $fileRes = $this->post(self::PREFIX . '/samples/extract', ['file' => $file], $headers);
        $fileRes->assertOk()
            ->assertJsonPath('data.source_type', SampleSourceType::File->value)
            ->assertJsonPath('data.source_label', 'bai-mau.txt');
        $this->assertGreaterThan(10, $fileRes->json('data.word_count'));

        // 3. POST /samples/extract với URL giả lập an toàn
        $urlRes = $this->postJson(self::PREFIX . '/samples/extract', [
            'url' => 'https://example.com/bai-viet-hay',
        ], $headers);
        $urlRes->assertOk()
            ->assertJsonPath('data.source_type', SampleSourceType::Url->value)
            ->assertJsonPath('data.source_label', 'Bài viết từ Blog')
            ->assertJsonPath('data.source_url', 'https://example.com/bai-viet-hay');
        $this->assertStringContainsString('Đoạn văn thứ nhất', (string) $urlRes->json('data.raw_content'));
    }

    public function test_analyze_stateless_poll_then_crud_store_update_recompile_and_soft_delete(): void
    {
        [, $model] = $this->seedTextModel();
        $user = $this->makeUser([
            'writing.profile.view',
            'writing.profile.create',
            'writing.profile.manage',
            'writing.evaluate',
        ]);
        $headers = $this->authHeaders($user);

        $cat = Category::query()->create(['name' => 'Bán hàng thân thiện', 'scope' => 'writing_profile', 'slug' => 'ban-hang-than-thien']);
        $tag = Tag::query()->create(['name' => 'Trà thảo mộc', 'scope' => 'writing_profile', 'slug' => 'tra-thao-moc']);

        $sampleText = 'Cả nhà ơi, nay nhà em vừa pha xong mẻ Tiệm Trà Hoa Cúc giá chỉ 99k siêu thơm nha!';
        DynamicStructuredStudioAgent::fake([
            $this->makeFakeDnaPayload($sampleText),
        ]);

        // 1. POST /profiles/analyze (stateless -> không tạo writing_profiles rác)
        $analyzeRes = $this->postJson(self::PREFIX . '/profiles/analyze', [
            'name'         => 'Chủ Tiệm Trà Gần Gũi',
            'content_type' => WritingContentType::SocialPost->value,
            'ai_model_id'  => $model->id,
            'samples'      => [[
                'source_type'  => SampleSourceType::Paste->value,
                'source_label' => 'Mẫu bán trà',
                'raw_content'  => $sampleText,
            ]],
        ], $headers);

        $analyzeRes->assertStatus(202)
            ->assertJsonPath('success', true);
        $taskRunId = (string) $analyzeRes->json('data.task_run_id');
        $this->assertNotEmpty($taskRunId);
        $this->assertSame(0, WritingProfile::count());

        // 2. GET /profiles/analyses/{taskRun}
        $pollRes = $this->getJson(self::PREFIX . '/profiles/analyses/' . $taskRunId, $headers);
        $pollRes->assertOk()
            ->assertJsonPath('data.status', SystemTaskRun::STATUS_COMPLETED)
            ->assertJsonPath('data.dna_json.persona_stance.self_pronouns.value.0', 'nhà em');
        $this->assertNotEmpty($pollRes->json('data.compiled_system_prompt'));

        // 3. POST /profiles (lưu hồ sơ từ analysis_task_run_id + overrides + taxonomy + is_default)
        $storeRes = $this->postJson(self::PREFIX . '/profiles', [
            'name'                 => 'Chủ Tiệm Trà Gần Gũi',
            'slug'                 => 'chu-tiem-tra-gan-gui',
            'content_type'         => WritingContentType::SocialPost->value,
            'analysis_task_run_id' => $taskRunId,
            'status'               => WritingProfileStatus::Active->value,
            'is_default'           => true,
            'category_ids'         => [$cat->id],
            'tag_ids'              => [$tag->id],
            'new_tags'             => ['Thân mật'],
        ], $headers);

        $storeRes->assertCreated()
            ->assertJsonPath('data.slug', 'chu-tiem-tra-gan-gui')
            ->assertJsonPath('data.status', WritingProfileStatus::Active->value)
            ->assertJsonPath('data.is_default', true)
            ->assertJsonCount(1, 'data.samples')
            ->assertJsonCount(1, 'data.categories')
            ->assertJsonCount(2, 'data.tags');

        $profileId = (int) $storeRes->json('data.id');

        // 4. GET /profiles (danh sách + lọc + status_counts)
        $listRes = $this->getJson(self::PREFIX . '/profiles?status=active&content_type=social_post&category_id=' . $cat->id, $headers);
        $listRes->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.status_counts.active', 1)
            ->assertJsonPath('data.items.0.id', $profileId);

        // 5. PUT /profiles/{id} với overrides_json -> tự biên dịch lại compiled_system_prompt + tăng version
        $updateRes = $this->putJson(self::PREFIX . '/profiles/' . $profileId, [
            'overrides_json' => [
                'persona_stance' => [
                    'self_pronouns' => ['bên mình'],
                ],
            ],
        ], $headers);

        $updateRes->assertOk()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.effective_dna_json.persona_stance.self_pronouns.value.0', 'bên mình');
        $this->assertStringContainsString('bên mình', (string) $updateRes->json('data.compiled_system_prompt'));

        // 6. DELETE /profiles/{id} (xóa mềm)
        $this->deleteJson(self::PREFIX . '/profiles/' . $profileId, [], $headers)->assertNoContent();
        $this->assertSoftDeleted('writing_profiles', ['id' => $profileId]);
        $this->getJson(self::PREFIX . '/profiles/' . $profileId, $headers)->assertNotFound();
    }

    public function test_analyze_bound_profile_and_dna_lab_endpoints(): void
    {
        Queue::fake();

        [, $model] = $this->seedTextModel();
        $user = $this->makeUser(['writing.profile.view', 'writing.evaluate']);
        $headers = $this->authHeaders($user);

        $profile = WritingProfile::query()->create([
            'name'         => 'Hồ sơ Re-Analyze & Lab',
            'content_type' => WritingContentType::SocialPost->value,
            'language'     => 'vi',
            'status'       => WritingProfileStatus::Active->value,
            'is_active'    => true,
            'dna_json'     => $this->makeFakeDnaPayload('Cả nhà ơi, nay nhà em lên mẫu mới cực xinh nha!'),
        ]);
        $profile->samples()->create([
            'source_type'  => SampleSourceType::Paste->value,
            'source_label' => 'Mẫu gốc',
            'raw_content'  => 'Cả nhà ơi, nay nhà em lên mẫu mới cực xinh nha!',
            'word_count'   => 12,
            'sort_order'   => 0,
        ]);

        // 1. POST /profiles/analyze gắn writing_profile_id (tái phân tích dùng samples có sẵn)
        $reAnalyzeRes = $this->postJson(self::PREFIX . '/profiles/analyze', [
            'writing_profile_id' => $profile->id,
            'ai_model_id'        => $model->id,
        ], $headers);

        $reAnalyzeRes->assertStatus(202)
            ->assertJsonPath('data.writing_profile_id', $profile->id)
            ->assertJsonPath('data.status', WritingProfileStatus::Analyzing->value);

        $analyzeTaskId = (string) $reAnalyzeRes->json('data.task_run_id');
        Queue::assertPushedOn('ai-agent', AnalyzeWritingProfileJob::class, function (AnalyzeWritingProfileJob $job) use ($profile, $analyzeTaskId): bool {
            return $job->writingProfileId === $profile->id && $job->taskRunId === $analyzeTaskId;
        });

        // Chặn gọi analyze trùng khi hồ sơ đang ở trạng thái analyzing.
        $this->postJson(self::PREFIX . '/profiles/analyze', [
            'writing_profile_id' => $profile->id,
        ], $headers)->assertStatus(422);

        // Chuyển lại active (refresh từ DB trước vì instance cũ đang giữ status=active trong bộ nhớ).
        $profile->refresh();
        $profile->markActive();

        // 2. POST /profiles/{profile}/dna-lab
        DynamicStudioAgent::fake([
            'Cả nhà ơi, nhà em vừa có trà thảo mộc thanh mát uống buổi chiều cực dịu nha!',
        ]);

        $labRes = $this->postJson(self::PREFIX . '/profiles/' . $profile->id . '/dna-lab', [
            'topic'          => 'Giới thiệu trà thảo mộc buổi chiều',
            'platform'       => WritingContentType::SocialPost->value,
            'provided_facts' => ['Thanh mát buổi chiều', 'Không caffeine'],
            'cta'            => 'Nhắn tin để thử ngay',
            'length'         => 140,
            'ai_model_id'    => $model->id,
        ], $headers);

        $labRes->assertStatus(202)
            ->assertJsonPath('data.writing_profile_id', $profile->id);
        $labTaskId = (string) $labRes->json('data.task_run_id');

        Queue::assertPushedOn('ai-agent', RunStudioAgentJob::class);

        // 3. GET /profiles/dna-lab/{taskRun}
        $labPoll = $this->getJson(self::PREFIX . '/profiles/dna-lab/' . $labTaskId, $headers);
        $labPoll->assertOk()
            ->assertJsonPath('data.writing_profile_id', $profile->id)
            ->assertJsonPath('data.brief.topic', 'Giới thiệu trà thảo mộc buổi chiều')
            ->assertJsonPath('data.brief.length', 'khoảng 140 từ');

        // 404 cho taskRun không tồn tại.
        $this->getJson(self::PREFIX . '/profiles/dna-lab/00000000-0000-0000-0000-000000000000', $headers)
            ->assertNotFound();
    }
}
