<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\VisualStyle\DTOs\VisualStyleMixRequestDto;
use Modules\VisualStyle\DTOs\VisualStyleMixResultDto;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử luật quyền đóng góp của từng ngăn chất liệu
 * khi phối DNA (`VisualStyleMixResolverService` → `VisualStyleMixLayerMerger`):
 * mỗi ảnh chỉ thay phần thuộc ngăn của nó, không để sót giá trị cũ thuộc
 * ngăn đó từ Style nền, không phụ thuộc thứ tự khóa trong `dna_sources`,
 * và giữ nguyên snapshot `resolved_dna_json` đã lưu khi ảnh giải mã lại.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - makeStyle() / makeReference() / resolve(): dựng dữ liệu mẫu và chạy phối.
 * - test_*(): kiểm chứng 7 tình huống theo đề bài và trường hợp ảnh không đóng góp.
 * =====================================================================
 */
class VisualStyleMixIngredientOwnershipTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Tạo Style nền đã phát hành với nhóm DNA tùy chọn.
     *
     * @param  array<string, mixed>  $dna
     */
    private function makeStyle(array $dna, string $designType = VisualDesignType::PrintLabel->value): VisualStyle
    {
        return VisualStyle::query()->create([
            'name'        => 'Style nền kiểm thử ngăn chất liệu',
            'design_type' => $designType,
            'status'      => VisualStyleStatus::Active->value,
            'is_enabled'  => true,
            'dna_json'    => $dna,
        ]);
    }

    /**
     * CHỨC NĂNG: Tạo ảnh tham chiếu thuộc ngăn `$category` kèm bản phân tích DNA hiện hành.
     *
     * @param  array<string, mixed>  $rawDna
     */
    private function makeReference(string $category, array $rawDna): VisualReference
    {
        $ref = VisualReference::query()->create([
            'ingredient_category' => $category,
            'usage_scope'         => VisualReferenceUsageScope::LibraryShared->value,
            'status'              => VisualReference::STATUS_READY,
        ]);

        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $ref->id,
            'reference_revision'  => 1,
            'is_stale'            => false,
            'raw_dna_json'        => $rawDna,
        ]);

        return $ref;
    }

    /**
     * CHỨC NĂNG: Gọi `VisualStyleMixResolverService::resolve()` với cấu hình mặc định gọn.
     *
     * @param  array<string, mixed>  $extra
     */
    private function resolve(array $extra): VisualStyleMixResultDto
    {
        return app(VisualStyleMixResolverService::class)->resolve(new VisualStyleMixRequestDto(
            ...['caseId' => 'case-quyen-ngan', 'designType' => VisualDesignType::PrintLabel->value, ...$extra],
        ));
    }

    /** CHỨC NĂNG: (1) Style nền xanh + ảnh typography nền đỏ: màu và environment của Style giữ nguyên, typography lấy của ảnh. */
    public function test_typography_reference_only_replaces_typography_and_preserves_style_color_and_environment(): void
    {
        $style = $this->makeStyle([
            'color_mood' => [
                'background_color' => '#0B3D2E',
                'palette_hex'      => ['#0B3D2E', '#FFFFFF'],
                'color_roles'      => [
                    ['role' => 'background', 'hex' => '#0B3D2E', 'ratio' => 0.7],
                    ['role' => 'text', 'hex' => '#FFFFFF', 'ratio' => 0.3],
                ],
            ],
            'environment' => [
                'background_type' => 'solid',
                'backdrop'        => 'emerald_paper',
                'frame_style'     => 'thin_line',
            ],
            'typography' => [
                'font_group' => 'clean_sans',
                'weight'     => 'regular',
            ],
        ]);

        $typoRef = $this->makeReference(VisualIngredientCategory::Typography->value, [
            'typography' => [
                'font_group' => 'calligraphy',
                'weight'     => 'bold',
            ],
            'color_mood' => [
                'background_color' => '#B91C1C',
                'palette_hex'      => ['#B91C1C', '#FEF2F2'],
            ],
            'environment' => [
                'backdrop' => 'red_silk',
            ],
        ]);

        $result = $this->resolve([
            'styleId'    => $style->id,
            'dnaSources' => ['typography' => "ref:{$typoRef->id}"],
        ]);

        $this->assertSame('#0B3D2E', $result->resolvedDna['color_mood']['background_color']);
        $this->assertSame(['#0B3D2E', '#FFFFFF'], $result->resolvedDna['color_mood']['palette_hex']);
        $this->assertSame($style->dna_json['environment'], $result->resolvedDna['environment']);
        $this->assertSame(['font_group' => 'calligraphy', 'weight' => 'bold'], $result->resolvedDna['typography']);
    }

    /** CHỨC NĂNG: (2) Style có stroke_style và letter_effects; ảnh chữ không có hai trường này thì kết quả không còn hai trường đó. */
    public function test_typography_reference_removes_owned_style_fields_absent_from_reference(): void
    {
        $style = $this->makeStyle([
            'typography' => [
                'font_group'     => 'display_retro',
                'weight'         => 'heavy',
                'stroke_style'   => 'thick_sticker',
                'letter_effects' => ['đổ bóng', 'phát sáng viền'],
            ],
        ]);

        $typoRef = $this->makeReference(VisualIngredientCategory::Typography->value, [
            'typography' => [
                'font_group' => 'classic_serif',
                'weight'     => 'regular',
            ],
        ]);

        $result = $this->resolve([
            'styleId'    => $style->id,
            'dnaSources' => ['typography' => "ref:{$typoRef->id}"],
        ]);

        $this->assertSame(['font_group' => 'classic_serif', 'weight' => 'regular'], $result->resolvedDna['typography']);
        $this->assertArrayNotHasKey('stroke_style', $result->resolvedDna['typography']);
        $this->assertArrayNotHasKey('letter_effects', $result->resolvedDna['typography']);
    }

    /** CHỨC NĂNG: (3) Ảnh khung (composition) + ảnh nền (environment): frame_style của khung, backdrop của nền, hai thứ tự cho kết quả giống nhau. */
    public function test_frame_and_background_references_yield_identical_dna_regardless_of_source_order(): void
    {
        $style = $this->makeStyle([
            'composition' => [
                'layout_mode' => 'asymmetric',
                'alignment'   => 'left',
            ],
            'environment' => [
                'backdrop'        => 'old_wood',
                'background_type' => 'scene',
                'frame_style'     => 'dashed',
                'corner_style'    => 'pill',
                'layout_split'    => 'diagonal',
            ],
        ]);

        $frameRef = $this->makeReference(VisualIngredientCategory::LayoutFrame->value, [
            'composition' => [
                'layout_mode' => 'badge',
                'alignment'   => 'center',
            ],
            'environment' => [
                'frame_style'  => 'vintage_ornate',
                'corner_style' => 'sharp',
                'backdrop'     => 'ignored_backdrop_from_frame',
            ],
        ]);

        $bgRef = $this->makeReference(VisualIngredientCategory::BackgroundTexture->value, [
            'environment' => [
                'backdrop'        => 'cream_linen',
                'background_type' => 'textured',
                'frame_style'     => 'ignored_frame_from_background',
            ],
        ]);

        $frameFirst = $this->resolve([
            'caseId'     => 'case-khung-truoc',
            'styleId'    => $style->id,
            'dnaSources' => [
                'composition' => "ref:{$frameRef->id}",
                'environment' => "ref:{$bgRef->id}",
            ],
        ]);

        $bgFirst = $this->resolve([
            'caseId'     => 'case-nen-truoc',
            'styleId'    => $style->id,
            'dnaSources' => [
                'environment' => "ref:{$bgRef->id}",
                'composition' => "ref:{$frameRef->id}",
            ],
        ]);

        $this->assertSame('vintage_ornate', $frameFirst->resolvedDna['environment']['frame_style']);
        $this->assertSame('sharp', $frameFirst->resolvedDna['environment']['corner_style']);
        $this->assertArrayNotHasKey('layout_split', $frameFirst->resolvedDna['environment']);
        $this->assertSame('cream_linen', $frameFirst->resolvedDna['environment']['backdrop']);
        $this->assertSame($frameFirst->resolvedDna, $bgFirst->resolvedDna);
        $this->assertSame($frameFirst->provenance, $bgFirst->provenance);
        $this->assertSame("layer_3_dna_source:ref_{$bgRef->id}", $frameFirst->provenance['environment']);
        $this->assertContains("Giữ kiểu khung viền từ ảnh tham khảo #{$frameRef->id}", $frameFirst->keptSummary);
    }

    /** CHỨC NĂNG: (4) Ảnh nền chọn cho camera: chỉ BACKGROUND_CAMERA_SURFACE_FIELDS đổi, các trường camera khác của Style giữ nguyên. */
    public function test_background_texture_on_camera_only_replaces_surface_fields_and_keeps_other_camera_fields(): void
    {
        $style = $this->makeStyle([
            'camera' => [
                'lens_type'         => '85mm_macro',
                'photography_style' => 'studio_commercial',
                'perspective'       => 'eye_level',
                'render_mode'       => 'photograph',
                'surface_texture'   => 'smooth',
                'texture_intensity' => 'strong',
                'detail_level'      => 'minimal',
            ],
        ], VisualDesignType::ProductPhoto->value);

        $bgRef = $this->makeReference(VisualIngredientCategory::BackgroundTexture->value, [
            'camera' => [
                'surface_texture' => 'kraft',
                'detail_level'    => 'rich',
                'lens_type'       => '24mm_wide',
            ],
        ]);

        $result = $this->resolve([
            'designType' => VisualDesignType::ProductPhoto->value,
            'styleId'    => $style->id,
            'dnaSources' => ['camera' => "ref:{$bgRef->id}"],
        ]);

        $camera = $result->resolvedDna['camera'];
        $this->assertSame('85mm_macro', $camera['lens_type']);
        $this->assertSame('studio_commercial', $camera['photography_style']);
        $this->assertSame('eye_level', $camera['perspective']);
        $this->assertSame('kraft', $camera['surface_texture']);
        $this->assertSame('rich', $camera['detail_level']);
        $this->assertArrayNotHasKey('render_mode', $camera);
        $this->assertArrayNotHasKey('texture_intensity', $camera);
    }

    /** CHỨC NĂNG: (5) Ảnh full_design chọn cho typography: gộp như cũ, trường của Style mà ảnh không có vẫn còn. */
    public function test_full_design_reference_on_typography_merges_and_retains_missing_style_fields(): void
    {
        $style = $this->makeStyle([
            'typography' => [
                'font_group'     => 'display_retro',
                'stroke_style'   => 'thick_sticker',
                'letter_spacing' => 'wide',
            ],
        ]);

        $fullRef = $this->makeReference(VisualIngredientCategory::FullDesign->value, [
            'typography' => [
                'font_group' => 'handwritten',
            ],
        ]);

        $result = $this->resolve([
            'styleId'    => $style->id,
            'dnaSources' => ['typography' => "ref:{$fullRef->id}"],
        ]);

        $this->assertSame([
            'font_group'     => 'handwritten',
            'stroke_style'   => 'thick_sticker',
            'letter_spacing' => 'wide',
        ], $result->resolvedDna['typography']);
    }

    /** CHỨC NĂNG: (6) Ảnh họa tiết: excluded_motifs của Style vẫn còn sau khi ghép. */
    public function test_decoration_motif_reference_preserves_style_excluded_motifs(): void
    {
        $style = $this->makeStyle([
            'decoration' => [
                'density'         => 'dense',
                'placement'       => 'corners',
                'required_motifs' => ['hoa đào'],
                'excluded_motifs' => ['rồng', 'pháo hoa'],
            ],
        ]);

        $decoRef = $this->makeReference(VisualIngredientCategory::DecorationMotif->value, [
            'decoration' => [
                'density'      => 'sparse',
                'motif_groups' => ['leaves'],
            ],
        ]);

        $result = $this->resolve([
            'styleId'    => $style->id,
            'dnaSources' => ['decoration' => "ref:{$decoRef->id}"],
        ]);

        $this->assertSame('sparse', $result->resolvedDna['decoration']['density']);
        $this->assertSame(['leaves'], $result->resolvedDna['decoration']['motif_groups']);
        $this->assertArrayNotHasKey('placement', $result->resolvedDna['decoration']);
        $this->assertArrayNotHasKey('required_motifs', $result->resolvedDna['decoration']);
        $this->assertSame(['rồng', 'pháo hoa'], $result->resolvedDna['decoration']['excluded_motifs']);
    }

    /** CHỨC NĂNG: (7) Mix đã lưu: resolved_dna_json trong DB không đổi sau khi ảnh nguồn được giải mã lại (tạo bản phân tích mới). */
    public function test_saved_mix_resolved_dna_json_does_not_change_when_source_reference_is_reanalyzed(): void
    {
        $style = $this->makeStyle([
            'typography' => ['font_group' => 'clean_sans'],
        ]);

        $typoRef = $this->makeReference(VisualIngredientCategory::Typography->value, [
            'typography' => [
                'font_group' => 'calligraphy',
                'weight'     => 'bold',
            ],
        ]);

        $result = $this->resolve([
            'caseId'     => 'case-luu-snapshot',
            'styleId'    => $style->id,
            'dnaSources' => ['typography' => "ref:{$typoRef->id}"],
        ]);

        $savedBefore = VisualStyleMix::query()->findOrFail($result->mixId)->resolved_dna_json;
        $this->assertSame('calligraphy', $savedBefore['typography']['font_group']);

        // Giả lập giải mã lại ảnh nguồn với bản phân tích mới
        VisualReferenceAnalysis::query()
            ->where('visual_reference_id', $typoRef->id)
            ->update(['is_stale' => true]);

        $typoRef->update(['revision' => 2]);

        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $typoRef->id,
            'reference_revision'  => 2,
            'is_stale'            => false,
            'raw_dna_json'        => [
                'typography' => [
                    'font_group' => 'rounded_sans',
                    'weight'     => 'light',
                ],
            ],
        ]);

        $this->assertSame('rounded_sans', $typoRef->fresh()->latestAnalysis?->raw_dna_json['typography']['font_group']);

        $mixAfter = VisualStyleMix::query()->findOrFail($result->mixId);
        $this->assertSame($savedBefore, $mixAfter->resolved_dna_json);
    }

    /** CHỨC NĂNG: Thu hồi ảnh khung thì bản đã chốt trả cả bố cục lẫn kiểu khung về Style nền, giữ nền và chữ đã chốt; thu hồi ảnh nền thì giữ khung. */
    public function test_revoked_reference_in_locked_mix_reverts_only_its_own_fields(): void
    {
        $style = $this->makeStyle([
            'composition' => ['framing' => 'bo_cuc_style'],
            'environment' => ['frame_style' => 'khung_style', 'surface_texture' => 'nen_style'],
        ]);

        foreach (['frame' => ['bo_cuc_style', 'khung_style', 'giay_kraft'], 'background' => ['bo_cuc_anh', 'khung_anh', 'nen_style']] as $revoked => $expected) {
            $refs = [
                'frame'      => $this->makeReference(VisualIngredientCategory::LayoutFrame->value, [
                    'composition' => ['framing' => 'bo_cuc_anh'],
                    'environment' => ['frame_style' => 'khung_anh'],
                ]),
                'background' => $this->makeReference(VisualIngredientCategory::BackgroundTexture->value, [
                    'environment' => ['surface_texture' => 'giay_kraft'],
                ]),
            ];
            $this->resolve([
                'caseId'     => "case-thu-hoi-{$revoked}",
                'styleId'    => $style->id,
                'dnaSources' => ['composition' => "ref:{$refs['frame']->id}", 'environment' => "ref:{$refs['background']->id}"],
                'lockByUser' => true,
            ]);
            $refs[$revoked]->forceFill(['status' => VisualReference::STATUS_REVOKED])->save();

            $dna = $this->resolve(['caseId' => "case-thu-hoi-{$revoked}", 'briefText' => 'Thêm hoa sen vào góc trái'])->resolvedDna;

            $this->assertSame($expected, [
                $dna['composition']['framing'],
                $dna['environment']['frame_style'],
                $dna['environment']['surface_texture'],
            ], $revoked);
        }
    }

    /** CHỨC NĂNG: Ảnh không đóng góp trường hợp lệ không ghi provenance/keptSummary/section_states; companion khung không có ảnh nền vẫn ghi provenance theo ảnh khung. */
    public function test_non_contributing_traits_and_companion_provenance_edge_cases(): void
    {
        $style = $this->makeStyle([
            'environment' => [
                'backdrop'    => 'white_studio',
                'frame_style' => 'thin_line',
            ],
        ], VisualDesignType::ProductPhoto->value);

        $bgWithoutSurfaceCamera = $this->makeReference(VisualIngredientCategory::BackgroundTexture->value, [
            'camera' => ['lens_type' => '50mm'],
        ]);

        $noContrib = $this->resolve([
            'caseId'     => 'case-khong-dong-gop',
            'designType' => VisualDesignType::ProductPhoto->value,
            'styleId'    => $style->id,
            'dnaSources' => ['camera' => "ref:{$bgWithoutSurfaceCamera->id}"],
        ]);

        $this->assertSame([], $noContrib->resolvedDna['camera']);
        $this->assertSame(VisualStyleDnaAdapter::STATE_UNSET, $noContrib->resolvedDna['section_states']['camera']);
        $this->assertStringStartsWith('layer_4_published_style:', $noContrib->provenance['camera']);
        $this->assertNotContains("Giữ nhóm camera từ ảnh tham khảo #{$bgWithoutSurfaceCamera->id}", $noContrib->keptSummary);

        $frameWithBorder = $this->makeReference(VisualIngredientCategory::LayoutFrame->value, [
            'composition' => ['layout_mode' => 'centered'],
            'environment' => ['frame_style' => 'double_line'],
        ]);

        $onlyFrame = $this->resolve([
            'caseId'     => 'case-chi-khung',
            'designType' => VisualDesignType::ProductPhoto->value,
            'styleId'    => $style->id,
            'dnaSources' => ['composition' => "ref:{$frameWithBorder->id}"],
        ]);

        $this->assertSame('double_line', $onlyFrame->resolvedDna['environment']['frame_style']);
        $this->assertSame('white_studio', $onlyFrame->resolvedDna['environment']['backdrop']);
        $this->assertSame(VisualStyleDnaAdapter::STATE_APPLICABLE, $onlyFrame->resolvedDna['section_states']['environment']);
        $this->assertSame("layer_3_dna_source:ref_{$frameWithBorder->id}", $onlyFrame->provenance['environment']);
        $this->assertContains("Giữ kiểu khung viền từ ảnh tham khảo #{$frameWithBorder->id}", $onlyFrame->keptSummary);

        $frameWithoutBorder = $this->makeReference(VisualIngredientCategory::LayoutFrame->value, [
            'composition' => ['layout_mode' => 'grid'],
            'environment' => ['backdrop' => 'ignored_backdrop'],
        ]);

        $keepFrame = $this->resolve([
            'caseId'     => 'case-khung-khong-vien',
            'designType' => VisualDesignType::ProductPhoto->value,
            'styleId'    => $style->id,
            'dnaSources' => ['composition' => "ref:{$frameWithoutBorder->id}"],
        ]);

        $this->assertSame('thin_line', $keepFrame->resolvedDna['environment']['frame_style']);
        $this->assertStringStartsWith('layer_4_published_style:', $keepFrame->provenance['environment']);
        $this->assertNotContains("Giữ kiểu khung viền từ ảnh tham khảo #{$frameWithoutBorder->id}", $keepFrame->keptSummary);
    }
}
