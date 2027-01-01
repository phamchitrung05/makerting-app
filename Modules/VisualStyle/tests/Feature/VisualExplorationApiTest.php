<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiImageRequest;
use Modules\CoreAi\DTOs\AiImageResponse;
use Modules\CoreAi\DTOs\AiSpeechRequest;
use Modules\CoreAi\DTOs\AiSpeechResponse;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\CoreAi\DTOs\AiTranscribeRequest;
use Modules\CoreAi\DTOs\AiTranscribeResponse;
use Modules\Identity\Models\User;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Tests\Concerns\UsesIsolatedMediaDisks;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualExplorationAngle;
use Modules\VisualStyle\Enums\VisualExplorationPackStatus;
use Modules\VisualStyle\Enums\VisualExplorationVariantStatus;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualExplorationVariant;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyle;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test REST API phối đa phương án & hồ sơ gu
 * khách hàng (`VisualExplorationController`):
 * - `GET  /api/v1/admin/visual-style/explorations`
 * - `POST /api/v1/admin/visual-style/explorations/plan`
 * - `GET  /api/v1/admin/visual-style/explorations/{pack}`
 * - `POST /api/v1/admin/visual-style/explorations/{pack}/generate`
 * - `POST /api/v1/admin/visual-style/explorations/{pack}/select`
 * - `GET  /api/v1/admin/visual-style/customers/{customerId}/taste-profile`
 * CÁC HÀM/METHOD TRONG FILE: Kiểm tra quyền, lập bộ, cảnh báo từng mẫu, sinh ảnh, chốt và đọc gu.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Dữ liệu giả → kiểm tra trạng thái HTTP và nội dung JSON.
 * =====================================================================
 */
class VisualExplorationApiTest extends TestCase
{
    use RefreshDatabase;
    use UsesIsolatedMediaDisks;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedMediaDisks();
        config([
            'visualstyle.exploration.queue'                => 'ai-media',
            'visualstyle.exploration.max_concurrency'      => 2,
            'visualstyle.exploration.job_timeout'          => 180,
            'visualstyle.exploration.max_reference_images' => 3,
            'visualstyle.exploration.folder'               => 'visual-explorations',
            'visualstyle.analysis.max_reference_bytes'     => 8 * 1024 * 1024,
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownIsolatedMediaDisks();
        parent::tearDown();
    }

    /**
     * CHỨC NĂNG: Kiểm tra từng endpoint trả 403 khi thiếu quyền và user chỉ có
     * `visual.style.view` bị chặn 403 khi gọi `generate` / `select`.
     */
    public function test_endpoints_require_permissions_and_view_only_cannot_generate_or_select(): void
    {
        [$pack, $variants] = $this->createPackWithVariants(2);
        $noPermHeaders = $this->authHeaders([]);

        $this->getJson('/api/v1/admin/visual-style/explorations', $noPermHeaders)->assertStatus(403);
        $this->postJson('/api/v1/admin/visual-style/explorations/plan', [
            'case_id'    => 'case-perm-1',
            'brief_text' => 'Tem nhãn cà phê mộc',
        ], $noPermHeaders)->assertStatus(403);
        $this->getJson("/api/v1/admin/visual-style/explorations/{$pack->id}", $noPermHeaders)->assertStatus(403);
        $this->postJson("/api/v1/admin/visual-style/explorations/{$pack->id}/generate", [], $noPermHeaders)->assertStatus(403);
        $this->postJson("/api/v1/admin/visual-style/explorations/{$pack->id}/select", [
            'variant_id' => $variants[0]->id,
        ], $noPermHeaders)->assertStatus(403);
        $this->getJson('/api/v1/admin/visual-style/customers/123/taste-profile', $noPermHeaders)->assertStatus(403);

        $viewOnlyHeaders = $this->authHeaders(['visual.style.view']);
        app('auth')->forgetGuards();

        $this->postJson("/api/v1/admin/visual-style/explorations/{$pack->id}/generate", [], $viewOnlyHeaders)
            ->assertStatus(403);
        $this->postJson("/api/v1/admin/visual-style/explorations/{$pack->id}/select", [
            'variant_id' => $variants[0]->id,
        ], $viewOnlyHeaders)->assertStatus(403);

        $this->getJson('/api/v1/admin/visual-style/explorations', $viewOnlyHeaders)->assertStatus(200);
        $this->getJson("/api/v1/admin/visual-style/explorations/{$pack->id}", $viewOnlyHeaders)->assertStatus(200);
        $this->getJson('/api/v1/admin/visual-style/customers/123/taste-profile', $viewOnlyHeaders)->assertStatus(200);
    }

    /**
     * CHỨC NĂNG: Kiểm tra `POST /explorations/plan` báo 422 khi kho rỗng, lỗi validate
     * và trả 201 đúng cấu trúc JSON khi kho đã có Style + chất liệu tối thiểu.
     */
    public function test_plan_validates_inputs_handles_empty_library_and_creates_pack(): void
    {
        $headers = $this->authHeaders(['visual.style.view', 'visual.style.create']);

        // 1. Kho rỗng -> 422 có thông báo tiếng Việt.
        $emptyRes = $this->postJson('/api/v1/admin/visual-style/explorations/plan', [
            'case_id'     => 'case-empty-1',
            'brief_text'  => 'Tem nhãn cà phê rang xay mộc mạc',
            'design_type' => VisualDesignType::PrintLabel->value,
        ], $headers);
        $emptyRes->assertStatus(422);
        $this->assertStringContainsString('Kho chưa có Style hoặc chất liệu phù hợp', (string) $emptyRes->json('message'));

        // 2. Các lỗi validate -> 422.
        $this->postJson('/api/v1/admin/visual-style/explorations/plan', [
            'case_id' => 'case-val-1',
        ], $headers)->assertStatus(422)->assertJsonValidationErrors(['brief_text']);

        $this->postJson('/api/v1/admin/visual-style/explorations/plan', [
            'case_id'    => 'case-val-2',
            'brief_text' => 'Tem nhãn trà sữa',
            'strategy'   => 'unknown_strategy',
        ], $headers)->assertStatus(422)->assertJsonValidationErrors(['strategy']);

        $this->postJson('/api/v1/admin/visual-style/explorations/plan', [
            'case_id'    => 'case-val-3',
            'brief_text' => 'Tem nhãn trà sữa',
            'strategy'   => 'custom',
        ], $headers)->assertStatus(422)->assertJsonValidationErrors(['variant_count']);

        $this->postJson('/api/v1/admin/visual-style/explorations/plan', [
            'case_id'      => 'case-val-4',
            'brief_text'   => 'Tem nhãn trà sữa',
            'aspect_ratio' => '7:3',
        ], $headers)->assertStatus(422)->assertJsonValidationErrors(['aspect_ratio']);

        $this->postJson('/api/v1/admin/visual-style/explorations/plan', [
            'case_id'     => 'case-val-5',
            'brief_text'  => 'Tem nhãn trà sữa',
            'customer_id' => 999999,
        ], $headers)->assertStatus(422)->assertJsonValidationErrors(['customer_id']);

        // 3. Tạo Style + chất liệu tối thiểu -> 201 đúng cấu trúc.
        $this->seedMinimalStylesAndIngredient();

        $res = $this->postJson('/api/v1/admin/visual-style/explorations/plan', [
            'case_id'      => 'case-plan-ok',
            'brief_text'   => 'Tem nhãn cà phê rang xay phong cách màu nước ấm áp',
            'design_type'  => VisualDesignType::PrintLabel->value,
            'strategy'     => 'quick_3',
            'aspect_ratio' => '9:16',
        ], $headers);

        $res->assertStatus(201)
            ->assertJsonStructure([
                'data' => [
                    'pack' => [
                        'id',
                        'case_id',
                        'customer_id',
                        'design_type',
                        'brief_text',
                        'print_profile',
                        'strategy',
                        'strategy_label',
                        'variant_count',
                        'aspect_ratio',
                        'image_model_id',
                        'status',
                        'status_label',
                        'selected_variant_id',
                        'selected_feedback',
                        'selected_at',
                        'estimated_cost_usd',
                        'task_run_id',
                        'created_at',
                        'variants' => [
                            '*' => [
                                'id',
                                'slot_code',
                                'label',
                                'angle_key',
                                'style',
                                'dna_sources',
                                'rationale',
                                'warnings',
                                'prompt',
                                'status',
                                'status_label',
                                'error_message',
                                'is_selected',
                                'image',
                            ],
                        ],
                    ],
                ],
            ])
            ->assertJsonPath('data.pack.case_id', 'case-plan-ok')
            ->assertJsonPath('data.pack.strategy', 'quick_3')
            ->assertJsonPath('data.pack.strategy_label', '3 mẫu nhanh')
            ->assertJsonPath('data.pack.aspect_ratio', '9:16')
            ->assertJsonPath('data.pack.status', 'planned')
            ->assertJsonPath('data.pack.status_label', 'Đã lập công thức');

        $decoded = json_decode((string) $res->getContent(), false);
        $this->assertIsObject($decoded->data->pack->print_profile);
        $this->assertGreaterThanOrEqual(1, count($decoded->data->pack->variants));
    }

    /**
     * CHỨC NĂNG: Kiểm tra cảnh báo màu trên từng thẻ khi lập và mở lại bộ.
     * INPUT: Câu hỏi màu chưa trả lời. OUTPUT: Mã, mức độ và lời nhắc tiếng Việt.
     * SIDE EFFECT: Tạo bộ phương án trong CSDL kiểm thử.
     */
    public function test_color_warnings_are_returned_for_each_variant(): void
    {
        $headers = $this->authHeaders(['visual.style.view', 'visual.style.create']);
        $this->seedMinimalStylesAndIngredient();
        $question = 'Chữ xanh lá hay xanh dương?';
        $api = '/api/v1/admin/visual-style/explorations';
        $pack = $this->postJson($api.'/plan', [
            'case_id' => 'case-color-warning',
            'brief_text' => 'Tem nhãn cà phê chữ xanh',
            'design_type' => VisualDesignType::PrintLabel->value,
            'strategy' => 'quick_3',
            'overrides' => ['color_intent' => ['questions' => [$question]]],
        ], $headers)->assertCreated()->json('data.pack');

        $reopened = $this->getJson($api.'/'.$pack['id'], $headers)->assertOk()->json('data.pack');
        $this->assertNotEmpty($pack['variants']);
        foreach ($pack['variants'] as $index => $variant) {
            $this->assertContains([
                'code' => 'color_intent_unclear', 'severity' => 'warning', 'message' => $question,
            ], $variant['warnings']);
            $this->assertSame($variant['warnings'], $reopened['variants'][$index]['warnings']);
        }
    }

    /**
     * CHỨC NĂNG: Kiểm tra `POST /explorations/{pack}/generate` với gateway giả + queue sync
     * trả 202, `GET show` có `image.url`; chặn `variant_ids` khác pack và model ảnh không hợp lệ.
     */
    public function test_generate_with_sync_queue_and_error_cases(): void
    {
        config(['queue.default' => 'sync']);

        $headers = $this->authHeaders(['visual.style.view', 'visual.style.create']);
        $this->bindFakeImageGateway(fn (): AiImageResponse => new AiImageResponse(
            images: [['mime' => 'image/png', 'data' => $this->pngBinary()]],
        ));

        [$packA] = $this->createPackWithVariants(2, ['case_id' => 'case-gen-a']);
        [$packB, $variantsB] = $this->createPackWithVariants(1, ['case_id' => 'case-gen-b']);
        [$packBadModel] = $this->createPackWithVariants(1, [
            'case_id'        => 'case-gen-bad-model',
            'image_model_id' => 999999,
        ]);

        // variant_ids thuộc pack khác -> 422.
        $this->postJson("/api/v1/admin/visual-style/explorations/{$packA->id}/generate", [
            'variant_ids' => [$variantsB[0]->id],
        ], $headers)->assertStatus(422);

        // Model ảnh không khả dụng -> 422.
        $this->postJson("/api/v1/admin/visual-style/explorations/{$packBadModel->id}/generate", [], $headers)
            ->assertStatus(422);

        // Tạo ảnh thành công -> 202, rồi GET show có image.url.
        $genRes = $this->postJson("/api/v1/admin/visual-style/explorations/{$packA->id}/generate", [], $headers);
        $genRes->assertStatus(202)
            ->assertJsonStructure(['data' => ['pack', 'task_run_id']]);

        $showRes = $this->getJson("/api/v1/admin/visual-style/explorations/{$packA->id}", $headers);
        $showRes->assertStatus(200)
            ->assertJsonPath('data.pack.status', 'ready');

        $variants = $showRes->json('data.pack.variants');
        $this->assertCount(2, $variants);
        foreach ($variants as $variant) {
            $this->assertStringEndsWith('.png', $variant['image']['url'] ?? '');
            $this->assertNotEmpty($variant['image']['thumb_url'] ?? null);
            $this->assertNotEmpty($variant['image']['featured_url'] ?? null);
        }
    }

    /**
     * CHỨC NĂNG: Kiểm tra chốt biến thể B ghép `{"typography":"A"}`, chặn biến thể
     * khác pack (422) và kiểm tra `taste-profile` của khách sau chốt vs khách chưa có hồ sơ.
     */
    public function test_select_variant_with_hybrid_section_and_taste_profile(): void
    {
        $headers = $this->authHeaders(['visual.style.view', 'visual.style.create']);
        $this->seedMinimalStylesAndIngredient();

        $planRes = $this->postJson('/api/v1/admin/visual-style/explorations/plan', [
            'case_id'     => 'case-select-1',
            'brief_text'  => 'Tem nhãn cà phê rang xay thủ công ấm áp',
            'design_type' => VisualDesignType::PrintLabel->value,
            'strategy'    => 'quick_3',
        ], $headers)->assertStatus(201);

        $packId = (int) $planRes->json('data.pack.id');
        $variants = $planRes->json('data.pack.variants');
        $this->assertGreaterThanOrEqual(2, count($variants));

        $customerId = 77;
        VisualExplorationPack::query()->whereKey($packId)->update(['customer_id' => $customerId]);

        $variantB = collect($variants)->firstWhere('slot_code', 'B') ?? $variants[1];
        [, $otherVariants] = $this->createPackWithVariants(1, ['case_id' => 'case-select-other']);

        // Variant thuộc pack khác -> 422 đúng thông báo.
        $this->postJson("/api/v1/admin/visual-style/explorations/{$packId}/select", [
            'variant_id' => $otherVariants[0]->id,
        ], $headers)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Phương án được chọn không thuộc bộ phương án này.');

        // Chốt B ghép typography từ A -> pack chuyển sang selected.
        $selectRes = $this->postJson("/api/v1/admin/visual-style/explorations/{$packId}/select", [
            'variant_id'      => $variantB['id'],
            'feedback'        => 'Chốt bố cục B, giữ chữ của mẫu A',
            'hybrid_sections' => ['typography' => 'A'],
        ], $headers);

        $selectRes->assertStatus(200)
            ->assertJsonPath('data.pack.status', 'selected')
            ->assertJsonPath('data.pack.selected_variant_id', $variantB['id'])
            ->assertJsonPath('data.pack.selected_feedback', 'Chốt bố cục B, giữ chữ của mẫu A');

        // Taste profile của khách có selection_count = 1.
        $profileRes = $this->getJson("/api/v1/admin/visual-style/customers/{$customerId}/taste-profile", $headers);
        $profileRes->assertStatus(200)
            ->assertJsonPath('data.profile.customer_id', $customerId)
            ->assertJsonPath('data.profile.selection_count', 1)
            ->assertJsonPath('data.profile.design_types.0.design_type', VisualDesignType::PrintLabel->value)
            ->assertJsonPath('data.profile.design_types.0.label', VisualDesignType::PrintLabel->label())
            ->assertJsonPath('data.profile.design_types.0.count', 1);

        // Khách chưa có hồ sơ -> profile: null.
        $this->getJson('/api/v1/admin/visual-style/customers/99999/taste-profile', $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.profile', null);
    }

    /**
     * CHỨC NĂNG: Kiểm tra `GET /explorations` lọc theo `case_id`, trả mới nhất trước
     * và số truy vấn SQL không tăng theo số lượng pack (không có N+1).
     */
    public function test_index_filters_by_case_id_and_has_constant_query_count(): void
    {
        $headers = $this->authHeaders(['visual.style.view']);
        [$style] = $this->seedMinimalStylesAndIngredient();
        $asset = $this->createImageAsset();

        $this->createPackWithVariants(2, ['case_id' => 'case-other'], $style->id, $asset->id);
        [$pack1] = $this->createPackWithVariants(2, ['case_id' => 'case-n1'], $style->id, $asset->id);

        // Làm ấm cache quyền/auth trước khi đo số query.
        $this->getJson('/api/v1/admin/visual-style/explorations?case_id=warmup', $headers)->assertStatus(200);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $resOne = $this->getJson('/api/v1/admin/visual-style/explorations?case_id=case-n1', $headers);
        $queriesForOne = count(DB::getQueryLog());
        DB::disableQueryLog();

        $resOne->assertStatus(200)
            ->assertJsonPath('data.total', 1)
            ->assertJsonCount(1, 'data.items');

        [$pack2] = $this->createPackWithVariants(2, ['case_id' => 'case-n1'], $style->id, $asset->id);
        [$pack3] = $this->createPackWithVariants(2, ['case_id' => 'case-n1'], $style->id, $asset->id);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $resThree = $this->getJson('/api/v1/admin/visual-style/explorations?case_id=case-n1', $headers);
        $queriesForThree = count(DB::getQueryLog());
        DB::disableQueryLog();

        $resThree->assertStatus(200)
            ->assertJsonPath('data.total', 3)
            ->assertJsonCount(3, 'data.items')
            ->assertJsonPath('data.items.0.id', $pack3->id)
            ->assertJsonPath('data.items.1.id', $pack2->id)
            ->assertJsonPath('data.items.2.id', $pack1->id);

        $this->assertLessThanOrEqual($queriesForOne, $queriesForThree);
    }

    /* =====================================================================
     * Helpers tạo user/quyền, dữ liệu mẫu và giả lập Gateway
     * ===================================================================== */

    /**
     * CHỨC NĂNG: Tạo user kèm danh sách quyền Spatie (guard `admin`) và trả header Bearer token.
     * INPUT : list<string> $permissions. OUTPUT: array<string, string>.
     */
    private function authHeaders(array $permissions = ['visual.style.view', 'visual.style.create']): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => 'Exploration Tester',
            'email'    => 'exploration-' . uniqid('', true) . '@example.test',
            'password' => Hash::make('secret123'),
        ]);

        foreach ($permissions as $perm) {
            Permission::findOrCreate($perm, 'admin');
            $user->givePermissionTo($perm);
        }

        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    /**
     * CHỨC NĂNG: Tạo 2 VisualStyle active và 1 VisualReference chất liệu tối thiểu để lập pack.
     * INPUT : không. OUTPUT: array{0: VisualStyle, 1: VisualStyle, 2: VisualReference}.
     */
    private function seedMinimalStylesAndIngredient(): array
    {
        $styleA = VisualStyle::query()->create([
            'name'                  => 'Tem Nhãn Cà Phê Mộc',
            'description'           => 'Tem nhãn cà phê rang xay màu nước thủ công ấm áp',
            'schema_version'        => '2.0',
            'design_type'           => VisualDesignType::PrintLabel->value,
            'status'                => VisualStyleStatus::Active->value,
            'is_enabled'            => true,
            'active_version_number' => 1,
            'dna_json'              => [
                'composition'  => ['framing' => 'centered_label'],
                'color_mood'   => ['temperature' => 'warm', 'palette_hex' => ['#8B5E3C', '#E8D6BE']],
                'typography'   => ['style' => 'handwritten', 'weight' => 'medium'],
                'illustration' => ['medium' => 'watercolor'],
                'decoration'   => ['density' => 'botanical'],
            ],
        ]);

        $styleB = VisualStyle::query()->create([
            'name'                  => 'Tem Nhãn Cà Phê Tối Giản',
            'description'           => 'Tem nhãn đồ họa phẳng tối giản hiện đại tương phản cao',
            'schema_version'        => '2.0',
            'design_type'           => VisualDesignType::PrintLabel->value,
            'status'                => VisualStyleStatus::Active->value,
            'is_enabled'            => true,
            'active_version_number' => 1,
            'dna_json'              => [
                'composition'  => ['framing' => 'clean_grid'],
                'color_mood'   => ['temperature' => 'neutral', 'palette_hex' => ['#2B2D42', '#EDF2F4']],
                'typography'   => ['style' => 'sans_serif', 'weight' => 'bold'],
                'illustration' => ['medium' => 'flat_vector'],
                'decoration'   => ['density' => 'minimal'],
            ],
        ]);

        $asset = $this->createImageAsset();
        $ref = VisualReference::query()->create([
            'media_asset_id'      => $asset->id,
            'title'               => 'Chữ viết tay cà phê',
            'ingredient_category' => 'typography',
            'usage_scope'         => VisualReferenceUsageScope::LibraryShared->value,
            'allow_image_gen_ref' => true,
            'status'              => VisualReference::STATUS_READY,
        ]);

        return [$styleA, $styleB, $ref];
    }

    /**
     * CHỨC NĂNG: Tạo 1 bộ phương án kèm N biến thể có sẵn prompt để test API.
     * INPUT : int $count, array<string, mixed> $packOverrides, ?int $styleId, ?int $mediaAssetId.
     * OUTPUT: array{0: VisualExplorationPack, 1: list<VisualExplorationVariant>}.
     */
    private function createPackWithVariants(
        int $count,
        array $packOverrides = [],
        ?int $styleId = null,
        ?int $mediaAssetId = null,
    ): array {
        $pack = VisualExplorationPack::query()->create(array_merge([
            'case_id'       => 'case-explore-' . uniqid(),
            'design_type'   => VisualDesignType::PrintLabel->value,
            'brief_text'    => 'Tem nhãn trà sữa phong cách tối giản',
            'strategy'      => 'balanced_4',
            'variant_count' => $count,
            'aspect_ratio'  => '1:1',
            'status'        => VisualExplorationPackStatus::Planned,
        ], $packOverrides));

        $slots = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];
        $variants = [];

        for ($i = 0; $i < $count; $i++) {
            $slot = $slots[$i] ?? (string) ($i + 1);
            $variants[] = VisualExplorationVariant::query()->create([
                'pack_id'              => $pack->id,
                'slot_code'            => $slot,
                'branch_case_id'       => VisualExplorationVariant::makeBranchCaseId($pack->case_id, $pack->id, $slot),
                'label'                => "Phương án {$slot}",
                'angle_key'            => VisualExplorationAngle::BestFit,
                'style_id'             => $styleId,
                'media_asset_id'       => $mediaAssetId,
                'compiled_prompt_text' => "Prompt biên dịch chi tiết cho phương án {$slot}",
                'negative_prompt_text' => 'watermark, blurry, lowres',
                'status'               => VisualExplorationVariantStatus::Planned,
                'sort_order'           => $i,
            ]);
        }

        return [$pack, $variants];
    }

    /**
     * CHỨC NĂNG: Lưu 1 ảnh PNG thật vào MediaAsset trên disk cô lập của test.
     * INPUT : không. OUTPUT: MediaAsset.
     */
    private function createImageAsset(): MediaAsset
    {
        return app(StoreGeneratedMediaAction::class)->executeContent(
            $this->pngBinary(),
            new StoreGeneratedMediaDto(
                tmpPath: '',
                kind: MediaAsset::KIND_IMAGE,
                title: 'Asset test ' . uniqid(),
                folder: 'visual-explorations',
                visibility: MediaAsset::VISIBILITY_PUBLIC,
                mime: 'image/png',
                dedupe: false,
            ),
        );
    }

    /**
     * CHỨC NĂNG: Tạo ảnh PNG nhị phân thật bằng GD.
     * INPUT : int $width, int $height. OUTPUT: string binary PNG.
     */
    private function pngBinary(int $width = 16, int $height = 12): string
    {
        $image = imagecreatetruecolor($width, $height);
        $color = imagecolorallocate($image, 120, 40, 200);
        imagefill($image, 0, 0, $color);

        ob_start();
        imagepng($image);
        $binary = (string) ob_get_clean();
        imagedestroy($image);

        return $binary;
    }

    /**
     * CHỨC NĂNG: Bind fake CoreAiGatewayContract vào container cho test tạo ảnh.
     * INPUT : callable(AiImageRequest, int): AiImageResponse $handler. OUTPUT: void.
     */
    private function bindFakeImageGateway(callable $handler): void
    {
        $fake = new class($handler) implements CoreAiGatewayContract
        {
            private int $calls = 0;

            public function __construct(private readonly mixed $handler) {}

            public function executeStructured(AiStructuredRequest $req): AiStructuredResponse
            {
                throw new RuntimeException('Not implemented in exploration API test');
            }

            public function generateImage(AiImageRequest $req): AiImageResponse
            {
                $this->calls++;

                return ($this->handler)($req, $this->calls);
            }

            public function synthesizeSpeech(AiSpeechRequest $req): AiSpeechResponse
            {
                throw new RuntimeException('Not implemented in exploration API test');
            }

            public function transcribeAudio(AiTranscribeRequest $req): AiTranscribeResponse
            {
                throw new RuntimeException('Not implemented in exploration API test');
            }

            public function lastRun(): object
            {
                return (object) ['id' => 'run-api-test-' . $this->calls];
            }
        };

        $this->app->instance(CoreAiGatewayContract::class, $fake);
        $this->mock(CoreAiEmbeddingContract::class);
    }
}
