<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\Core\Exceptions\PythonEngineException;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\CoreAi\DTOs\AiEmbeddingRequest;
use Modules\CoreAi\DTOs\AiEmbeddingResponse;
use Modules\CoreAi\DTOs\AiUsageDto;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\DTOs\VisualStyleMatchRequestDto;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualMatchDecision;
use Modules\VisualStyle\Enums\VisualMatchQueryMode;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualMatch;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleEmbedding;
use Modules\VisualStyle\Services\Matching\VisualBriefSignalParser;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchService;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test Task 2.2 — `VisualStyleMatchService`
 * (tìm kiếm 3 kiểu `text` / `image` / `hybrid`, tự vô hiệu kênh đã bị
 * khách ghi đè, xếp hạng RRF có trọng số, khử nhân trọng số theo
 * `duplicate_family_key`, trả `no_match` / `needs_clarification` an toàn).
 * =====================================================================
 */
class VisualStyleMatchServiceTest extends TestCase
{
    use RefreshDatabase;

    private function makeAsset(string $title): MediaAsset
    {
        return MediaAsset::query()->create([
            'kind'            => MediaAsset::KIND_IMAGE,
            'visibility'      => MediaAsset::VISIBILITY_PUBLIC,
            'folder'          => 'visual-styles',
            'title'           => $title,
            'checksum_sha256' => hash('sha256', uniqid($title, true)),
        ]);
    }

    private function bindOfflineExternalServices(): void
    {
        $this->app->instance(CoreAiEmbeddingContract::class, new class implements CoreAiEmbeddingContract
        {
            public function embed(AiEmbeddingRequest $req): AiEmbeddingResponse
            {
                throw new RuntimeException('Embedding API offline');
            }
        });

        $this->app->instance(PythonEngineClientContract::class, new class implements PythonEngineClientContract
        {
            public function baseUrl(): string
            {
                return 'http://127.0.0.1:8001';
            }

            public function health(): array
            {
                return ['ok' => false];
            }

            public function postJson(string $path, array $payload = [], ?int $timeoutSeconds = null): array
            {
                throw new PythonEngineException('Python Engine offline');
            }
        });
    }

    /**
     * Tạo bộ 3 Style chuẩn trong kho: Cà phê màu nước viết tay, Dâu tối giản nền hồng, In lụa nét mảnh.
     *
     * @return array{coffee: VisualStyle, pink: VisualStyle, lineart: VisualStyle}
     */
    private function seedLibraryStyles(): array
    {
        $coffee = VisualStyle::query()->create([
            'name'                  => 'Nhãn Cà Phê Màu Nước Viết Tay',
            'description'           => 'Nhãn dán vẽ màu nước thủ công, chữ viết tay mộc mạc ấm áp',
            'schema_version'        => '2.0',
            'design_type'           => VisualDesignType::PrintLabel->value,
            'status'                => VisualStyleStatus::Active->value,
            'is_enabled'            => true,
            'active_version_number' => 2,
            'dna_json'              => [
                'composition'  => ['framing' => 'centered_label'],
                'color_mood'   => ['temperature' => 'warm', 'palette_hex' => ['#8B5E3C', '#E8D6BE', '#3E2723']],
                'typography'   => ['style' => 'handwritten', 'weight' => 'medium', 'script_feel' => 'viet tay thu cong'],
                'illustration' => ['medium' => 'watercolor', 'line_style' => 'soft_brush', 'mood' => 'mau nuoc thu cong'],
                'decoration'   => ['density' => 'botanical', 'elements' => ['la cay', 'hoa tiet nhe']],
            ],
        ]);

        $pink = VisualStyle::query()->create([
            'name'                  => 'Nhãn Dâu Tối Giản Nền Hồng',
            'description'           => 'Nhãn dán tối giản đồ họa phẳng nền hồng pastel hiện đại',
            'schema_version'        => '2.0',
            'design_type'           => VisualDesignType::PrintLabel->value,
            'status'                => VisualStyleStatus::Active->value,
            'is_enabled'            => true,
            'active_version_number' => 1,
            'dna_json'              => [
                'composition'  => ['framing' => 'clean_grid'],
                'color_mood'   => ['temperature' => 'pastel', 'palette_hex' => ['#F7B2C4', '#FCE4EC', '#D81B60']],
                'typography'   => ['style' => 'sans', 'weight' => 'light'],
                'illustration' => ['medium' => 'flat_vector', 'line_style' => 'clean_vector'],
                'decoration'   => ['density' => 'minimal', 'elements' => []],
            ],
        ]);

        $lineart = VisualStyle::query()->create([
            'name'                  => 'In Lụa Ly Nhựa Nét Mảnh 1 Màu',
            'description'           => 'In lụa ly nhựa nét mảnh line art 1 màu đơn sắc đen trắng',
            'schema_version'        => '2.0',
            'design_type'           => VisualDesignType::CupScreenPrint->value,
            'status'                => VisualStyleStatus::Active->value,
            'is_enabled'            => true,
            'active_version_number' => 1,
            'dna_json'              => [
                'composition'  => ['framing' => 'badge_center'],
                'color_mood'   => ['temperature' => 'monochrome', 'palette_hex' => ['#111111', '#FFFFFF']],
                'typography'   => ['style' => 'sans', 'weight' => 'bold'],
                'illustration' => ['medium' => 'line_art', 'line_style' => 'mono_stroke'],
                'decoration'   => ['density' => 'minimal'],
            ],
        ]);

        return ['coffee' => $coffee, 'pink' => $pink, 'lineart' => $lineart];
    }

    public function test_text_mode_matches_closest_style_with_rrf_and_persists_audit(): void
    {
        $this->bindOfflineExternalServices();
        $styles = $this->seedLibraryStyles();

        /** @var VisualStyleMatchService $matcher */
        $matcher = app(VisualStyleMatchService::class);
        $result = $matcher->match(new VisualStyleMatchRequestDto(
            caseId: 'case-text-01',
            queryText: 'Làm tem nhãn vẽ màu nước thủ công, chữ viết tay mộc mạc tông ấm',
            designType: VisualDesignType::PrintLabel->value,
        ));

        $this->assertSame(VisualMatchQueryMode::Text->value, $result->queryMode);
        $this->assertSame(VisualMatchDecision::Matched->value, $result->decision);
        $this->assertNotEmpty($result->candidates);
        $this->assertLessThanOrEqual(3, count($result->candidates));
        $this->assertSame($styles['coffee']->id, $result->candidates[0]['style_id']);
        $this->assertNotEmpty($result->candidates[0]['reasons']);
        $this->assertNotNull($result->matchId);

        $audit = VisualMatch::query()->find($result->matchId);
        $this->assertNotNull($audit);
        $this->assertSame('case-text-01', $audit->case_id);
        $this->assertSame(VisualMatchDecision::Matched, $audit->decision);
    }

    public function test_image_mode_matches_by_reference_dna_and_cie_lab_palette(): void
    {
        $this->bindOfflineExternalServices();
        $styles = $this->seedLibraryStyles();
        /** @var VisualBriefSignalParser $parser */
        $parser = app(VisualBriefSignalParser::class);

        $asset = $this->makeAsset('Ref In Lua Mono');
        $ref = VisualReference::query()->create([
            'media_asset_id'      => $asset->id,
            'usage_scope'         => VisualReferenceUsageScope::CaseOnly->value,
            'status'              => VisualReference::STATUS_READY,
            'python_metrics_json' => [
                'palette' => [
                    ['hex' => '#111111', 'lab' => $parser->hexToLab('#111111'), 'ratio' => 0.5],
                    ['hex' => '#FFFFFF', 'lab' => $parser->hexToLab('#FFFFFF'), 'ratio' => 0.5],
                ],
            ],
        ]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $ref->id,
            'reference_revision'  => 1,
            'is_stale'            => false,
            'raw_dna_json'        => [
                'color_mood'   => ['temperature' => 'monochrome'],
                'typography'   => ['style' => 'sans', 'weight' => 'bold'],
                'illustration' => ['medium' => 'line_art', 'line_style' => 'mono_stroke'],
                'decoration'   => ['density' => 'minimal'],
            ],
        ]);

        /** @var VisualStyleMatchService $matcher */
        $matcher = app(VisualStyleMatchService::class);
        $result = $matcher->match(new VisualStyleMatchRequestDto(
            caseId: 'case-img-01',
            queryReferenceId: $ref->id,
        ));

        $this->assertSame(VisualMatchQueryMode::Image->value, $result->queryMode);
        $this->assertSame(VisualMatchDecision::Matched->value, $result->decision);
        $this->assertContains('color_lab', $result->activeChannels);
        $this->assertSame($styles['lineart']->id, $result->candidates[0]['style_id']);
        $this->assertGreaterThan(0.85, $result->candidates[0]['channel_scores']['color_lab']);
    }

    public function test_hybrid_mode_chut_case_disables_overridden_color_channel_and_ranks_watercolor_style_first(): void
    {
        $this->bindOfflineExternalServices();
        $styles = $this->seedLibraryStyles();
        /** @var VisualBriefSignalParser $parser */
        $parser = app(VisualBriefSignalParser::class);

        // Khách gửi ảnh nhãn dâu nền hồng nhưng nét vẽ màu nước + chữ viết tay
        $asset = $this->makeAsset('Ref Nhan Dau Nen Hong');
        $strawberryRef = VisualReference::query()->create([
            'media_asset_id'      => $asset->id,
            'usage_scope'         => VisualReferenceUsageScope::CaseOnly->value,
            'status'              => VisualReference::STATUS_READY,
            'python_metrics_json' => [
                'palette' => [
                    ['hex' => '#F7B2C4', 'lab' => $parser->hexToLab('#F7B2C4'), 'ratio' => 0.65],
                    ['hex' => '#FCE4EC', 'lab' => $parser->hexToLab('#FCE4EC'), 'ratio' => 0.35],
                ],
            ],
        ]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $strawberryRef->id,
            'reference_revision'  => 1,
            'is_stale'            => false,
            'raw_dna_json'        => [
                'color_mood'         => ['temperature' => 'pastel', 'palette_hex' => ['#F7B2C4']],
                'typography'         => ['style' => 'handwritten', 'weight' => 'medium'],
                'illustration'       => ['medium' => 'watercolor', 'line_style' => 'soft_brush'],
                'decoration'         => ['density' => 'botanical'],
                'content_exclusions' => ['brand_names' => ['Sữa Dâu Cute'], 'product_names' => ['quả dâu']],
            ],
        ]);

        /** @var VisualStyleMatchService $matcher */
        $matcher = app(VisualStyleMatchService::class);
        $result = $matcher->match(new VisualStyleMatchRequestDto(
            caseId: 'case-chut-mango',
            queryText: 'kiểu chữ và nét vẽ như ảnh nhãn dâu này, đổi sang xoài, nền be, bỏ nhân vật, tên CHÚT lớn hơn, khổ 4x7cm',
            queryReferenceId: $strawberryRef->id,
            designType: VisualDesignType::PrintLabel->value,
        ));

        $this->assertSame(VisualMatchQueryMode::Hybrid->value, $result->queryMode);
        $this->assertSame(VisualMatchDecision::Matched->value, $result->decision);
        // Tiêu chí màu ảnh mẫu gốc PHẢI bị tự vô hiệu khi khách đòi đổi sang nền be
        $this->assertNotContains('color_lab', $result->activeChannels);
        $this->assertArrayHasKey('color_lab', $result->disabledChannels);
        // Style Cà phê màu nước viết tay PHẢI thắng Style Dâu nền hồng tối giản
        $this->assertSame($styles['coffee']->id, $result->candidates[0]['style_id']);

        $adjustmentsJoined = implode(' | ', $result->candidates[0]['adjustments_needed']);
        $this->assertStringContainsString('xoài', mb_strtolower($adjustmentsJoined, 'UTF-8'));
        $this->assertStringContainsString('#F5EBD2', $adjustmentsJoined);
        $this->assertStringContainsString('nhân vật', mb_strtolower($adjustmentsJoined, 'UTF-8'));
        $this->assertStringContainsString('CHÚT', $adjustmentsJoined);
        $this->assertStringContainsString('40×70 mm', $adjustmentsJoined);
    }

    public function test_duplicate_family_key_deduplication_prevents_cloned_references_inflating_style_rank(): void
    {
        // Giả lập Embedding gateway trả vector chuẩn xác định cho truy vấn vs 2 Style
        $this->app->instance(CoreAiEmbeddingContract::class, new class implements CoreAiEmbeddingContract
        {
            public function embed(AiEmbeddingRequest $req): AiEmbeddingResponse
            {
                return new AiEmbeddingResponse(
                    vectors: [[1.0, 0.0, 0.0, 0.0]],
                    dimensions: 4,
                    usage: new AiUsageDto(inputUnits: 10),
                    providerKey: 'gemini',
                    modelId: 'gemini-embedding-001',
                );
            }
        });
        $this->app->instance(PythonEngineClientContract::class, new class implements PythonEngineClientContract
        {
            public function baseUrl(): string
            {
                return 'http://127.0.0.1:8001';
            }

            public function health(): array
            {
                return ['ok' => false];
            }

            public function postJson(string $path, array $payload = [], ?int $timeoutSeconds = null): array
            {
                throw new PythonEngineException('Use PHP fallback');
            }
        });

        $styleCloned = VisualStyle::query()->create([
            'name'           => 'Style Nhiều Biến Thể Cùng Họ',
            'schema_version' => '2.0',
            'design_type'    => VisualDesignType::PrintLabel->value,
            'status'         => VisualStyleStatus::Active->value,
            'is_enabled'     => true,
            'dna_json'       => ['typography' => ['style' => 'serif']],
        ]);
        $styleBetter = VisualStyle::query()->create([
            'name'           => 'Style Khớp Thực Chất Cao Hơn',
            'schema_version' => '2.0',
            'design_type'    => VisualDesignType::PrintLabel->value,
            'status'         => VisualStyleStatus::Active->value,
            'is_enabled'     => true,
            'dna_json'       => ['typography' => ['style' => 'serif']],
        ]);

        // StyleCloned có 5 ảnh cùng duplicate_family_key (cosine ~0.80)
        for ($i = 1; $i <= 5; $i++) {
            VisualStyleEmbedding::query()->create([
                'entity_type'        => VisualStyleEmbedding::TYPE_REFERENCE_DNA,
                'entity_id'          => 100 + $i,
                'visual_style_id'    => $styleCloned->id,
                'design_type'        => VisualDesignType::PrintLabel->value,
                'embedding_provider' => 'gemini',
                'embedding_model'    => 'gemini-embedding-001',
                'profile_key'        => 'gemini:gemini-embedding-001:4',
                'dimensions'         => 4,
                'content_hash'       => hash('sha256', "clone_{$i}"),
                'indexed_text'       => 'tem nhan serif co dien',
                'vector_blob'        => VisualStyleEmbedding::packVector([0.8, 0.6, 0.0, 0.0]),
                'metadata_json'      => ['duplicate_family_key' => 'fam_color_swap_01'],
            ]);
        }

        // StyleBetter chỉ có 1 bản ghi nhưng cosine ~0.98
        VisualStyleEmbedding::query()->create([
            'entity_type'        => VisualStyleEmbedding::TYPE_REFERENCE_DNA,
            'entity_id'          => 999,
            'visual_style_id'    => $styleBetter->id,
            'design_type'        => VisualDesignType::PrintLabel->value,
            'embedding_provider' => 'gemini',
            'embedding_model'    => 'gemini-embedding-001',
            'profile_key'        => 'gemini:gemini-embedding-001:4',
            'dimensions'         => 4,
            'content_hash'       => hash('sha256', 'better_one'),
            'indexed_text'       => 'tem nhan serif co dien',
            'vector_blob'        => VisualStyleEmbedding::packVector([0.98, 0.199, 0.0, 0.0]),
            'metadata_json'      => ['duplicate_family_key' => 'fam_unique_best'],
        ]);

        /** @var VisualStyleMatchService $matcher */
        $matcher = app(VisualStyleMatchService::class);
        $result = $matcher->match(new VisualStyleMatchRequestDto(
            queryText: 'nhãn serif cổ điển',
            designType: VisualDesignType::PrintLabel->value,
            persist: false,
        ));

        $this->assertSame(VisualMatchDecision::Matched->value, $result->decision);
        $this->assertSame($styleBetter->id, $result->candidates[0]['style_id']);
        $this->assertGreaterThan(
            $result->candidates[1]['channel_scores']['description'],
            $result->candidates[0]['channel_scores']['description'],
        );
    }

    public function test_no_match_when_no_style_meets_threshold(): void
    {
        $this->bindOfflineExternalServices();
        $this->seedLibraryStyles();

        /** @var VisualStyleMatchService $matcher */
        $matcher = app(VisualStyleMatchService::class);
        $result = $matcher->match(new VisualStyleMatchRequestDto(
            caseId: 'case-nomatch',
            queryText: 'kiến trúc 3D siêu thực phong cách cyberpunk tàu vũ trụ tương lai',
        ));

        $this->assertSame(VisualMatchDecision::NoMatch->value, $result->decision);
        $this->assertSame([], $result->candidates);
        $this->assertNotNull($result->matchId);
        $this->assertSame(VisualMatchDecision::NoMatch, VisualMatch::query()->find($result->matchId)?->decision);
    }

    public function test_needs_clarification_when_brief_contains_contradictions(): void
    {
        $this->bindOfflineExternalServices();
        $this->seedLibraryStyles();

        /** @var VisualStyleMatchService $matcher */
        $matcher = app(VisualStyleMatchService::class);
        $result = $matcher->match(new VisualStyleMatchRequestDto(
            caseId: 'case-conflict',
            queryText: 'làm tem nhãn tối giản không họa tiết nhưng nhiều họa tiết cầu kỳ, in 1 màu đơn sắc nhưng phối gradient nhiều màu',
        ));

        $this->assertSame(VisualMatchDecision::NeedsClarification->value, $result->decision);
        $this->assertSame([], $result->candidates);
        $this->assertCount(2, $result->conflicts);
        $this->assertCount(2, $result->clarificationQuestions);
        $this->assertNotNull($result->matchId);
    }

    public function test_revoked_query_reference_is_ignored_safely(): void
    {
        $this->bindOfflineExternalServices();
        $this->seedLibraryStyles();

        $asset = $this->makeAsset('Ref Revoked');
        $revokedRef = VisualReference::query()->create([
            'media_asset_id' => $asset->id,
            'usage_scope'    => VisualReferenceUsageScope::CaseOnly->value,
            'status'         => VisualReference::STATUS_REVOKED,
        ]);

        /** @var VisualStyleMatchService $matcher */
        $matcher = app(VisualStyleMatchService::class);
        $result = $matcher->match(new VisualStyleMatchRequestDto(
            queryReferenceId: $revokedRef->id,
            persist: false,
        ));

        $this->assertSame(VisualMatchDecision::NoMatch->value, $result->decision);
        $this->assertArrayHasKey('query_reference', $result->disabledChannels);
        $this->assertNull($result->matchId);
    }
}
