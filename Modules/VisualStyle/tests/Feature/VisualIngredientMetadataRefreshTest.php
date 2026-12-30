<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Models\User;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientAutoDescribeService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test kiểm thử hành vi cập nhật mô tả & thẻ tự
 * sinh khi giải mã lại (`VisualIngredientAutoDescribeService::fillMissing`,
 * `VisualIngredientAutoMetadataResolver`) và cờ `needs_reanalysis` trên
 * API `GET /api/v1/admin/visual-style/ingredients`.
 * =====================================================================
 */
class VisualIngredientMetadataRefreshTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Tạo user có danh sách quyền yêu cầu và trả header Bearer token.
     * INPUT : list<string> $permissions. OUTPUT: array<string, string>. SIDE EFFECT: ghi DB user/token.
     *
     * @param  list<string>  $permissions
     * @return array<string, string>
     */
    private function authHeaders(array $permissions = ['visual.style.view', 'visual.style.create', 'visual.style.manage']): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => 'Visual Metadata Refresh Tester',
            'email'    => 'visual-meta-' . uniqid('', true) . '@example.test',
            'password' => Hash::make('secret123'),
        ]);

        foreach (['visual.style.view', 'visual.style.create', 'visual.style.manage'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
        foreach ($permissions as $granted) {
            $user->givePermissionTo($granted);
        }

        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    /**
     * CHỨC NĂNG: Tạo bản ghi `VisualReference` kèm `MediaAsset` cho test.
     * INPUT : array<string, mixed> $attributes. OUTPUT: VisualReference. SIDE EFFECT: ghi DB.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function makeReference(array $attributes = []): VisualReference
    {
        $title = (string) ($attributes['title'] ?? 'Chất liệu mẫu');
        $asset = MediaAsset::query()->create([
            'kind'            => MediaAsset::KIND_IMAGE,
            'visibility'      => MediaAsset::VISIBILITY_PUBLIC,
            'folder'          => 'visual-styles',
            'title'           => $title,
            'checksum_sha256' => hash('sha256', uniqid($title, true)),
        ]);

        return VisualReference::query()->create(array_merge([
            'media_asset_id'      => $asset->id,
            'title'               => $title,
            'ingredient_category' => VisualIngredientCategory::DecorationMotif->value,
            'source_type'         => VisualReferenceSource::Upload->value,
            'usage_scope'         => VisualReferenceUsageScope::LibraryShared->value,
            'allow_image_gen_ref' => true,
            'revision'            => 1,
            'status'              => VisualReference::STATUS_READY,
        ], $attributes));
    }

    /**
     * CHỨC NĂNG: Tạo bản ghi `VisualReferenceAnalysis` với DNA V2 tùy chỉnh.
     * INPUT : VisualReference $reference, array<string, mixed> $rawDna, array<string, mixed> $overrides.
     * OUTPUT: VisualReferenceAnalysis. SIDE EFFECT: ghi DB `visual_reference_analyses`.
     *
     * @param  array<string, mixed>  $rawDna
     * @param  array<string, mixed>  $overrides
     */
    private function makeAnalysis(VisualReference $reference, array $rawDna, array $overrides = []): VisualReferenceAnalysis
    {
        return VisualReferenceAnalysis::query()->create(array_merge([
            'visual_reference_id'     => $reference->id,
            'reference_revision'      => (int) $reference->revision,
            'schema_version'          => '2.0',
            'raw_dna_json'            => $rawDna,
            'content_exclusions_json' => [],
            'is_stale'                => false,
            'diagnostics_json'        => [],
        ], $overrides));
    }

    /**
     * CHỨC NĂNG: Trả payload 8 DNA V2 mẫu đợt 1 (màu nước, mộc mạc, thư pháp).
     * OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    private function firstDnaPayload(): array
    {
        return [
            'typography' => [
                'font_group' => 'calligraphy',
                'weight'     => 'bold',
                'path_style' => 'arc_up',
            ],
            'decoration' => [
                'disable_all'  => false,
                'density'      => 'sparse',
                'placement'    => 'corners',
                'motif_groups' => ['hoa sen', 'lá trà'],
            ],
            'section_states' => [
                'typography' => 'applicable',
                'decoration' => 'applicable',
            ],
            'style_summary'   => 'Phong cách màu nước mộc mạc ấm áp',
            'tag_suggestions' => ['màu nước', 'hoa sen', 'mộc mạc'],
        ];
    }

    /**
     * CHỨC NĂNG: Trả payload 8 DNA V2 mẫu đợt 2 (tối giản, hình học, hiện đại).
     * OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    private function secondDnaPayload(): array
    {
        return [
            'typography' => [
                'font_group' => 'sans_serif',
                'weight'     => 'light',
                'path_style' => 'straight',
            ],
            'decoration' => [
                'disable_all'  => false,
                'density'      => 'minimal',
                'placement'    => 'frame_edge',
                'motif_groups' => ['đường kẻ mảnh', 'khung hình học'],
            ],
            'section_states' => [
                'typography' => 'applicable',
                'decoration' => 'applicable',
            ],
            'style_summary'   => 'Phong cách tối giản hình học sắc nét',
            'tag_suggestions' => ['tối giản', 'hình học', 'hiện đại'],
        ];
    }

    /**
     * CHỨC NĂNG: Lần 1 điền mô tả/thẻ và lưu `auto_metadata`; sau khi đánh dấu stale
     *            và giải mã lần 2 với DNA khác, mô tả và thẻ đổi theo lần 2 đồng thời
     *            giữ nguyên các khóa chẩn đoán cũ trong `diagnostics_json`.
     */
    public function test_reanalysis_updates_machine_generated_description_and_tags_and_preserves_diagnostics(): void
    {
        $service = app(VisualIngredientAutoDescribeService::class);
        $reference = $this->makeReference([
            'ingredient_category' => VisualIngredientCategory::DecorationMotif->value,
            'search_description'  => null,
            'tags_json'           => null,
        ]);

        $dna1 = $this->firstDnaPayload();
        $analysis1 = $this->makeAnalysis($reference, $dna1, [
            'diagnostics_json' => ['pipeline' => 'v2', 'latency_ms' => 240],
        ]);

        $afterFirst = $service->fillMissing($reference, $analysis1);
        $expectedDesc1 = $service->buildDescription(VisualIngredientCategory::DecorationMotif->value, $dna1);
        $expectedTags1 = ['màu nước', 'hoa sen', 'mộc mạc'];

        $this->assertNotSame('', $expectedDesc1);
        $this->assertSame($expectedDesc1, $afterFirst->search_description);
        $this->assertSame($expectedTags1, $afterFirst->tags_json);

        $freshAnalysis1 = $analysis1->fresh();
        $this->assertSame('v2', $freshAnalysis1->diagnostics_json['pipeline'] ?? null);
        $this->assertSame(240, $freshAnalysis1->diagnostics_json['latency_ms'] ?? null);
        $this->assertSame([
            'search_description' => $expectedDesc1,
            'tags'               => $expectedTags1,
        ], $freshAnalysis1->diagnostics_json['auto_metadata'] ?? null);

        // Đánh dấu lần 1 stale và giải mã lại lần 2 với DNA khác.
        $freshAnalysis1->update(['is_stale' => true]);
        $reference->update(['revision' => 2]);

        $dna2 = $this->secondDnaPayload();
        $analysis2 = $this->makeAnalysis($reference->fresh(), $dna2, [
            'diagnostics_json' => ['pipeline' => 'v2', 'attempt' => 2],
        ]);

        $afterSecond = $service->fillMissing($reference->fresh(), $analysis2);
        $expectedDesc2 = $service->buildDescription(VisualIngredientCategory::DecorationMotif->value, $dna2);
        $expectedTags2 = ['tối giản', 'hình học', 'hiện đại'];

        $this->assertNotSame($expectedDesc1, $expectedDesc2);
        $this->assertSame($expectedDesc2, $afterSecond->search_description);
        $this->assertSame($expectedTags2, $afterSecond->tags_json);

        $freshAnalysis2 = $analysis2->fresh();
        $this->assertSame('v2', $freshAnalysis2->diagnostics_json['pipeline'] ?? null);
        $this->assertSame(2, $freshAnalysis2->diagnostics_json['attempt'] ?? null);
        $this->assertSame([
            'search_description' => $expectedDesc2,
            'tags'               => $expectedTags2,
        ], $freshAnalysis2->diagnostics_json['auto_metadata'] ?? null);
    }

    /**
     * CHỨC NĂNG: Nhân viên sửa mô tả sau lần 1 thì lần 2 giữ mô tả nhân viên nhưng vẫn
     *            cập nhật thẻ; ngược lại nhân viên sửa hoặc đảo thứ tự thẻ thì lần 2 giữ
     *            thẻ nhân viên nhưng vẫn cập nhật mô tả.
     */
    public function test_reanalysis_keeps_staff_edited_field_while_updating_other_machine_field(): void
    {
        $service = app(VisualIngredientAutoDescribeService::class);
        $dna1 = $this->firstDnaPayload();
        $dna2 = $this->secondDnaPayload();
        $expectedDesc2 = $service->buildDescription(VisualIngredientCategory::DecorationMotif->value, $dna2);
        $expectedTags2 = ['tối giản', 'hình học', 'hiện đại'];

        // Trường hợp 1: Nhân viên sửa mô tả, giữ nguyên thẻ do máy viết.
        $refEditedDesc = $this->makeReference(['search_description' => null, 'tags_json' => null]);
        $a1 = $this->makeAnalysis($refEditedDesc, $dna1);
        $service->fillMissing($refEditedDesc, $a1);

        $refEditedDesc->update(['search_description' => 'Mô tả thủ công do nhân viên chỉnh sửa']);
        $a1->update(['is_stale' => true]);
        $a2 = $this->makeAnalysis($refEditedDesc->fresh(), $dna2);

        $updatedDescCase = $service->fillMissing($refEditedDesc->fresh(), $a2);
        $this->assertSame('Mô tả thủ công do nhân viên chỉnh sửa', $updatedDescCase->search_description);
        $this->assertSame($expectedTags2, $updatedDescCase->tags_json);

        // Trường hợp 2: Nhân viên sửa thẻ, giữ nguyên mô tả do máy viết.
        $refEditedTags = $this->makeReference(['search_description' => null, 'tags_json' => null]);
        $b1 = $this->makeAnalysis($refEditedTags, $dna1);
        $service->fillMissing($refEditedTags, $b1);

        $refEditedTags->update(['tags_json' => ['nhân viên gắn', 'ưu tiên']]);
        $b1->update(['is_stale' => true]);
        $b2 = $this->makeAnalysis($refEditedTags->fresh(), $dna2);

        $updatedTagsCase = $service->fillMissing($refEditedTags->fresh(), $b2);
        $this->assertSame($expectedDesc2, $updatedTagsCase->search_description);
        $this->assertSame(['nhân viên gắn', 'ưu tiên'], $updatedTagsCase->tags_json);

        // Trường hợp 3: Nhân viên chỉ đổi thứ tự thẻ (so sánh thẻ có phân biệt thứ tự) -> vẫn giữ thẻ nhân viên.
        $refReorderedTags = $this->makeReference(['search_description' => null, 'tags_json' => null]);
        $c1 = $this->makeAnalysis($refReorderedTags, $dna1);
        $service->fillMissing($refReorderedTags, $c1);

        $reorderedTags = ['hoa sen', 'màu nước', 'mộc mạc'];
        $refReorderedTags->update(['tags_json' => $reorderedTags]);
        $c1->update(['is_stale' => true]);
        $c2 = $this->makeAnalysis($refReorderedTags->fresh(), $dna2);

        $updatedReorderedCase = $service->fillMissing($refReorderedTags->fresh(), $c2);
        $this->assertSame($expectedDesc2, $updatedReorderedCase->search_description);
        $this->assertSame($reorderedTags, $updatedReorderedCase->tags_json);
    }

    /**
     * CHỨC NĂNG: Bản phân tích cũ trước nâng cấp không có `auto_metadata` trong
     *            `diagnostics_json` vẫn được nhận diện qua closure dựng lại và cập nhật.
     */
    public function test_reanalysis_recognizes_legacy_analysis_without_auto_metadata(): void
    {
        $service = app(VisualIngredientAutoDescribeService::class);
        $dna1 = $this->firstDnaPayload();
        $dna2 = $this->secondDnaPayload();

        $legacyDesc = $service->buildDescription(VisualIngredientCategory::DecorationMotif->value, $dna1);
        $reference = $this->makeReference([
            'ingredient_category' => VisualIngredientCategory::DecorationMotif->value,
            'search_description'  => $legacyDesc,
            'tags_json'           => ['màu nước', 'hoa sen', 'mộc mạc'],
        ]);

        // Bản phân tích cũ không có khóa `auto_metadata`.
        $this->makeAnalysis($reference, $dna1, [
            'is_stale'         => true,
            'diagnostics_json' => ['legacy_run' => true],
        ]);

        $reference->update(['revision' => 2]);
        $analysis2 = $this->makeAnalysis($reference->fresh(), $dna2);

        $updated = $service->fillMissing($reference->fresh(), $analysis2);
        $expectedDesc2 = $service->buildDescription(VisualIngredientCategory::DecorationMotif->value, $dna2);

        $this->assertSame($expectedDesc2, $updated->search_description);
        $this->assertSame(['tối giản', 'hình học', 'hiện đại'], $updated->tags_json);
    }

    /**
     * CHỨC NĂNG: Khi ngăn chất liệu bị đổi giữa 2 lần phân tích (kể cả khi bản cũ
     *            chưa có `auto_metadata`), hệ thống vẫn nhận ra bản cũ do máy viết và cập nhật.
     */
    public function test_reanalysis_recognizes_machine_metadata_after_category_change(): void
    {
        $service = app(VisualIngredientAutoDescribeService::class);
        $dna1 = $this->firstDnaPayload();
        $dna2 = $this->secondDnaPayload();

        $descAsTypography = $service->buildDescription(VisualIngredientCategory::Typography->value, $dna1);
        $descAsDecoration = $service->buildDescription(VisualIngredientCategory::DecorationMotif->value, $dna1);
        $this->assertNotSame($descAsTypography, $descAsDecoration);

        $reference = $this->makeReference([
            'ingredient_category' => VisualIngredientCategory::Typography->value,
            'search_description'  => $descAsTypography,
            'tags_json'           => ['màu nước', 'hoa sen', 'mộc mạc'],
        ]);

        // Phân tích cũ không có `auto_metadata` để buộc resolver dựng lại theo mọi ngăn.
        $this->makeAnalysis($reference, $dna1, [
            'is_stale'         => true,
            'diagnostics_json' => null,
        ]);

        // Đổi ngăn sang DecorationMotif rồi giải mã lần 2.
        $reference->update([
            'ingredient_category' => VisualIngredientCategory::DecorationMotif->value,
            'revision'            => 2,
        ]);
        $analysis2 = $this->makeAnalysis($reference->fresh(), $dna2);

        $updated = $service->fillMissing($reference->fresh(), $analysis2);
        $expectedDesc2 = $service->buildDescription(VisualIngredientCategory::DecorationMotif->value, $dna2);

        $this->assertSame($expectedDesc2, $updated->search_description);
        $this->assertSame(['tối giản', 'hình học', 'hiện đại'], $updated->tags_json);
    }

    /**
     * CHỨC NĂNG: Đổi ngăn rồi đồng bộ lại trên cùng lần phân tích: mô tả máy viết đổi
     *            theo ngăn mới, và lần giải mã sau vẫn nhận ra để thay tiếp.
     */
    public function test_category_change_on_same_analysis_keeps_machine_metadata_replaceable(): void
    {
        $service = app(VisualIngredientAutoDescribeService::class);
        $dna1 = $this->firstDnaPayload();
        $dna2 = $this->secondDnaPayload();
        $typography = VisualIngredientCategory::Typography->value;

        $reference = $this->makeReference(['search_description' => null, 'tags_json' => null]);
        $analysis1 = $this->makeAnalysis($reference, $dna1);
        $service->fillMissing($reference, $analysis1);

        $reference->fresh()->update(['ingredient_category' => $typography]);
        $moved = $service->fillMissing($reference->fresh(), $analysis1->fresh());
        $this->assertSame($service->buildDescription($typography, $dna1), $moved->search_description);

        $analysis1->fresh()->update(['is_stale' => true]);
        $updated = $service->fillMissing($moved, $this->makeAnalysis($moved, $dna2));
        $this->assertSame($service->buildDescription($typography, $dna2), $updated->search_description);
    }

    /**
     * CHỨC NĂNG: Khi DNA mới rỗng (không sinh được mô tả/thẻ mới), hệ thống không
     *            được xóa mô tả hoặc thẻ đang có.
     */
    public function test_reanalysis_with_empty_dna_does_not_clear_existing_metadata(): void
    {
        $service = app(VisualIngredientAutoDescribeService::class);
        $dna1 = $this->firstDnaPayload();

        $reference = $this->makeReference([
            'search_description' => null,
            'tags_json'          => null,
        ]);

        $analysis1 = $this->makeAnalysis($reference, $dna1);
        $afterFirst = $service->fillMissing($reference, $analysis1);
        $desc1 = $afterFirst->search_description;
        $tags1 = $afterFirst->tags_json;

        $this->assertNotEmpty($desc1);
        $this->assertNotEmpty($tags1);

        $analysis1->update(['is_stale' => true]);
        $emptyAnalysis = $this->makeAnalysis($reference->fresh(), []);

        $afterEmpty = $service->fillMissing($reference->fresh(), $emptyAnalysis);
        $this->assertSame($desc1, $afterEmpty->search_description);
        $this->assertSame($tags1, $afterEmpty->tags_json);
    }

    /**
     * CHỨC NĂNG: API `GET /api/v1/admin/visual-style/ingredients` trả cờ `needs_reanalysis`
     *            chính xác cho 3 trạng thái: chưa từng giải mã (false), có bản mới (false),
     *            và đã cắt lại nên chỉ còn bản stale (true).
     */
    public function test_ingredients_index_api_returns_accurate_needs_reanalysis_flag(): void
    {
        $headers = $this->authHeaders();

        $neverAnalyzed = $this->makeReference(['title' => 'Chưa từng giải mã']);

        $freshAnalyzed = $this->makeReference(['title' => 'Đã giải mã còn mới']);
        $this->makeAnalysis($freshAnalyzed, $this->firstDnaPayload(), ['is_stale' => false]);

        $recroppedStale = $this->makeReference([
            'title'          => 'Đã cắt lại chỉ còn bản stale',
            'revision'       => 2,
            'crop_rect_json' => ['x' => 0.1, 'y' => 0.1, 'width' => 0.8, 'height' => 0.8],
        ]);
        $this->makeAnalysis($recroppedStale, $this->firstDnaPayload(), [
            'reference_revision' => 1,
            'is_stale'           => true,
        ]);

        $response = $this->withHeaders($headers)
            ->getJson('/api/v1/admin/visual-style/ingredients?per_page=50');

        $response->assertOk();
        $itemsById = collect($response->json('data.items'))->keyBy('id');

        $this->assertArrayHasKey($neverAnalyzed->id, $itemsById->all());
        $this->assertArrayHasKey($freshAnalyzed->id, $itemsById->all());
        $this->assertArrayHasKey($recroppedStale->id, $itemsById->all());

        $this->assertFalse($itemsById->get($neverAnalyzed->id)['needs_reanalysis']);
        $this->assertNull($itemsById->get($neverAnalyzed->id)['latest_analysis']);

        $this->assertFalse($itemsById->get($freshAnalyzed->id)['needs_reanalysis']);
        $this->assertNotNull($itemsById->get($freshAnalyzed->id)['latest_analysis']);

        $this->assertTrue($itemsById->get($recroppedStale->id)['needs_reanalysis']);
        $this->assertNull($itemsById->get($recroppedStale->id)['latest_analysis']);
    }
}
