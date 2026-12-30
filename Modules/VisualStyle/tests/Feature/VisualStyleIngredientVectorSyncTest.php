<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\CoreAi\DTOs\AiEmbeddingRequest;
use Modules\CoreAi\DTOs\AiEmbeddingResponse;
use Modules\CoreAi\DTOs\AiUsageDto;
use Modules\VisualStyle\DTOs\VisualStyleMatchRequestDto;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleEmbedding;
use Modules\VisualStyle\Models\VisualStyleReference;
use Modules\VisualStyle\Services\Embedding\VisualIngredientVectorSyncService;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingTextBuilder;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchScorer;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchService;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 1.2 — Tài liệu vector chất liệu rời,
 * lọc `searchTopK` theo ngăn/`requireStyle`, chống lấn chỗ khi tìm Style,
 * dịch vụ đồng bộ hàng loạt và lệnh Artisan `visual-style:sync-ingredient-vectors`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(): giả lập `CoreAiEmbeddingContract` và `PythonEngineClientContract` (offline fallback PHP).
 * - test_standalone_ingredient_keeps_null_design_type_forces_primary_dna_and_scrubs_pii():
 *   kiểm thử chất liệu rời `typography` & `decoration_motif` giữ `design_type = null`,
 *   vẫn đưa nhóm DNA chính dù `not_applicable`, không rò rỉ thương hiệu/SĐT.
 * - test_attached_ingredient_and_full_design_keep_existing_design_type_rules():
 *   kiểm thử chất liệu đã gắn Style, có truyền `$designType` và `full_design`.
 * - test_content_hash_is_stable_on_resync_and_changes_when_metadata_updates():
 *   kiểm thử hash ổn định không gọi lại API và đổi hash khi sửa mô tả/tiêu đề/thẻ.
 * - test_search_top_k_filters_by_ingredient_categories_require_style_and_keeps_legacy_behavior():
 *   kiểm thử `searchTopK` theo ngăn, `requireStyle` và gọi kiểu cũ.
 * - test_style_matching_is_not_crowded_out_by_fifty_closer_standalone_ingredients():
 *   kiểm thử 50 chất liệu rời giống brief hơn không chiếm mất 40 chỗ tìm Style.
 * - test_sync_command_runs_normal_category_force_and_fills_missing_descriptions():
 *   kiểm thử lệnh chạy thường, `--category`, `--force` và tự sinh mô tả mẫu cũ.
 * - test_sync_command_rejects_invalid_category_and_disabled_embedding():
 *   kiểm thử lệnh trả lỗi tiếng Việt và mã `FAILURE` khi ngăn sai hoặc embedding tắt.
 * - test_sync_command_aborts_early_after_five_consecutive_failures_and_continues_on_single_error():
 *   kiểm thử không dừng khi lỗi đơn lẻ và dừng sớm khi lỗi 5 mẫu liên tiếp.
 * =====================================================================
 */
class VisualStyleIngredientVectorSyncTest extends TestCase
{
    use RefreshDatabase;

    private object $fakeEmbeddingGateway;

    /**
     * CHỨC NĂNG: Chuẩn bị giả lập Embedding API và Python Engine offline trước mỗi test.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: bind fake contract vào container.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('visualstyle.embedding.enabled', true);
        $this->bindOfflinePythonClient();
        $this->bindFakeEmbeddingGateway();
    }

    /**
     * CHỨC NĂNG: Chất liệu rời giữ `design_type = null` ở DTO/DB/metadata, không gọi `forDesignType()`,
     *            luôn giữ nhóm DNA chính kể cả `not_applicable` và gột sạch thương hiệu/SĐT trong tiêu đề/thẻ/mô tả.
     */
    public function test_standalone_ingredient_keeps_null_design_type_forces_primary_dna_and_scrubs_pii(): void
    {
        $typoRef = $this->createReferenceWithAnalysis(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ cọ nghệ thuật Trà Sữa Mây 0909123456',
            searchDescription: 'Kiểu chữ cọ mềm cho Trà Sữa Mây liên hệ 0987654321',
            tags: ['chữ cọ', 'Trà Sữa Mây', '0912345678', 'thư pháp'],
            rawDna: [
                'style_summary' => 'Nét chữ cọ viết tay của Trà Sữa Mây nổi bật',
                'section_states' => [
                    'typography' => VisualStyleDnaAdapter::STATE_NOT_APPLICABLE,
                    'camera'     => VisualStyleDnaAdapter::STATE_APPLICABLE,
                ],
                'typography' => [
                    'font_group'   => 'brush_script',
                    'weight'       => 'bold',
                    'letter_shape' => 'organic',
                ],
                'camera' => [
                    'render_mode' => 'flat_2d',
                    'lens_type'   => '50mm_prime',
                ],
            ],
            exclusions: [
                'brand_names' => ['Trà Sữa Mây'],
            ],
        );

        $decorRef = $this->createReferenceWithAnalysis(
            category: VisualIngredientCategory::DecorationMotif->value,
            title: 'Viền hoa cúc Cà Phê Phố 0901112233',
            searchDescription: 'Họa tiết hoa lá mềm mại của Cà Phê Phố',
            tags: ['hoa cúc', 'Cà Phê Phố', '0901112233', 'viền cổ điển'],
            rawDna: [
                'style_summary' => 'Họa tiết hoa lá mảnh trang trí góc',
                'section_states' => [
                    'decoration' => VisualStyleDnaAdapter::STATE_NOT_APPLICABLE,
                ],
                'decoration' => [
                    'density'      => 'balanced',
                    'motif_groups' => ['floral', 'leaves'],
                    'placement'    => 'corners',
                ],
            ],
            exclusions: [
                'brand_names' => ['Cà Phê Phố'],
            ],
        );

        /** @var VisualStyleEmbeddingTextBuilder $builder */
        $builder = $this->app->make(VisualStyleEmbeddingTextBuilder::class);
        /** @var VisualStyleEmbeddingService $embeddingService */
        $embeddingService = $this->app->make(VisualStyleEmbeddingService::class);

        $typoDoc = $builder->buildForReference($typoRef);
        $this->assertNull($typoDoc->designType);
        $this->assertNull($typoDoc->visualStyleId);
        $this->assertNull($typoDoc->metadata['design_type']);
        $this->assertSame('typography', $typoDoc->metadata['ingredient_category']);
        $this->assertSame('Chữ cọ nghệ thuật', $typoDoc->metadata['title']);
        $this->assertStringNotContainsString('design_type:', $typoDoc->indexedText);
        $this->assertStringContainsString('ingredient_category: typography (Kiểu chữ (Typography))', $typoDoc->indexedText);
        $this->assertStringContainsString('title: Chữ cọ nghệ thuật', $typoDoc->indexedText);
        $this->assertStringContainsString('search_description:', $typoDoc->indexedText);
        $this->assertStringContainsString('tags: chữ cọ, thư pháp', $typoDoc->indexedText);
        $this->assertStringContainsString('typography: font_group=brush_script', $typoDoc->indexedText);
        $this->assertStringContainsString('lens_type=50mm_prime', $typoDoc->indexedText);
        $this->assertStringNotContainsString('Trà Sữa Mây', $typoDoc->indexedText);
        $this->assertStringNotContainsString('0909123456', $typoDoc->indexedText);
        $this->assertStringNotContainsString('0987654321', $typoDoc->indexedText);
        $this->assertStringNotContainsString('0912345678', $typoDoc->indexedText);

        $savedTypo = $embeddingService->syncReference($typoRef);
        $this->assertNotNull($savedTypo);
        $this->assertNull($savedTypo->design_type);
        $this->assertNull($savedTypo->visual_style_id);
        $this->assertNull($savedTypo->metadata_json['design_type']);
        $this->assertSame('typography', $savedTypo->metadata_json['ingredient_category']);
        $this->assertSame('Chữ cọ nghệ thuật', $savedTypo->metadata_json['title']);

        $decorDoc = $builder->buildForReference($decorRef);
        $this->assertNull($decorDoc->designType);
        $this->assertNull($decorDoc->metadata['design_type']);
        $this->assertStringNotContainsString('design_type:', $decorDoc->indexedText);
        $this->assertStringContainsString('ingredient_category: decoration_motif (Họa tiết trang trí)', $decorDoc->indexedText);
        $this->assertStringContainsString('decoration: density=balanced; motif_groups=floral, leaves; placement=corners', $decorDoc->indexedText);
        $this->assertStringNotContainsString('Cà Phê Phố', $decorDoc->indexedText);
        $this->assertStringNotContainsString('0901112233', $decorDoc->indexedText);

        $savedDecor = $embeddingService->syncReference($decorRef);
        $this->assertNotNull($savedDecor);
        $this->assertNull($savedDecor->design_type);
    }

    /**
     * CHỨC NĂNG: Chất liệu đã gắn Style, chất liệu được truyền `$designType` và `full_design`
     *            vẫn giữ cách tính `design_type` như cũ.
     */
    public function test_attached_ingredient_and_full_design_keep_existing_design_type_rules(): void
    {
        $style = $this->createActiveStyle('Phong cách tem nhãn 2D mẫu', VisualDesignType::PrintLabel->value);

        $attachedTypoRef = $this->createReferenceWithAnalysis(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ in tem gắn style',
            rawDna: [
                'typography' => ['font_group' => 'rounded_sans', 'weight' => 'bold'],
                'camera'     => ['render_mode' => 'flat_2d', 'lens_type' => '50mm_prime'],
            ],
        );
        VisualStyleReference::query()->create([
            'visual_style_id'     => $style->id,
            'visual_reference_id' => $attachedTypoRef->id,
            'role'                => VisualReferenceRole::TypographyOnly->value,
            'is_negative_example' => false,
            'review_state'        => VisualStyleReference::REVIEW_APPROVED,
        ]);
        $attachedTypoRef = $attachedTypoRef->fresh(['latestAnalysis', 'styleLinks.style']);

        $unattachedTypoWithExplicitType = $this->createReferenceWithAnalysis(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ rời truyền design_type tường minh',
            rawDna: [
                'typography' => ['font_group' => 'clean_sans'],
            ],
        );

        $fullDesignRef = $this->createReferenceWithAnalysis(
            category: VisualIngredientCategory::FullDesign->value,
            title: 'Mẫu trọn bộ chưa gắn style',
            rawDna: [
                'style_summary' => 'Ảnh chụp sản phẩm ánh sáng tự nhiên',
                'lighting'      => ['lighting_mode' => 'natural'],
            ],
        );

        /** @var VisualStyleEmbeddingTextBuilder $builder */
        $builder = $this->app->make(VisualStyleEmbeddingTextBuilder::class);
        /** @var VisualStyleEmbeddingService $embeddingService */
        $embeddingService = $this->app->make(VisualStyleEmbeddingService::class);

        $attachedDoc = $builder->buildForReference($attachedTypoRef);
        $this->assertSame(VisualDesignType::PrintLabel->value, $attachedDoc->designType);
        $this->assertSame($style->id, $attachedDoc->visualStyleId);
        $this->assertSame(VisualDesignType::PrintLabel->value, $attachedDoc->metadata['design_type']);
        $this->assertStringContainsString('design_type: print_label (Tem nhãn 2D)', $attachedDoc->indexedText);
        // Vì đã gắn Style `print_label`, `forDesignType()` phải được gọi và loại bỏ `camera.lens_type`.
        $this->assertStringNotContainsString('lens_type=50mm_prime', $attachedDoc->indexedText);

        $savedAttached = $embeddingService->syncReference($attachedTypoRef);
        $this->assertNotNull($savedAttached);
        $this->assertSame(VisualDesignType::PrintLabel->value, $savedAttached->design_type);

        $explicitDoc = $builder->buildForReference($unattachedTypoWithExplicitType, null, VisualDesignType::Logo->value);
        $this->assertSame(VisualDesignType::Logo->value, $explicitDoc->designType);
        $this->assertSame(VisualDesignType::Logo->value, $explicitDoc->metadata['design_type']);
        $this->assertStringContainsString('design_type: logo', $explicitDoc->indexedText);

        $fullDoc = $builder->buildForReference($fullDesignRef);
        $this->assertSame(VisualDesignType::ProductPhoto->value, $fullDoc->designType);
        $this->assertSame(VisualDesignType::ProductPhoto->value, $fullDoc->metadata['design_type']);
        $this->assertStringContainsString('design_type: product_photo', $fullDoc->indexedText);
        $this->assertStringContainsString('ingredient_category: full_design (Mẫu khách đã chốt)', $fullDoc->indexedText);

        $savedFull = $embeddingService->syncReference($fullDesignRef);
        $this->assertNotNull($savedFull);
        $this->assertSame(VisualDesignType::ProductPhoto->value, $savedFull->design_type);
    }

    /**
     * CHỨC NĂNG: `content_hash` ổn định khi sync lại không đổi dữ liệu (không gọi thêm API),
     *            và thay đổi khi sửa `search_description` / `title` / `tags_json`.
     */
    public function test_content_hash_is_stable_on_resync_and_changes_when_metadata_updates(): void
    {
        $ref = $this->createReferenceWithAnalysis(
            category: VisualIngredientCategory::LayoutFrame->value,
            title: 'Khung viền đôi tối giản',
            searchDescription: 'Bố cục cân đối với khung viền mảnh bo góc nhẹ',
            tags: ['khung viền', 'tối giản'],
            rawDna: [
                'composition' => ['layout_mode' => 'centered', 'alignment' => 'center'],
            ],
        );

        /** @var VisualStyleEmbeddingService $embeddingService */
        $embeddingService = $this->app->make(VisualStyleEmbeddingService::class);

        $first = $embeddingService->syncReference($ref);
        $this->assertNotNull($first);
        $this->assertSame(1, $this->fakeEmbeddingGateway->callCount);

        $second = $embeddingService->syncReference($ref->fresh(['latestAnalysis', 'styleLinks.style']));
        $this->assertNotNull($second);
        $this->assertSame($first->content_hash, $second->content_hash);
        $this->assertSame(1, $this->fakeEmbeddingGateway->callCount);

        $ref->update(['search_description' => 'Bố cục chia hai cột bất đối xứng dùng cho menu gấp']);
        $third = $embeddingService->syncReference($ref->fresh(['latestAnalysis', 'styleLinks.style']));
        $this->assertNotNull($third);
        $this->assertNotSame($first->content_hash, $third->content_hash);
        $this->assertSame(2, $this->fakeEmbeddingGateway->callCount);
    }

    /**
     * CHỨC NĂNG: `searchTopK` lọc chính xác theo `$ingredientCategories` (SQL `library_shared` + chưa `revoked`),
     *            theo `$requireStyle`, và giữ nguyên kết quả khi gọi theo chữ ký cũ.
     */
    public function test_search_top_k_filters_by_ingredient_categories_require_style_and_keeps_legacy_behavior(): void
    {
        $style = $this->createActiveStyle('Style minh họa màu nước', VisualDesignType::Illustration->value);
        $typoOk = $this->createReferenceWithAnalysis(
            category: VisualIngredientCategory::Typography->value,
            title: 'Kiểu chữ viết tay hợp lệ',
        );
        $decorOk = $this->createReferenceWithAnalysis(
            category: VisualIngredientCategory::DecorationMotif->value,
            title: 'Họa tiết hoa hợp lệ',
        );
        $typoCaseOnly = $this->createReferenceWithAnalysis(
            category: VisualIngredientCategory::Typography->value,
            title: 'Kiểu chữ ảnh khách riêng',
            usageScope: VisualReferenceUsageScope::CaseOnly->value,
        );
        $typoRevoked = $this->createReferenceWithAnalysis(
            category: VisualIngredientCategory::Typography->value,
            title: 'Kiểu chữ đã thu hồi',
            status: VisualReference::STATUS_REVOKED,
        );

        $this->insertVectorRow(VisualStyleEmbedding::TYPE_STYLE_DNA, $style->id, $style->id, null, VisualDesignType::Illustration->value, [0.95, 0.3122, 0.0, 0.0]);
        $this->insertVectorRow(VisualStyleEmbedding::TYPE_REFERENCE_DNA, $typoOk->id, null, $typoOk->id, null, [1.0, 0.0, 0.0, 0.0]);
        $this->insertVectorRow(VisualStyleEmbedding::TYPE_REFERENCE_DNA, $decorOk->id, null, $decorOk->id, null, [0.99, 0.141, 0.0, 0.0]);
        $this->insertVectorRow(VisualStyleEmbedding::TYPE_REFERENCE_DNA, $typoCaseOnly->id, null, $typoCaseOnly->id, null, [0.98, 0.199, 0.0, 0.0]);
        $this->insertVectorRow(VisualStyleEmbedding::TYPE_REFERENCE_DNA, $typoRevoked->id, null, $typoRevoked->id, null, [0.97, 0.243, 0.0, 0.0]);

        /** @var VisualStyleEmbeddingService $embeddingService */
        $embeddingService = $this->app->make(VisualStyleEmbeddingService::class);
        $queryVec = [1.0, 0.0, 0.0, 0.0];

        // 1. Gọi kiểu cũ (không truyền 2 tham số mới): trả đủ mọi dòng khớp như trước.
        $legacyHits = $embeddingService->searchTopK(
            $queryVec,
            [VisualStyleEmbedding::TYPE_STYLE_DNA, VisualStyleEmbedding::TYPE_REFERENCE_DNA],
            null,
            10,
            0.0,
            'fake:test-embed-v1:4',
        );
        $this->assertCount(5, $legacyHits);

        // 2. Lọc theo ngăn `typography`: chỉ lấy mẫu `library_shared` và chưa `revoked`.
        $typoHits = $embeddingService->searchTopK(
            queryVector: $queryVec,
            entityTypes: [VisualStyleEmbedding::TYPE_STYLE_DNA, VisualStyleEmbedding::TYPE_REFERENCE_DNA],
            designType: null,
            topK: 10,
            minScore: 0.0,
            profileKey: 'fake:test-embed-v1:4',
            ingredientCategories: [VisualIngredientCategory::Typography->value],
        );
        $this->assertCount(1, $typoHits);
        $this->assertSame($typoOk->id, $typoHits[0]['visual_reference_id']);

        // 3. Lọc theo `requireStyle: true`: chỉ lấy bản ghi có `visual_style_id`.
        $styleOnlyHits = $embeddingService->searchTopK(
            queryVector: $queryVec,
            entityTypes: [VisualStyleEmbedding::TYPE_STYLE_DNA, VisualStyleEmbedding::TYPE_REFERENCE_DNA],
            designType: null,
            topK: 10,
            minScore: 0.0,
            profileKey: 'fake:test-embed-v1:4',
            requireStyle: true,
        );
        $this->assertCount(1, $styleOnlyHits);
        $this->assertSame($style->id, $styleOnlyHits[0]['visual_style_id']);
    }

    /**
     * CHỨC NĂNG: Tìm Style qua `VisualStyleMatchService` không bị 50 chất liệu rời có vector gần brief hơn
     *            chiếm hết 40 vị trí top-K của kênh vector.
     */
    public function test_style_matching_is_not_crowded_out_by_fifty_closer_standalone_ingredients(): void
    {
        $this->bindFakeEmbeddingGateway(
            vectorResolver: static function (string $text, string $taskType): array {
                if ($taskType === 'RETRIEVAL_QUERY') {
                    return [1.0, 0.0, 0.0, 0.0];
                }

                return [0.75, 0.6614378, 0.0, 0.0];
            },
        );

        $style = $this->createActiveStyle('Tem thủ công giấy dó', VisualDesignType::PrintLabel->value, [
            'style_summary' => 'Nét vẽ thủ công cổ truyền giấy dó',
            'typography'    => ['font_group' => 'classic_serif'],
            'camera'        => ['render_mode' => 'flat_2d'],
        ]);

        // Vector của Style có cosine = 0.75 so với query [1, 0, 0, 0].
        $this->insertVectorRow(
            VisualStyleEmbedding::TYPE_STYLE_DNA,
            $style->id,
            $style->id,
            null,
            VisualDesignType::PrintLabel->value,
            [0.75, 0.6614378, 0.0, 0.0],
        );

        // 50 chất liệu rời có vector [1, 0, 0, 0] (cosine = 1.0, giống brief hơn Style!).
        for ($i = 1; $i <= 50; $i++) {
            $ref = $this->createReferenceWithAnalysis(
                category: $i % 2 === 0
                    ? VisualIngredientCategory::Typography->value
                    : VisualIngredientCategory::DecorationMotif->value,
                title: "Chất liệu rời số {$i}",
            );
            $this->insertVectorRow(
                VisualStyleEmbedding::TYPE_REFERENCE_DNA,
                $ref->id,
                null,
                $ref->id,
                null,
                [1.0, 0.0, 0.0, 0.0],
            );
        }

        /** @var VisualStyleEmbeddingService $embeddingService */
        $embeddingService = $this->app->make(VisualStyleEmbeddingService::class);

        // Kiểm chứng đối chiếu: nếu không truyền `requireStyle: true`, 40 chỗ đầu bị chất liệu rời chiếm trọn.
        $unfilteredTop40 = $embeddingService->searchTopK(
            queryVector: [1.0, 0.0, 0.0, 0.0],
            entityTypes: [VisualStyleEmbedding::TYPE_STYLE_DNA, VisualStyleEmbedding::TYPE_REFERENCE_DNA],
            designType: null,
            topK: 40,
            minScore: 0.15,
            profileKey: 'fake:test-embed-v1:4',
            requireStyle: false,
        );
        $this->assertCount(40, $unfilteredTop40);
        $this->assertSame([], array_values(array_filter($unfilteredTop40, static fn (array $h): bool => $h['visual_style_id'] !== null)));

        /** @var VisualStyleMatchService $matchService */
        $matchService = $this->app->make(VisualStyleMatchService::class);

        // Dùng truy vấn không trùng từ khóa với Style để khẳng định điểm đến từ kênh vector.
        $result = $matchService->match(new VisualStyleMatchRequestDto(
            queryText: 'ý tưởng trình bày độc đáo dành cho ấn phẩm mùa xuân',
            designType: null,
            topK: 3,
            persist: false,
        ));

        $this->assertSame('matched', $result->decision);
        $this->assertNotEmpty($result->candidates);
        $this->assertSame($style->id, $result->candidates[0]['style_id']);
        $this->assertGreaterThanOrEqual(0.5, $result->candidates[0]['channel_scores']['description']);
    }

    /**
     * CHỨC NĂNG: Lệnh `visual-style:sync-ingredient-vectors` hoạt động đúng ở chế độ thường,
     *            `--category`, `--force` và tự điền `search_description` còn trống cho mẫu cũ.
     */
    public function test_sync_command_runs_normal_category_force_and_fills_missing_descriptions(): void
    {
        $typoOld = $this->createReferenceWithAnalysis(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ cọ cũ chưa có mô tả',
            searchDescription: null,
            tags: null,
            rawDna: [
                'style_summary'   => 'Kiểu chữ cọ nét đậm hiện đại',
                'typography'      => ['font_group' => 'brush_script', 'weight' => 'bold'],
                'tag_suggestions' => ['chữ cọ', 'nét đậm'],
            ],
        );
        $decorOld = $this->createReferenceWithAnalysis(
            category: VisualIngredientCategory::DecorationMotif->value,
            title: 'Họa tiết hoa sen cũ',
            searchDescription: null,
            rawDna: [
                'style_summary' => 'Họa tiết hoa sen vẽ nét mảnh',
                'decoration'    => ['density' => 'sparse', 'motif_groups' => ['floral']],
            ],
        );
        // Các mẫu không đủ điều kiện đồng bộ: `case_only`, `revoked`, chưa có phân tích.
        $caseOnlyRef = $this->createReferenceWithAnalysis(
            category: VisualIngredientCategory::Typography->value,
            title: 'Mẫu riêng của khách',
            usageScope: VisualReferenceUsageScope::CaseOnly->value,
        );
        $revokedRef = $this->createReferenceWithAnalysis(
            category: VisualIngredientCategory::Typography->value,
            title: 'Mẫu đã thu hồi',
            status: VisualReference::STATUS_REVOKED,
        );
        $noAnalysisRef = VisualReference::query()->create([
            'title'               => 'Mẫu chưa phân tích',
            'ingredient_category' => VisualIngredientCategory::Typography->value,
            'usage_scope'         => VisualReferenceUsageScope::LibraryShared->value,
            'status'              => VisualReference::STATUS_READY,
        ]);

        // 1. Chạy với `--category=typography`: chỉ đồng bộ `typoOld`, tự điền `search_description`.
        $this->artisan('visual-style:sync-ingredient-vectors', ['--category' => 'typography'])
            ->expectsOutputToContain('tổng 1 | đã đồng bộ 1 | bỏ qua 0 | lỗi 0')
            ->assertExitCode(0);

        $typoOld->refresh();
        $decorOld->refresh();
        $this->assertNotNull($typoOld->indexed_at);
        $this->assertNotEmpty($typoOld->search_description);
        $this->assertNotEmpty($typoOld->tags_json);
        $this->assertNull($decorOld->indexed_at);
        $this->assertNull($caseOnlyRef->fresh()->indexed_at);
        $this->assertNull($revokedRef->fresh()->indexed_at);
        $this->assertNull($noAnalysisRef->fresh()->indexed_at);

        // 2. Chạy thường toàn kho: bỏ qua `typoOld` (đã có `indexed_at`), đồng bộ `decorOld`.
        $this->artisan('visual-style:sync-ingredient-vectors')
            ->expectsOutputToContain('tổng 2 | đã đồng bộ 1 | bỏ qua 1 | lỗi 0')
            ->assertExitCode(0);

        $decorOld->refresh();
        $this->assertNotNull($decorOld->indexed_at);
        $this->assertNotEmpty($decorOld->search_description);

        // 3. Chạy thường lần nữa: bỏ qua cả 2 mẫu đã đồng bộ.
        $this->artisan('visual-style:sync-ingredient-vectors')
            ->expectsOutputToContain('tổng 2 | đã đồng bộ 0 | bỏ qua 2 | lỗi 0')
            ->assertExitCode(0);

        // 4. Chạy với `--force`: xử lý lại cả 2 mẫu kể cả đã có `indexed_at`.
        $this->artisan('visual-style:sync-ingredient-vectors', ['--force' => true])
            ->expectsOutputToContain('tổng 2 | đã đồng bộ 2 | bỏ qua 0 | lỗi 0')
            ->assertExitCode(0);
    }

    /**
     * CHỨC NĂNG: Lệnh kiểm tra `--category` không hợp lệ và trạng thái embedding bị tắt -> báo lỗi tiếng Việt & `FAILURE`.
     */
    public function test_sync_command_rejects_invalid_category_and_disabled_embedding(): void
    {
        $this->artisan('visual-style:sync-ingredient-vectors', ['--category' => 'ngan_khong_ton_tai'])
            ->expectsOutputToContain('không hợp lệ')
            ->assertExitCode(1);

        config()->set('visualstyle.embedding.enabled', false);
        $this->forgetVisualStyleSingletons();

        $this->artisan('visual-style:sync-ingredient-vectors')
            ->expectsOutputToContain('đang tắt')
            ->assertExitCode(1);
    }

    /**
     * CHỨC NĂNG: Một mẫu lỗi không làm dừng lô; lỗi 5 mẫu liên tiếp dừng sớm với `aborted = true` và mã lệnh `FAILURE`.
     */
    public function test_sync_command_aborts_early_after_five_consecutive_failures_and_continues_on_single_error(): void
    {
        // Phần 1: 3 mẫu, mẫu đầu lỗi nhưng mẫu 2 & 3 thành công -> không dừng sớm.
        $this->bindFakeEmbeddingGateway(
            shouldFail: static fn (int $attempt): bool => $attempt === 1,
        );

        for ($i = 1; $i <= 3; $i++) {
            $this->createReferenceWithAnalysis(
                category: VisualIngredientCategory::LayoutFrame->value,
                title: "Bố cục mẫu số {$i}",
            );
        }

        /** @var VisualIngredientVectorSyncService $syncService */
        $syncService = $this->app->make(VisualIngredientVectorSyncService::class);
        $partial = $syncService->syncAll(category: VisualIngredientCategory::LayoutFrame->value);

        $this->assertSame(3, $partial['total']);
        $this->assertSame(2, $partial['synced']);
        $this->assertSame(0, $partial['skipped']);
        $this->assertSame(1, $partial['failed']);
        $this->assertFalse($partial['aborted']);

        // Phần 2: 7 mẫu thuộc `background_texture`, mọi lượt gọi API đều ném lỗi -> dừng ngay sau 5 lỗi liên tiếp.
        $this->bindFakeEmbeddingGateway(
            shouldFail: static fn (int $attempt): bool => true,
        );

        for ($i = 1; $i <= 7; $i++) {
            $this->createReferenceWithAnalysis(
                category: VisualIngredientCategory::BackgroundTexture->value,
                title: "Chất liệu nền lỗi số {$i}",
            );
        }

        $this->artisan('visual-style:sync-ingredient-vectors', ['--category' => 'background_texture'])
            ->expectsOutputToContain('tổng 7 | đã đồng bộ 0 | bỏ qua 0 | lỗi 5')
            ->expectsOutputToContain('5 lỗi liên tiếp')
            ->assertExitCode(1);

        $this->assertSame(5, $this->fakeEmbeddingGateway->callCount);
    }

    /**
     * CHỨC NĂNG: Đăng ký `PythonEngineClientContract` giả lập offline để `searchTopK` chạy PHP fallback tất định.
     */
    private function bindOfflinePythonClient(): void
    {
        $offlinePython = new class implements PythonEngineClientContract {
            public function health(): array
            {
                return ['status' => 'offline'];
            }

            public function postJson(string $uri, array $payload = [], ?int $timeoutSeconds = null): array
            {
                throw new RuntimeException('Python engine disabled in feature test');
            }

            public function baseUrl(): string
            {
                return 'http://127.0.0.1:8001';
            }
        };

        $this->app->instance(PythonEngineClientContract::class, $offlinePython);
        $this->app->forgetInstance(VisualStylePythonClient::class);
    }

    /**
     * CHỨC NĂNG: Đăng ký `CoreAiEmbeddingContract` giả lập đếm số lượt gọi và tùy biến vector/lỗi.
     *
     * @param  (callable(string, string): list<float>)|null  $vectorResolver
     * @param  (callable(int): bool)|null  $shouldFail
     */
    private function bindFakeEmbeddingGateway(?callable $vectorResolver = null, ?callable $shouldFail = null): void
    {
        $gateway = new class($vectorResolver, $shouldFail) implements CoreAiEmbeddingContract {
            public int $callCount = 0;

            /** @var list<string> */
            public array $texts = [];

            /** @var callable|null */
            private $vectorResolver;

            /** @var callable|null */
            private $shouldFail;

            public function __construct(?callable $vectorResolver, ?callable $shouldFail)
            {
                $this->vectorResolver = $vectorResolver;
                $this->shouldFail = $shouldFail;
            }

            public function embed(AiEmbeddingRequest $req): AiEmbeddingResponse
            {
                $this->callCount++;
                $text = (string) ($req->texts[0] ?? '');
                $this->texts[] = $text;

                if ($this->shouldFail !== null && ($this->shouldFail)($this->callCount) === true) {
                    throw new RuntimeException('Fake embedding API failure');
                }

                $vec = $this->vectorResolver !== null
                    ? ($this->vectorResolver)($text, (string) ($req->taskType ?? ''))
                    : [0.6, 0.8, 0.0, 0.0];

                $normalized = AiEmbeddingResponse::l2Normalize($vec);

                return new AiEmbeddingResponse(
                    vectors: [$normalized],
                    dimensions: count($normalized),
                    usage: new AiUsageDto(inputUnits: max(1, mb_strlen($text, 'UTF-8'))),
                    providerKey: 'fake',
                    modelId: 'test-embed-v1',
                    latencyMs: 1,
                );
            }
        };

        $this->fakeEmbeddingGateway = $gateway;
        $this->app->instance(CoreAiEmbeddingContract::class, $gateway);
        $this->forgetVisualStyleSingletons();
    }

    /**
     * CHỨC NĂNG: Xóa cache singleton của các service embedding/matching sau khi thay đổi fake binding/config.
     */
    private function forgetVisualStyleSingletons(): void
    {
        $this->app->forgetInstance(VisualStyleEmbeddingService::class);
        $this->app->forgetInstance(VisualStyleMatchScorer::class);
        $this->app->forgetInstance(VisualStyleMatchService::class);
        $this->app->forgetInstance(VisualIngredientVectorSyncService::class);
    }

    /**
     * CHỨC NĂNG: Tạo 1 `VisualStyle` đang hoạt động phục vụ kiểm thử.
     *
     * @param  array<string, mixed>  $dnaJson
     */
    private function createActiveStyle(string $name, string $designType, array $dnaJson = []): VisualStyle
    {
        return VisualStyle::query()->create([
            'name'                  => $name,
            'description'           => $name,
            'schema_version'        => '2.0',
            'design_type'           => $designType,
            'dna_json'              => $dnaJson !== [] ? $dnaJson : ['style_summary' => $name],
            'version'               => 1,
            'active_version_number' => 1,
            'status'                => VisualStyleStatus::Active->value,
            'is_enabled'            => true,
        ]);
    }

    /**
     * CHỨC NĂNG: Tạo 1 `VisualReference` kèm `VisualReferenceAnalysis` hợp lệ (`is_stale = false`).
     *
     * @param  list<string>|null  $tags
     * @param  array<string, mixed>  $rawDna
     * @param  array<string, mixed>  $exclusions
     */
    private function createReferenceWithAnalysis(
        string $category,
        string $title,
        ?string $searchDescription = 'Mô tả mẫu phục vụ kiểm thử',
        ?array $tags = ['mẫu kiểm thử'],
        array $rawDna = [],
        array $exclusions = [],
        string $usageScope = VisualReferenceUsageScope::LibraryShared->value,
        string $status = VisualReference::STATUS_READY,
    ): VisualReference {
        $ref = VisualReference::query()->create([
            'title'               => $title,
            'ingredient_category' => $category,
            'search_description'  => $searchDescription,
            'tags_json'           => $tags,
            'usage_scope'         => $usageScope,
            'allow_image_gen_ref' => $usageScope === VisualReferenceUsageScope::LibraryShared->value,
            'revision'            => 1,
            'status'              => $status,
        ]);

        $dna = $rawDna !== [] ? $rawDna : ['style_summary' => $title];
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id'     => $ref->id,
            'reference_revision'      => 1,
            'schema_version'          => '2.0',
            'raw_dna_json'            => $dna,
            'section_states_json'     => is_array($dna['section_states'] ?? null) ? $dna['section_states'] : [],
            'normalized_traits_json'  => $dna,
            'content_exclusions_json' => $exclusions,
            'confidence'              => 0.9,
            'model_name'              => 'test-vision-v1',
            'provider_key'            => 'fake',
            'prompt_version'          => 2,
            'is_stale'                => false,
        ]);

        return $ref->fresh(['latestAnalysis', 'styleLinks.style']);
    }

    /**
     * CHỨC NĂNG: Chèn trực tiếp 1 bản ghi vector vào `visual_style_embeddings` phục vụ kiểm thử truy vấn SQL.
     *
     * @param  list<float>  $vector
     */
    private function insertVectorRow(
        string $entityType,
        int $entityId,
        ?int $styleId,
        ?int $referenceId,
        ?string $designType,
        array $vector,
    ): VisualStyleEmbedding {
        $normalized = AiEmbeddingResponse::l2Normalize($vector);

        return VisualStyleEmbedding::query()->create([
            'entity_type'         => $entityType,
            'entity_id'           => $entityId,
            'visual_style_id'     => $styleId,
            'visual_reference_id' => $referenceId,
            'design_type'         => $designType,
            'profile_key'         => 'fake:test-embed-v1:' . count($normalized),
            'dimensions'          => count($normalized),
            'content_hash'        => hash('sha256', "{$entityType}:{$entityId}:{$designType}"),
            'indexed_text'        => "vector {$entityType} {$entityId}",
            'metadata_json'       => [
                'visual_style_id'     => $styleId,
                'visual_reference_id' => $referenceId,
                'design_type'         => $designType,
            ],
            'vector_blob'         => VisualStyleEmbedding::packVector($normalized),
        ]);
    }
}
