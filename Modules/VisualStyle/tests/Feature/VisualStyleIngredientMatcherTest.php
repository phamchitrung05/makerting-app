<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\CoreAi\DTOs\AiEmbeddingRequest;
use Modules\CoreAi\DTOs\AiEmbeddingResponse;
use Modules\CoreAi\DTOs\AiUsageDto;
use Modules\VisualStyle\Ai\Tools\SearchVisualStyleTool;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleEmbedding;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Matching\VisualBriefSignalParser;
use Modules\VisualStyle\Services\Matching\VisualIngredientMatcherService;
use Modules\VisualStyle\Services\Matching\VisualIngredientScorer;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchScorer;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchService;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 1.3 — Bộ tìm chất liệu thành phần theo
 * ngữ nghĩa 3 kênh (`vector` + `keyword` + `color`), xếp hạng RRF từng ngăn,
 * trả nhiều ứng viên mỗi nhóm và tích hợp `SearchVisualStyleTool`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(): giả lập `CoreAiEmbeddingContract` theo nội dung (offline, 0 gọi mạng)
 *   và `PythonEngineClientContract` fallback PHP tất định.
 * - test_finds_semantically_close_ingredient_without_any_shared_words():
 *   tìm đúng mẫu gần nghĩa qua vector dù không trùng bất kỳ từ khóa nào.
 * - test_finds_130th_older_item_in_a_category():
 *   mẫu cũ thứ 130 trong cùng một ngăn vẫn tìm thấy (bỏ trần 120 toàn kho).
 * - test_falls_back_to_keyword_when_embedding_disabled_or_throws_exception():
 *   embedding tắt hoặc ném exception vẫn trả kết quả từ khóa an toàn.
 * - test_per_category_limit_caps_each_group_and_always_returns_five_keys():
 *   `perCategoryLimit = 2` trả tối đa 2 ứng viên/nhóm và luôn đủ 5 khóa DNA.
 * - test_deduplicates_family_key_and_excludes_ineligible_references():
 *   khử trùng `duplicate_family_key` (giữ khóa rỗng) và loại `revoked`,
 *   `case_only`, `is_stale`, không có DNA, `full_design`.
 * - test_brief_color_reorders_candidates_but_color_alone_never_creates_candidate():
 *   màu brief làm đổi thứ hạng RRF; chỉ trùng màu không đủ tạo ứng viên.
 * - test_taste_boost_clamps_to_015_ignores_non_numeric_and_skips_irrelevant():
 *   `tasteBoost = 5.0` bị kẹp còn `0.15`, kẹp tổng điểm `<= 1.0`, không kéo mẫu lạc đề.
 * - test_keyword_enforces_word_boundaries_matches_unaccented_and_ignores_json_keys():
 *   ranh giới từ, tìm không dấu trên cả `search_description` và bỏ qua khóa JSON.
 * - test_scrubs_legacy_brand_names_and_pii_from_title_and_search_description():
 *   tiêu đề và mô tả trả về cho Agent đã sạch thương hiệu khách cũ & SĐT/email/URL.
 * - test_match_for_brief_compatibility_and_tool_calls_ingredient_embedding_once():
 *   `matchForBrief` tương thích ngược; tool trả đủ 2 khóa và chỉ gọi embedding chất liệu 1 lần.
 * =====================================================================
 */
class VisualStyleIngredientMatcherTest extends TestCase
{
    use RefreshDatabase;

    private object $fakeEmbeddingGateway;

    /**
     * CHỨC NĂNG: Thiết lập giả lập Embedding theo nội dung và Python offline trước mỗi test.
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
     * CHỨC NĂNG: Tìm ra mẫu gần nghĩa qua vector dù câu truy vấn không trùng từ nào với mẫu.
     */
    public function test_finds_semantically_close_ingredient_without_any_shared_words(): void
    {
        $calligraphyRef = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Nét bút lông mực tàu uyển chuyển',
            searchDescription: 'Bộ ký tự bút lông phóng khoáng giàu chất nghệ thuật',
            tags: ['bút lông', 'mực tàu'],
            rawDna: [
                'typography'    => ['font_group' => 'brush', 'weight' => 'regular'],
                'style_summary' => 'Nét bút lông mềm mại',
            ],
            syncVector: true,
        );

        $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Ký tự cơ khí vuông góc',
            searchDescription: 'Khối kim loại mạnh mẽ cứng cáp',
            tags: ['cơ khí'],
            rawDna: [
                'typography'    => ['font_group' => 'blocky', 'weight' => 'heavy'],
                'style_summary' => 'Khối kim loại sắc cạnh',
            ],
            syncVector: true,
        );

        /** @var VisualIngredientMatcherService $matcher */
        $matcher = $this->app->make(VisualIngredientMatcherService::class);
        $result = $matcher->matchCandidatesBySection('ấn phẩm ông đồ mùa xuân');

        $this->assertSame(['typography', 'composition', 'environment', 'decoration', 'color_mood'], array_keys($result));
        $this->assertCount(1, $result['typography']);
        $this->assertSame($calligraphyRef->id, $result['typography'][0]['reference_id']);
        $this->assertSame(0.0, $result['typography'][0]['channel_scores']['keyword']);
        $this->assertSame([], $result['typography'][0]['matched_keywords']);
        $this->assertGreaterThanOrEqual(0.95, $result['typography'][0]['channel_scores']['vector']);
        $this->assertSame([], $result['composition']);
        $this->assertSame([], $result['environment']);
        $this->assertSame([], $result['decoration']);
    }

    /**
     * CHỨC NĂNG: Mẫu cũ thứ 130 trong cùng một ngăn vẫn tìm được (không còn trần 120 mẫu toàn kho).
     */
    public function test_finds_130th_older_item_in_a_category(): void
    {
        $target130thRef = $this->createIngredient(
            category: VisualIngredientCategory::DecorationMotif->value,
            title: 'Họa tiết hoa cúc cổ truyền thanh mảnh',
            searchDescription: 'Hoa cúc vẽ nét mảnh đặt góc nhãn',
            tags: ['hoa cúc'],
            rawDna: [
                'decoration'    => ['motif_groups' => ['floral'], 'density' => 'sparse'],
                'style_summary' => 'Hoa cúc cổ truyền thanh mảnh',
            ],
            syncVector: true,
        );

        // Chèn thêm 129 mẫu mới hơn trong cùng ngăn `decoration_motif` để đẩy mẫu mục tiêu xuống vị trí cũ thứ 130.
        for ($i = 1; $i <= 129; $i++) {
            $this->createIngredient(
                category: VisualIngredientCategory::DecorationMotif->value,
                title: "Viền đơn trung tính số {$i}",
                searchDescription: 'Đường kẻ mảnh đơn giản',
                tags: ['trung tính'],
                rawDna: [
                    'decoration'    => ['density' => 'minimal'],
                    'style_summary' => 'Đường kẻ đơn giản',
                ],
                syncVector: false,
            );
        }

        // 1. Khi tắt embedding: quét từ khóa theo từng ngăn (`keyword_scan_limit = 200`) vẫn tìm thấy mẫu cũ thứ 130.
        config()->set('visualstyle.embedding.enabled', false);
        $this->forgetMatchingSingletons();
        /** @var VisualIngredientMatcherService $matcherKeywordOnly */
        $matcherKeywordOnly = $this->app->make(VisualIngredientMatcherService::class);

        $byKeyword = $matcherKeywordOnly->matchCandidatesBySection('thêm họa tiết hoa cúc cổ truyền');
        $this->assertNotEmpty($byKeyword['decoration']);
        $this->assertSame($target130thRef->id, $byKeyword['decoration'][0]['reference_id']);

        // 2. Ngay cả khi hạ `keyword_scan_limit = 50` (< 130), kênh vector vẫn tìm thấy mẫu cũ thứ 130 trên toàn kho.
        config()->set('visualstyle.embedding.enabled', true);
        config()->set('visualstyle.matching.ingredients.keyword_scan_limit', 50);
        $this->forgetMatchingSingletons();
        /** @var VisualIngredientMatcherService $matcherVector */
        $matcherVector = $this->app->make(VisualIngredientMatcherService::class);

        $byVector = $matcherVector->matchCandidatesBySection('phong cách sinh thái thảo mộc');
        $this->assertNotEmpty($byVector['decoration']);
        $this->assertSame($target130thRef->id, $byVector['decoration'][0]['reference_id']);
    }

    /**
     * CHỨC NĂNG: Khi embedding bị tắt hoặc ném exception, hệ thống không ném lỗi và vẫn trả kết quả từ khóa.
     */
    public function test_falls_back_to_keyword_when_embedding_disabled_or_throws_exception(): void
    {
        $floralRef = $this->createIngredient(
            category: VisualIngredientCategory::DecorationMotif->value,
            title: 'Họa tiết hoa cúc lá trà',
            searchDescription: 'Cành lá trà và hoa cúc vẽ màu nước',
            tags: ['hoa cúc', 'lá trà'],
            rawDna: [
                'decoration'    => ['motif_groups' => ['floral', 'leaves']],
                'style_summary' => 'Hoa cúc lá trà màu nước',
            ],
            syncVector: false,
        );

        // Trường hợp 1: Embedding tắt trong config.
        config()->set('visualstyle.embedding.enabled', false);
        $this->forgetMatchingSingletons();
        /** @var VisualIngredientMatcherService $matcherDisabled */
        $matcherDisabled = $this->app->make(VisualIngredientMatcherService::class);

        $resDisabled = $matcherDisabled->matchCandidatesBySection('thêm họa tiết hoa cúc lá trà');
        $this->assertCount(1, $resDisabled['decoration']);
        $this->assertSame($floralRef->id, $resDisabled['decoration'][0]['reference_id']);
        $this->assertSame(0.0, $resDisabled['decoration'][0]['channel_scores']['vector']);
        $this->assertGreaterThanOrEqual(0.25, $resDisabled['decoration'][0]['channel_scores']['keyword']);

        // Trường hợp 2: Embedding bật nhưng Gateway ném exception.
        config()->set('visualstyle.embedding.enabled', true);
        $this->bindFakeEmbeddingGateway(shouldFail: static fn (): bool => true);
        /** @var VisualIngredientMatcherService $matcherThrowing */
        $matcherThrowing = $this->app->make(VisualIngredientMatcherService::class);

        $resThrowing = $matcherThrowing->matchCandidatesBySection('thêm họa tiết hoa cúc lá trà');
        $this->assertCount(1, $resThrowing['decoration']);
        $this->assertSame($floralRef->id, $resThrowing['decoration'][0]['reference_id']);
        $this->assertSame(0.0, $resThrowing['decoration'][0]['channel_scores']['vector']);
        $this->assertGreaterThanOrEqual(0.25, $resThrowing['decoration'][0]['channel_scores']['keyword']);
    }

    /**
     * CHỨC NĂNG: `perCategoryLimit = 2` giới hạn tối đa 2 ứng viên mỗi nhóm và luôn trả đủ 5 khóa kể cả nhóm rỗng.
     */
    public function test_per_category_limit_caps_each_group_and_always_returns_five_keys(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->createIngredient(
                category: VisualIngredientCategory::Typography->value,
                title: "Kiểu chữ thư pháp bút lông mẫu {$i}",
                searchDescription: 'Chữ viết tay truyền thống',
                tags: ['thư pháp'],
                rawDna: ['typography' => ['font_group' => 'calligraphy']],
                syncVector: true,
            );

            $this->createIngredient(
                category: VisualIngredientCategory::BackgroundTexture->value,
                title: "Nền giấy dó thủ công mẫu {$i}",
                searchDescription: 'Bề mặt giấy dó vân sợi tự nhiên',
                tags: ['giấy dó'],
                rawDna: ['environment' => ['background_type' => 'textured']],
                syncVector: true,
            );
        }

        /** @var VisualIngredientMatcherService $matcher */
        $matcher = $this->app->make(VisualIngredientMatcherService::class);
        $result = $matcher->matchCandidatesBySection(
            queryText: 'chữ thư pháp trên nền giấy dó thủ công',
            perCategoryLimit: 2,
        );

        $this->assertSame(['typography', 'composition', 'environment', 'decoration', 'color_mood'], array_keys($result));
        $this->assertCount(2, $result['typography']);
        $this->assertCount(2, $result['environment']);
        $this->assertSame([], $result['composition']);
        $this->assertSame([], $result['decoration']);

        // Truy vấn rỗng vẫn trả đủ 5 khóa rỗng.
        $emptyResult = $matcher->matchCandidatesBySection('');
        $this->assertSame(
            ['typography' => [], 'composition' => [], 'environment' => [], 'decoration' => [], 'color_mood' => []],
            $emptyResult,
        );
    }

    /**
     * CHỨC NĂNG: Khử trùng `duplicate_family_key` (giữ mẫu điểm cao nhất, khóa rỗng không gộp),
     *            ổn định thứ tự bằng điểm (id mới đứng trước) và loại `revoked`, `case_only`, stale, `full_design`.
     */
    public function test_deduplicates_family_key_and_excludes_ineligible_references(): void
    {
        $familyWeaker = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ thư',
            searchDescription: 'Mẫu ngắn ít từ khóa',
            tags: ['chữ'],
            rawDna: ['typography' => ['font_group' => 'serif']],
            duplicateFamilyKey: 'fam_typo_brush_01',
            syncVector: false,
        );
        $familyStronger = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ thư pháp bút lông mềm cổ điển',
            searchDescription: 'Kiểu chữ thư pháp mềm mại truyền thống',
            tags: ['thư pháp', 'bút lông'],
            rawDna: ['typography' => ['font_group' => 'calligraphy']],
            duplicateFamilyKey: 'fam_typo_brush_01',
            syncVector: true,
        );

        // Hai mẫu có khóa họ ảnh rỗng (`null` và `''`) cùng nội dung -> không bị gộp, id mới đứng trước.
        $emptyFamilyOlder = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ thư pháp mềm cổ điển',
            searchDescription: 'Chữ viết cọ thanh thoát',
            tags: ['thư pháp'],
            rawDna: ['typography' => ['font_group' => 'calligraphy']],
            duplicateFamilyKey: null,
            syncVector: true,
        );
        $emptyFamilyNewer = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ thư pháp mềm cổ điển',
            searchDescription: 'Chữ viết cọ thanh thoát',
            tags: ['thư pháp'],
            rawDna: ['typography' => ['font_group' => 'calligraphy']],
            duplicateFamilyKey: '',
            syncVector: true,
        );

        // Các mẫu không hợp lệ (kể cả có chèn sẵn dòng vector trong bảng `visual_style_embeddings`).
        $revokedRef = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ thư pháp bút lông mềm cổ điển đã thu hồi',
            status: VisualReference::STATUS_REVOKED,
            syncVector: false,
        );
        $this->insertRawReferenceVector($revokedRef->id, [1.0, 0.0, 0.0, 0.0, 0.0, 0.0]);

        $caseOnlyRef = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ thư pháp bút lông mềm cổ điển riêng khách',
            usageScope: VisualReferenceUsageScope::CaseOnly->value,
            syncVector: false,
        );
        $this->insertRawReferenceVector($caseOnlyRef->id, [1.0, 0.0, 0.0, 0.0, 0.0, 0.0]);

        $staleRef = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ thư pháp bút lông mềm cổ điển đã cũ',
            isStale: true,
            syncVector: false,
        );
        $this->insertRawReferenceVector($staleRef->id, [1.0, 0.0, 0.0, 0.0, 0.0, 0.0]);

        $emptyDnaRef = VisualReference::query()->create([
            'title'               => 'Chữ thư pháp bút lông mềm cổ điển rỗng DNA',
            'ingredient_category' => VisualIngredientCategory::Typography->value,
            'usage_scope'         => VisualReferenceUsageScope::LibraryShared->value,
            'status'              => VisualReference::STATUS_READY,
        ]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $emptyDnaRef->id,
            'reference_revision'  => 1,
            'schema_version'      => '2.0',
            'raw_dna_json'        => [],
            'is_stale'            => false,
        ]);
        $this->insertRawReferenceVector($emptyDnaRef->id, [1.0, 0.0, 0.0, 0.0, 0.0, 0.0]);

        $fullDesignRef = $this->createIngredient(
            category: VisualIngredientCategory::FullDesign->value,
            title: 'Chữ thư pháp bút lông mềm cổ điển mẫu trọn bộ',
            syncVector: false,
        );
        $this->insertRawReferenceVector($fullDesignRef->id, [1.0, 0.0, 0.0, 0.0, 0.0, 0.0]);

        /** @var VisualIngredientMatcherService $matcher */
        $matcher = $this->app->make(VisualIngredientMatcherService::class);
        $result = $matcher->matchCandidatesBySection('chữ thư pháp bút lông mềm cổ điển', perCategoryLimit: 10);

        $typoIds = array_column($result['typography'], 'reference_id');
        $this->assertContains($familyStronger->id, $typoIds);
        $this->assertNotContains($familyWeaker->id, $typoIds);
        $this->assertContains($emptyFamilyOlder->id, $typoIds);
        $this->assertContains($emptyFamilyNewer->id, $typoIds);

        // Kiểm tra thứ tự ổn định khi bằng điểm: mẫu mới hơn (`$emptyFamilyNewer`) đứng trước mẫu cũ hơn (`$emptyFamilyOlder`).
        $posNewer = array_search($emptyFamilyNewer->id, $typoIds, true);
        $posOlder = array_search($emptyFamilyOlder->id, $typoIds, true);
        $this->assertIsInt($posNewer);
        $this->assertIsInt($posOlder);
        $this->assertLessThan($posOlder, $posNewer);

        $allReturnedIds = array_merge(
            array_column($result['typography'], 'reference_id'),
            array_column($result['composition'], 'reference_id'),
            array_column($result['environment'], 'reference_id'),
            array_column($result['decoration'], 'reference_id'),
        );
        $this->assertNotContains($revokedRef->id, $allReturnedIds);
        $this->assertNotContains($caseOnlyRef->id, $allReturnedIds);
        $this->assertNotContains($staleRef->id, $allReturnedIds);
        $this->assertNotContains($emptyDnaRef->id, $allReturnedIds);
        $this->assertNotContains($fullDesignRef->id, $allReturnedIds);
    }

    /**
     * CHỨC NĂNG: Màu trong brief làm đổi thứ hạng ứng viên cùng độ khớp ngữ nghĩa/từ khóa,
     *            nhưng màu trùng 100% một mình không tạo ra ứng viên.
     */
    public function test_brief_color_reorders_candidates_but_color_alone_never_creates_candidate(): void
    {
        /** @var VisualBriefSignalParser $parser */
        $parser = $this->app->make(VisualBriefSignalParser::class);
        $beigeLab = $parser->hexToLab('#F5EBD2');
        $blueLab = $parser->hexToLab('#1D4ED8');
        $redLab = $parser->hexToLab('#DC2626');

        // Tạo mẫu màu be TRƯỚC (id cũ hơn) và mẫu màu xanh dương SAU (id mới hơn) với cùng văn bản/vector.
        $beigePaper = $this->createIngredient(
            category: VisualIngredientCategory::BackgroundTexture->value,
            title: 'Nền giấy dó vân sợi tự nhiên',
            searchDescription: 'Bề mặt giấy dó thủ công mịn',
            tags: ['giấy dó'],
            rawDna: ['environment' => ['background_type' => 'textured']],
            pythonMetrics: ['palette' => [['hex' => '#F5EBD2', 'lab' => $beigeLab, 'ratio' => 1.0]]],
            syncVector: true,
        );
        $bluePaper = $this->createIngredient(
            category: VisualIngredientCategory::BackgroundTexture->value,
            title: 'Nền giấy dó vân sợi tự nhiên',
            searchDescription: 'Bề mặt giấy dó thủ công mịn',
            tags: ['giấy dó'],
            rawDna: ['environment' => ['background_type' => 'textured']],
            pythonMetrics: ['palette' => [['hex' => '#1D4ED8', 'lab' => $blueLab, 'ratio' => 1.0]]],
            syncVector: true,
        );

        // Mẫu chỉ khớp màu đỏ (#DC2626), không khớp từ khóa lẫn vector với brief hỏi màu đỏ.
        $this->createIngredient(
            category: VisualIngredientCategory::DecorationMotif->value,
            title: 'Khung kỷ hà đối xứng',
            searchDescription: 'Đường nét kỷ hà sắc cạnh',
            tags: ['kỷ hà'],
            rawDna: ['decoration' => ['density' => 'sparse']],
            pythonMetrics: ['palette' => [['hex' => '#DC2626', 'lab' => $redLab, 'ratio' => 1.0]]],
            syncVector: true,
        );

        /** @var VisualIngredientMatcherService $matcher */
        $matcher = $this->app->make(VisualIngredientMatcherService::class);

        // 1. Khi brief không nêu màu: hai mẫu giấy dó bằng điểm nên id mới hơn (`$bluePaper`) đứng đầu.
        $withoutColor = $matcher->matchCandidatesBySection('nền giấy dó vân sợi', perCategoryLimit: 2);
        $this->assertCount(2, $withoutColor['environment']);
        $this->assertSame($bluePaper->id, $withoutColor['environment'][0]['reference_id']);
        $this->assertSame(0.0, $withoutColor['environment'][0]['channel_scores']['color']);

        // 2. Khi brief yêu cầu `màu be`: kênh `color` đẩy `$beigePaper` (dù id cũ hơn) vượt lên vị trí số 1.
        $withBeigeColor = $matcher->matchCandidatesBySection('nền giấy dó vân sợi màu be', perCategoryLimit: 2);
        $this->assertCount(2, $withBeigeColor['environment']);
        $this->assertSame($beigePaper->id, $withBeigeColor['environment'][0]['reference_id']);
        $this->assertGreaterThan(
            $withBeigeColor['environment'][1]['channel_scores']['color'],
            $withBeigeColor['environment'][0]['channel_scores']['color'],
        );

        // 3. Brief chỉ có màu đỏ (`màu đỏ`): mẫu kỷ hà trùng màu đỏ 100% vẫn không được chọn làm ứng viên.
        $colorOnly = $matcher->matchCandidatesBySection('làm mẫu màu đỏ', perCategoryLimit: 2);
        $this->assertSame([], $colorOnly['decoration']);
    }

    /**
     * CHỨC NĂNG: `tasteBoost = 5.0` bị kẹp còn `0.15`, bỏ qua giá trị không phải số,
     *            kẹp điểm cuối tối đa `1.0` và không kéo mẫu dưới ngưỡng liên quan vào kết quả.
     */
    public function test_taste_boost_clamps_to_015_ignores_non_numeric_and_skips_irrelevant(): void
    {
        // Hai mẫu bố cục chỉ khớp qua vector (`editorial` -> trục 3, không trùng từ nào) => RRF chuẩn hóa = 3.0 / 5.0 = 0.6.
        $layoutOlder = $this->createIngredient(
            category: VisualIngredientCategory::LayoutFrame->value,
            title: 'Khung lưới chia cột tạp chí',
            searchDescription: 'Bố cục hai cột cân xứng',
            tags: ['chia cột'],
            rawDna: ['composition' => ['layout_mode' => 'grid']],
            syncVector: true,
        );
        $layoutNewer = $this->createIngredient(
            category: VisualIngredientCategory::LayoutFrame->value,
            title: 'Khung lưới chia cột tạp chí',
            searchDescription: 'Bố cục hai cột cân xứng',
            tags: ['chia cột'],
            rawDna: ['composition' => ['layout_mode' => 'grid']],
            syncVector: true,
        );

        // Mẫu chữ khớp hạng 1 cả vector lẫn keyword => RRF chuẩn hóa = 1.0, cộng thêm boost phải bị kẹp trần 1.0.
        $typoAlreadyMax = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ ấn phẩm editorial sáng tạo',
            searchDescription: 'Kiểu chữ trình bày editorial hiện đại',
            tags: ['editorial'],
            rawDna: ['typography' => ['font_group' => 'modern_serif']],
            syncVector: true,
        );

        // Mẫu trang trí hoàn toàn không liên quan (trục 4 `kỷ hà`, không trùng từ khóa).
        $irrelevantDecor = $this->createIngredient(
            category: VisualIngredientCategory::DecorationMotif->value,
            title: 'Khung kỷ hà kim loại',
            searchDescription: 'Đường viền cơ khí',
            tags: ['kỷ hà'],
            rawDna: ['decoration' => ['density' => 'minimal']],
            syncVector: true,
        );

        /** @var VisualIngredientMatcherService $matcher */
        $matcher = $this->app->make(VisualIngredientMatcherService::class);
        $result = $matcher->matchCandidatesBySection(
            queryText: 'trình bày ấn phẩm editorial sáng tạo',
            perCategoryLimit: 5,
            tasteBoostByRefId: [
                $layoutOlder->id     => 5.0,
                $layoutNewer->id     => 'khong_phai_so',
                $typoAlreadyMax->id  => 0.12,
                $irrelevantDecor->id => 5.0,
            ],
        );

        $this->assertCount(2, $result['composition']);
        $this->assertSame($layoutOlder->id, $result['composition'][0]['reference_id']);
        $this->assertSame(0.15, $result['composition'][0]['taste_boost']);
        $this->assertSame(0.75, $result['composition'][0]['score']);

        $this->assertSame($layoutNewer->id, $result['composition'][1]['reference_id']);
        $this->assertSame(0.0, $result['composition'][1]['taste_boost']);
        $this->assertSame(0.6, $result['composition'][1]['score']);

        $this->assertCount(1, $result['typography']);
        $this->assertSame($typoAlreadyMax->id, $result['typography'][0]['reference_id']);
        $this->assertSame(0.12, $result['typography'][0]['taste_boost']);
        $this->assertSame(1.0, $result['typography'][0]['score']);

        $this->assertSame([], $result['decoration']);
    }

    /**
     * CHỨC NĂNG: Kênh từ khóa so khớp đúng ranh giới từ (không khớp chuỗi con),
     *            hiểu truy vấn không dấu trên cả `search_description` và không tính tên khóa JSON.
     */
    public function test_keyword_enforces_word_boundaries_matches_unaccented_and_ignores_json_keys(): void
    {
        config()->set('visualstyle.embedding.enabled', false);
        $this->forgetMatchingSingletons();

        // Mẫu bẫy chuỗi con: `thương` chứa `thư`, `hoàng`/`khoa` chứa `hoa`, `trang` chứa `trà`, `chương` chứa `chu`.
        $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Thiết kế thương hiệu hoàng gia trang trọng',
            searchDescription: 'Phong cách khoa học chương trình hiện đại',
            tags: ['sang trọng'],
            rawDna: [
                'typography'    => ['font_group' => 'classic', 'letter_shape' => 'pointed'],
                'style_summary' => 'Thương hiệu hoàng gia trang trọng',
            ],
            syncVector: false,
        );

        $trueMatchRef = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Bộ chữ thư pháp nét hoa trà',
            searchDescription: 'Kiểu ký tự viết tay truyền thống uyển chuyển',
            tags: ['cổ truyền'],
            rawDna: [
                'typography'    => ['font_group' => 'calligraphy', 'letter_shape' => 'organic'],
                'style_summary' => 'Chữ thư pháp nét hoa trà',
            ],
            syncVector: false,
        );

        /** @var VisualIngredientMatcherService $matcher */
        $matcher = $this->app->make(VisualIngredientMatcherService::class);

        // 1. Kiểm tra ranh giới từ có dấu: chỉ khớp `$trueMatchRef`, không khớp nhầm `thương`/`hoàng`/`trang`.
        $boundaryRes = $matcher->matchCandidatesBySection('chữ thư hoa trà');
        $this->assertCount(1, $boundaryRes['typography']);
        $this->assertSame($trueMatchRef->id, $boundaryRes['typography'][0]['reference_id']);

        // 2. Kiểm tra tìm không dấu (gồm từ khóa nằm trong `search_description`: `viet tay truyen thong`).
        $unaccentedRes = $matcher->matchCandidatesBySection('bo chu thu phap viet tay truyen thong');
        $this->assertCount(1, $unaccentedRes['typography']);
        $this->assertSame($trueMatchRef->id, $unaccentedRes['typography'][0]['reference_id']);

        // 3. Kiểm tra không tính tên khóa JSON (`font_group`, `letter_shape`, `typography`) là nội dung khớp.
        $jsonKeyRes = $matcher->matchCandidatesBySection('font_group letter_shape typography');
        $this->assertSame([], $jsonKeyRes['typography']);
    }

    /**
     * CHỨC NĂNG: `title` và `search_description` trong kết quả trả về đã đi qua `VisualContentScrubber`
     *            để gột sạch tên thương hiệu/sản phẩm khách cũ và SĐT/email/URL.
     */
    public function test_scrubs_legacy_brand_names_and_pii_from_title_and_search_description(): void
    {
        $dirtyRef = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Kiểu chữ thư pháp Trà Sữa Mây Hồng 0909123456',
            searchDescription: 'Bộ chữ bút lông mềm của Trà Sữa Mây Hồng cho Hồng Trà Kem Cheese tại https://mayhong.vn email cskh@mayhong.vn',
            tags: ['thư pháp', 'Trà Sữa Mây Hồng'],
            rawDna: [
                'typography'         => ['font_group' => 'calligraphy'],
                'style_summary'      => 'Chữ thư pháp bút lông mềm',
                'content_exclusions' => [
                    'product_names' => ['Hồng Trà Kem Cheese'],
                ],
            ],
            exclusions: [
                'brand_names' => ['Trà Sữa Mây Hồng'],
            ],
            syncVector: true,
        );

        /** @var VisualIngredientMatcherService $matcher */
        $matcher = $this->app->make(VisualIngredientMatcherService::class);
        $result = $matcher->matchCandidatesBySection('kiểu chữ thư pháp bút lông mềm');

        $this->assertCount(1, $result['typography']);
        $item = $result['typography'][0];
        $this->assertSame($dirtyRef->id, $item['reference_id']);

        $this->assertStringContainsString('Kiểu chữ thư pháp', $item['title']);
        $this->assertStringNotContainsString('Trà Sữa Mây Hồng', $item['title']);
        $this->assertStringNotContainsString('0909123456', $item['title']);

        $this->assertStringContainsString('Bộ chữ bút lông mềm', $item['search_description']);
        $this->assertStringNotContainsString('Trà Sữa Mây Hồng', $item['search_description']);
        $this->assertStringNotContainsString('Hồng Trà Kem Cheese', $item['search_description']);
        $this->assertStringNotContainsString('mayhong.vn', $item['search_description']);
        $this->assertStringNotContainsString('cskh@mayhong.vn', $item['search_description']);
    }

    /**
     * CHỨC NĂNG: `matchForBrief` giữ tương thích ngược; `SearchVisualStyleTool` trả cả
     *            `matched_ingredients` lẫn `ingredient_candidates_by_section` và chỉ gọi embedding chất liệu đúng 1 lần.
     */
    public function test_match_for_brief_compatibility_and_tool_calls_ingredient_embedding_once(): void
    {
        $typoTop = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ thư pháp bút lông truyền thống',
            searchDescription: 'Kiểu chữ thư pháp bút lông mềm mại',
            tags: ['thư pháp', 'bút lông'],
            rawDna: ['typography' => ['font_group' => 'calligraphy', 'weight' => 'medium']],
            syncVector: true,
        );
        $typoSecond = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ bút lông đơn giản',
            searchDescription: 'Nét chữ gọn',
            tags: ['bút lông'],
            rawDna: ['typography' => ['font_group' => 'brush', 'weight' => 'regular']],
            syncVector: true,
        );

        $decorTop = $this->createIngredient(
            category: VisualIngredientCategory::DecorationMotif->value,
            title: 'Họa tiết hoa cúc lá trà thảo mộc',
            searchDescription: 'Hoa cúc nhỏ và lá trà đặt góc tem',
            tags: ['hoa cúc', 'lá trà', 'thảo mộc'],
            rawDna: ['decoration' => ['motif_groups' => ['floral', 'leaves'], 'placement' => 'corners']],
            syncVector: true,
        );
        $decorSecond = $this->createIngredient(
            category: VisualIngredientCategory::DecorationMotif->value,
            title: 'Viền hoa cúc đơn',
            searchDescription: 'Một bông hoa nhỏ',
            tags: ['hoa cúc'],
            rawDna: ['decoration' => ['motif_groups' => ['floral'], 'placement' => 'border']],
            syncVector: true,
        );

        $query = 'chữ thư pháp bút lông kết hợp họa tiết hoa cúc lá trà thảo mộc';

        /** @var VisualIngredientMatcherService $matcher */
        $matcher = $this->app->make(VisualIngredientMatcherService::class);
        $briefMatches = $matcher->matchForBrief($query, [], 4);

        $this->assertCount(2, $briefMatches);
        $this->assertGreaterThanOrEqual($briefMatches[1]['score'], $briefMatches[0]['score']);

        $bySectionFromBrief = collect($briefMatches)->keyBy('recommended_dna_section');
        $this->assertSame($typoTop->id, $bySectionFromBrief['typography']['reference_id'] ?? null);
        $this->assertSame($decorTop->id, $bySectionFromBrief['decoration']['reference_id'] ?? null);
        $this->assertNotSame($typoSecond->id, $bySectionFromBrief['typography']['reference_id'] ?? null);
        $this->assertNotSame($decorSecond->id, $bySectionFromBrief['decoration']['reference_id'] ?? null);

        foreach ($briefMatches as $item) {
            $this->assertArrayHasKey('reference_id', $item);
            $this->assertArrayHasKey('dna_source_token', $item);
            $this->assertArrayHasKey('ingredient_category', $item);
            $this->assertArrayHasKey('category_label', $item);
            $this->assertArrayHasKey('recommended_dna_section', $item);
            $this->assertArrayHasKey('title', $item);
            $this->assertArrayHasKey('search_description', $item);
            $this->assertArrayHasKey('score', $item);
            $this->assertArrayHasKey('taste_boost', $item);
            $this->assertArrayHasKey('channel_scores', $item);
            $this->assertSame(['vector', 'keyword', 'color'], array_keys($item['channel_scores']));
            $this->assertArrayHasKey('matched_keywords', $item);
            $this->assertArrayHasKey('section_preview', $item);
        }

        // 1. Khi kho chưa có VisualStyle nào: mọi lượt gọi embedding trong `executeSearch` đều thuộc về chất liệu -> đúng 1 lần.
        $this->fakeEmbeddingGateway->callCount = 0;
        $ctx = new AgentExecutionContext(userId: null);
        /** @var SearchVisualStyleTool $tool */
        $tool = $this->app->make(SearchVisualStyleTool::class);

        $rawJson = $tool->executeSearch([
            'case_id'     => 'matcher-tool-case-01',
            'design_type' => VisualDesignType::PrintLabel->value,
            'query_text'  => $query,
        ], $ctx);

        $this->assertSame(1, $this->fakeEmbeddingGateway->callCount);

        $payload = json_decode($rawJson, true);
        $this->assertTrue($payload['ok']);
        $this->assertArrayHasKey('matched_ingredients', $payload);
        $this->assertArrayHasKey('ingredient_candidates_by_section', $payload);
        $this->assertSame(
            ['typography', 'composition', 'environment', 'decoration', 'color_mood'],
            array_keys($payload['ingredient_candidates_by_section']),
        );
        $this->assertCount(2, $payload['ingredient_candidates_by_section']['typography']);
        $this->assertCount(2, $payload['ingredient_candidates_by_section']['decoration']);
        $this->assertSame([], $payload['ingredient_candidates_by_section']['composition']);
        $this->assertSame([], $payload['ingredient_candidates_by_section']['environment']);

        $this->assertCount(2, $payload['matched_ingredients']);
        $toolTopBySection = collect($payload['matched_ingredients'])->keyBy('recommended_dna_section');
        $this->assertSame(
            $payload['ingredient_candidates_by_section']['typography'][0]['reference_id'],
            $toolTopBySection['typography']['reference_id'] ?? null,
        );
        $this->assertSame(
            $payload['ingredient_candidates_by_section']['decoration'][0]['reference_id'],
            $toolTopBySection['decoration']['reference_id'] ?? null,
        );

        // 2. Khi có thêm VisualStyle hoạt động: tổng số lần gọi embedding = 2 (1 cho Style + 1 cho Chất liệu, không phải 3).
        VisualStyle::query()->create([
            'name'                  => 'Tem Nhãn Thảo Mộc Nền Sáng',
            'description'           => 'Tem nhãn phẳng 2D cho trà thảo mộc',
            'design_type'           => VisualDesignType::PrintLabel->value,
            'schema_version'        => '2.0',
            'dna_json'              => ['style_summary' => 'Tem nhãn thảo mộc phẳng 2D'],
            'version'               => 1,
            'active_version_number' => 1,
            'status'                => VisualStyleStatus::Active->value,
            'is_enabled'            => true,
        ]);

        $this->fakeEmbeddingGateway->callCount = 0;
        $tool->executeSearch([
            'case_id'     => 'matcher-tool-case-02',
            'design_type' => VisualDesignType::PrintLabel->value,
            'query_text'  => $query,
        ], $ctx);

        $this->assertSame(2, $this->fakeEmbeddingGateway->callCount);
    }

    /**
     * CHỨC NĂNG: Giả lập `PythonEngineClientContract` offline để `searchTopK` tính cosine bằng PHP thuần tất định.
     */
    private function bindOfflinePythonClient(): void
    {
        $offlinePython = new class implements PythonEngineClientContract
        {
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
    }

    /**
     * CHỨC NĂNG: Brief có dấu không khớp nhầm từ khác dấu, nhưng vẫn tìm được tiêu đề viết không dấu và brief gõ không dấu.
     */
    public function test_accented_query_does_not_match_words_with_different_accents(): void
    {
        config()->set('visualstyle.embedding.enabled', false);
        $this->forgetMatchingSingletons();

        $cat = VisualIngredientCategory::Typography->value;
        $wrong = $this->createIngredient(category: $cat, title: 'Màu chủ đạo sắc hòa nhã', searchDescription: null, tags: []);
        $right = $this->createIngredient(category: $cat, title: 'Chữ cọ hoa văn', searchDescription: null, tags: []);
        $plain = $this->createIngredient(category: $cat, title: 'Chu co hoa van', searchDescription: null, tags: []);

        $service = $this->app->make(VisualIngredientMatcherService::class);
        $idsFor = static fn (string $q): array => array_column($service->matchCandidatesBySection($q, [], 5)['typography'], 'reference_id');

        $this->assertEqualsCanonicalizing([$right->id, $plain->id], $idsFor('chữ hoa'));
        $this->assertContains($right->id, $idsFor('chu co'));
        $this->assertNotContains($wrong->id, $idsFor('chữ'));
        // "đỏ" quá ngắn nên bị bỏ khỏi từ khóa, nhưng câu gốc vẫn là câu có dấu: "hoa" không được khớp "hòa".
        $this->assertNotContains($wrong->id, $idsFor('hoa đỏ'));
    }

    /**
     * CHỨC NĂNG: `section_preview` gửi cho Agent không chứa tên thương hiệu khách cũ, kể cả trong mảng lồng nhau.
     */
    public function test_section_preview_is_scrubbed_before_reaching_agent(): void
    {
        $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ thư pháp',
            rawDna: ['typography' => ['font_group' => 'brush_script', 'notes' => 'Chữ Mây Trắng cong', 'roles' => ['brand' => ['sample' => 'Mây Trắng 0909123456']]]],
            exclusions: ['brand_names' => ['Mây Trắng']],
        );

        $items = $this->app->make(VisualIngredientMatcherService::class)->matchCandidatesBySection('chữ thư pháp')['typography'];

        $this->assertCount(1, $items);
        $this->assertSame('brush_script', $items[0]['section_preview']['font_group']);
        $json = (string) json_encode($items, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Mây Trắng', $json);
        $this->assertStringNotContainsString('0909', $json);
    }

    /**
     * CHỨC NĂNG: Giả lập `CoreAiEmbeddingContract` ánh xạ văn bản sang vector 6 chiều theo nhóm ngữ nghĩa.
     *
     * @param  (callable(string, string): list<float>)|null  $vectorResolver
     * @param  (callable(int): bool)|null  $shouldFail
     */
    private function bindFakeEmbeddingGateway(?callable $vectorResolver = null, ?callable $shouldFail = null): void
    {
        $defaultResolver = static fn (string $text): array => self::semanticVectorForText($text);

        $gateway = new class($vectorResolver ?? $defaultResolver, $shouldFail) implements CoreAiEmbeddingContract
        {
            public int $callCount = 0;

            /** @var callable */
            private $vectorResolver;

            /** @var callable|null */
            private $shouldFail;

            public function __construct(callable $vectorResolver, ?callable $shouldFail)
            {
                $this->vectorResolver = $vectorResolver;
                $this->shouldFail = $shouldFail;
            }

            public function embed(AiEmbeddingRequest $req): AiEmbeddingResponse
            {
                $this->callCount++;
                if ($this->shouldFail !== null && ($this->shouldFail)($this->callCount) === true) {
                    throw new RuntimeException('Simulated embedding gateway error');
                }

                $text = (string) ($req->texts[0] ?? '');
                $rawVec = ($this->vectorResolver)($text, (string) ($req->taskType ?? ''));
                $normalized = AiEmbeddingResponse::l2Normalize($rawVec);

                return new AiEmbeddingResponse(
                    vectors: [$normalized],
                    dimensions: count($normalized),
                    usage: new AiUsageDto(inputUnits: max(1, mb_strlen($text, 'UTF-8'))),
                    providerKey: 'fake',
                    modelId: 'semantic-test-v1',
                    latencyMs: 1,
                );
            }
        };

        $this->fakeEmbeddingGateway = $gateway;
        $this->app->instance(CoreAiEmbeddingContract::class, $gateway);
        $this->forgetMatchingSingletons();
    }

    /**
     * CHỨC NĂNG: Sinh vector 6 chiều tất định dựa trên nội dung văn bản (hỗ trợ đa chủ đề trong cùng câu).
     *
     * @return list<float>
     */
    private static function semanticVectorForText(string $text): array
    {
        $low = mb_strtolower($text, 'UTF-8');
        $vec = [0.0, 0.0, 0.0, 0.0, 0.0, 0.0];

        // Trục 0: Thư pháp / bút lông / ông đồ / chữ viết tay truyền thống.
        foreach (['bút lông', 'mực tàu', 'ông đồ', 'thư pháp', 'calligraphy'] as $kw) {
            if (str_contains($low, $kw)) {
                $vec[0] = 1.0;
                break;
            }
        }

        // Trục 1: Thảo mộc / hoa cúc / lá trà / sinh thái.
        foreach (['hoa cúc', 'lá trà', 'thảo mộc', 'sinh thái', 'botanical'] as $kw) {
            if (str_contains($low, $kw)) {
                $vec[1] = 1.0;
                break;
            }
        }

        // Trục 2: Chất liệu nền giấy dó / giấy thủ công / vân sợi.
        foreach (['giấy dó', 'vân sợi', 'thủ công', 'textured'] as $kw) {
            if (str_contains($low, $kw)) {
                $vec[2] = 1.0;
                break;
            }
        }

        // Trục 3: Bố cục khung lưới / chia cột / tạp chí (editorial).
        foreach (['chia cột', 'khung lưới', 'tạp chí', 'editorial'] as $kw) {
            if (str_contains($low, $kw)) {
                $vec[3] = 1.0;
                break;
            }
        }

        // Trục 4: Công nghiệp / cơ khí / kỷ hà.
        foreach (['cơ khí', 'kim loại', 'kỷ hà'] as $kw) {
            if (str_contains($low, $kw)) {
                $vec[4] = 1.0;
                break;
            }
        }

        if (array_sum($vec) <= 0.0) {
            $vec[5] = 1.0;
        }

        return $vec;
    }

    /**
     * CHỨC NĂNG: Xóa cache singleton của các service embedding & matching khi đổi cấu hình/fake trong test.
     */
    private function forgetMatchingSingletons(): void
    {
        $this->app->forgetInstance(VisualStylePythonClient::class);
        $this->app->forgetInstance(VisualStyleEmbeddingService::class);
        $this->app->forgetInstance(VisualIngredientScorer::class);
        $this->app->forgetInstance(VisualIngredientMatcherService::class);
        $this->app->forgetInstance(VisualStyleMatchScorer::class);
        $this->app->forgetInstance(VisualStyleMatchService::class);
    }

    /**
     * CHỨC NĂNG: Tạo 1 bản ghi `VisualReference` kèm `VisualReferenceAnalysis` và tùy chọn đồng bộ vector.
     *
     * @param  list<string>  $tags
     * @param  array<string, mixed>  $rawDna
     * @param  array<string, mixed>  $exclusions
     * @param  array<string, mixed>|null  $pythonMetrics
     */
    private function createIngredient(
        string $category,
        string $title,
        ?string $searchDescription = 'Mô tả chất liệu kiểm thử',
        array $tags = ['chất liệu'],
        array $rawDna = [],
        array $exclusions = [],
        ?string $duplicateFamilyKey = null,
        ?array $pythonMetrics = null,
        string $usageScope = VisualReferenceUsageScope::LibraryShared->value,
        string $status = VisualReference::STATUS_READY,
        bool $isStale = false,
        bool $syncVector = false,
    ): VisualReference {
        $ref = VisualReference::query()->create([
            'title'                => $title,
            'ingredient_category'  => $category,
            'search_description'   => $searchDescription,
            'tags_json'            => $tags,
            'usage_scope'          => $usageScope,
            'allow_image_gen_ref'  => false,
            'duplicate_family_key' => $duplicateFamilyKey,
            'python_metrics_json'  => $pythonMetrics,
            'revision'             => 1,
            'status'               => $status,
        ]);

        $dna = $rawDna !== [] ? $rawDna : ['style_summary' => $title];
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id'     => $ref->id,
            'reference_revision'      => 1,
            'schema_version'          => '2.0',
            'raw_dna_json'            => $dna,
            'section_states_json'     => [],
            'normalized_traits_json'  => $dna,
            'content_exclusions_json' => $exclusions,
            'confidence'              => 0.92,
            'model_name'              => 'test-vision-v1',
            'provider_key'            => 'fake',
            'prompt_version'          => 2,
            'is_stale'                => $isStale,
        ]);

        if ($syncVector) {
            /** @var VisualStyleEmbeddingService $embeddingService */
            $embeddingService = $this->app->make(VisualStyleEmbeddingService::class);
            $embeddingService->syncReference($ref->fresh(['latestAnalysis', 'styleLinks.style']));
        }

        return $ref->fresh();
    }

    /**
     * CHỨC NĂNG: Chèn trực tiếp dòng vector cho `VisualReference` để kiểm thử bộ lọc điều kiện bắt buộc.
     *
     * @param  list<float>  $vector
     */
    private function insertRawReferenceVector(int $referenceId, array $vector): void
    {
        $normalized = AiEmbeddingResponse::l2Normalize($vector);

        VisualStyleEmbedding::query()->create([
            'entity_type'         => VisualStyleEmbedding::TYPE_REFERENCE_DNA,
            'entity_id'           => $referenceId,
            'visual_style_id'     => null,
            'visual_reference_id' => $referenceId,
            'design_type'         => null,
            'profile_key'         => 'fake:semantic-test-v1:' . count($normalized),
            'dimensions'          => count($normalized),
            'content_hash'        => hash('sha256', "raw-ref-vec:{$referenceId}"),
            'indexed_text'        => "raw vector {$referenceId}",
            'metadata_json'       => ['visual_reference_id' => $referenceId],
            'vector_blob'         => VisualStyleEmbedding::packVector($normalized),
        ]);
    }
}
