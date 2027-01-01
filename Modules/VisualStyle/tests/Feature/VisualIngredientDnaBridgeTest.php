<?php

namespace Modules\VisualStyle\Tests\Feature;

use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaBridge;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaSchemaService;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử đơn vị/tích hợp nhẹ (không DB) cho cầu nối
 * `VisualIngredientDnaBridge`: chuyển DNA ngăn sang 8 nhóm DNA, quy tắc
 * quyền đóng góp khi ghép chất liệu và danh sách trường đi kèm.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - makeBridge(): khởi tạo cầu nối để kiểm thử.
 * - test_to_canonical_maps_typography_fields_and_metadata_correctly()
 * - test_to_canonical_skips_letter_effects_when_effect_types_is_empty()
 * - test_to_canonical_handles_empty_fields_with_all_sections_not_applicable()
 * - test_to_canonical_supports_single_enum_list_and_boolean_fields()
 * - test_apply_traits_respects_all_contribution_rules_and_edge_cases()
 * - test_companion_fields_returns_environment_frame_fields_only_for_layout_frame_composition()
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các nhóm DNA và trường chất liệu thử nghiệm.
 * - OUTPUT: Xác nhận ánh xạ và phạm vi thay thế trường.
 * =====================================================================
 */
class VisualIngredientDnaBridgeTest extends TestCase
{
    /** CHỨC NĂNG: Tạo thực thể cầu nối dùng schema thật của hệ thống. */
    private function makeBridge(): VisualIngredientDnaBridge
    {
        return new VisualIngredientDnaBridge(new VisualIngredientDnaSchemaService());
    }

    /**
     * CHỨC NĂNG: Kiểm tra `toCanonical()` với đầy đủ trường của ngăn `typography`,
     * loại bỏ `readability` (maps_to = null), giữ `content_exclusions` và `design_type = null`.
     */
    public function test_to_canonical_maps_typography_fields_and_metadata_correctly(): void
    {
        $bridge = $this->makeBridge();

        $exclusions = [
            'brand_names'           => ['Trà Sữa ABC'],
            'product_names'         => ['Trà Đào'],
            'contact_info'          => [],
            'characters_or_mascots' => [],
            'sample_text'           => ['TẾT SUM VẦY'],
        ];

        $canonical = $bridge->toCanonical(VisualIngredientCategory::Typography->value, [
            'schema_version' => '1.0',
            'category'       => VisualIngredientCategory::Typography->value,
            'fields'         => [
                'font_group'            => 'custom_lettering',
                'pictorial_elements'    => ['mái cổng cong ở trên cùng, do nét ngang dòng đầu kéo dài'],
                'attached_ornaments'    => ['hai đốm lửa đối xứng hai bên phía trên'],
                'line_arrangement'      => 'interlocked',
                'size_hierarchy'        => 'chữ cái đầu cao gấp đôi các chữ giữa',
                'effect_types'          => ['glow', 'outline'],
                'effect_intensity'      => 'subtle',
                'effect_color_relation' => 'same_as_text',
                'readability'           => 'hard',
            ],
            'style_summary'      => 'Chữ vẽ riêng lồng nét kiểu lễ hội',
            'style_constraints'  => 'Không đổi cấu trúc lồng dòng',
            'tag_suggestions'    => ['chữ cách điệu', 'lễ hội'],
            'confidence'         => 0.92,
            'content_exclusions' => $exclusions,
        ]);

        $this->assertNull($canonical['design_type']);
        $this->assertSame('Chữ vẽ riêng lồng nét kiểu lễ hội', $canonical['style_summary']);
        $this->assertSame('Không đổi cấu trúc lồng dòng', $canonical['style_constraints']);
        $this->assertSame(['chữ cách điệu', 'lễ hội'], $canonical['tag_suggestions']);
        $this->assertSame(0.92, $canonical['confidence']);
        $this->assertSame($exclusions, $canonical['content_exclusions']);

        $this->assertSame('custom_lettering', $canonical['typography']['font_group']);
        $this->assertSame(
            ['mái cổng cong ở trên cùng, do nét ngang dòng đầu kéo dài'],
            $canonical['typography']['pictorial_elements'],
        );
        $this->assertSame(
            ['hai đốm lửa đối xứng hai bên phía trên'],
            $canonical['typography']['attached_ornaments'],
        );
        $this->assertSame('interlocked', $canonical['typography']['line_arrangement']);
        $this->assertSame('chữ cái đầu cao gấp đôi các chữ giữa', $canonical['typography']['size_hierarchy']);
        $this->assertSame(
            ['Tỏa sáng quanh chữ', 'Viền ngoài', 'nhẹ, cùng màu chữ'],
            $canonical['typography']['letter_effects'],
        );

        foreach (VisualStyleDnaAdapter::allSections() as $section) {
            $this->assertArrayNotHasKey('readability', $canonical[$section]);
        }
        $this->assertArrayNotHasKey('extra_fields', $canonical);

        $this->assertSame([], $canonical['color_mood']);
        $this->assertSame([], $canonical['environment']);
        $this->assertSame(VisualStyleDnaAdapter::STATE_APPLICABLE, $canonical['section_states']['typography']);
        $this->assertSame(VisualStyleDnaAdapter::STATE_NOT_APPLICABLE, $canonical['section_states']['color_mood']);
        $this->assertSame(VisualStyleDnaAdapter::STATE_NOT_APPLICABLE, $canonical['section_states']['environment']);
    }

    /**
     * CHỨC NĂNG: Kiểm tra khi `effect_types` rỗng nhưng `effect_intensity` / `effect_color_relation`
     * có giá trị thì đích `typography.letter_effects` vẫn bị bỏ hoàn toàn.
     */
    public function test_to_canonical_skips_letter_effects_when_effect_types_is_empty(): void
    {
        $bridge = $this->makeBridge();

        $canonical = $bridge->toCanonical(VisualIngredientCategory::Typography->value, [
            'schema_version' => '1.0',
            'category'       => VisualIngredientCategory::Typography->value,
            'fields'         => [
                'font_group'            => 'clean_sans',
                'effect_types'          => [],
                'effect_intensity'      => 'strong',
                'effect_color_relation' => 'contrasting',
            ],
        ]);

        $this->assertSame('clean_sans', $canonical['typography']['font_group']);
        $this->assertArrayNotHasKey('letter_effects', $canonical['typography']);
        $this->assertSame(VisualStyleDnaAdapter::STATE_APPLICABLE, $canonical['section_states']['typography']);
    }

    /**
     * CHỨC NĂNG: Kiểm tra khi `fields` rỗng thì không phát sinh lỗi và toàn bộ 8 nhóm đều `not_applicable`.
     */
    public function test_to_canonical_handles_empty_fields_with_all_sections_not_applicable(): void
    {
        $bridge = $this->makeBridge();

        $canonical = $bridge->toCanonical(VisualIngredientCategory::Typography->value, [
            'schema_version' => '1.0',
            'category'       => VisualIngredientCategory::Typography->value,
            'fields'         => [],
        ]);

        $this->assertNull($canonical['design_type']);

        foreach (VisualStyleDnaAdapter::allSections() as $section) {
            $this->assertSame([], $canonical[$section]);
            $this->assertSame(
                VisualStyleDnaAdapter::STATE_NOT_APPLICABLE,
                $canonical['section_states'][$section],
            );
        }
    }

    /**
     * CHỨC NĂNG: Kiểm tra bổ sung trường đích đơn kiểu `enum_list` (đổi sang nhãn tiếng Việt)
     * và kiểu `boolean` (giữ cả giá trị `false`).
     */
    public function test_to_canonical_supports_single_enum_list_and_boolean_fields(): void
    {
        $customSchema = new class extends VisualIngredientDnaSchemaService
        {
            public function supports(?string $category): bool
            {
                return $category === 'custom_test';
            }

            public function fields(string $category): array
            {
                if ($category !== 'custom_test') {
                    return [];
                }

                return [
                    'surface_tags' => [
                        'type'         => 'enum_list',
                        'value_labels' => [
                            'matte'  => 'Bề mặt mờ',
                            'kraft'  => 'Giấy kraft',
                        ],
                        'maps_to' => 'environment.surface_tags',
                    ],
                    'has_border' => [
                        'type'    => 'boolean',
                        'maps_to' => 'environment.has_border',
                    ],
                ];
            }
        };

        $bridge = new VisualIngredientDnaBridge($customSchema);
        $canonical = $bridge->toCanonical('custom_test', [
            'fields' => [
                'surface_tags' => ['matte', 'kraft'],
                'has_border'   => false,
            ],
        ]);

        $this->assertSame(['Bề mặt mờ', 'Giấy kraft'], $canonical['environment']['surface_tags']);
        $this->assertFalse($canonical['environment']['has_border']);
        $this->assertSame(VisualStyleDnaAdapter::STATE_APPLICABLE, $canonical['section_states']['environment']);
    }

    /**
     * CHỨC NĂNG: Kiểm tra `applyTraits()` cho toàn bộ các dòng trong bảng quyền đóng góp,
     * trường hợp rỗng sau lọc, `full_design` / `null` / ngăn lạ, và ngoại lệ `excluded_motifs`.
     */
    public function test_apply_traits_respects_all_contribution_rules_and_edge_cases(): void
    {
        $bridge = $this->makeBridge();

        // 1. typography + typography: thay trọn nhóm, bỏ trường cũ chất liệu mới không có
        $this->assertSame(
            ['font_group' => 'custom_lettering'],
            $bridge->applyTraits(
                VisualIngredientCategory::Typography->value,
                'typography',
                ['font_group' => 'clean_sans', 'weight' => 'bold'],
                ['font_group' => 'custom_lettering'],
            ),
        );

        // 2. layout_frame + composition: thay trọn nhóm
        $this->assertSame(
            ['alignment' => 'centered'],
            $bridge->applyTraits(
                VisualIngredientCategory::LayoutFrame->value,
                'composition',
                ['alignment' => 'left', 'grid' => 'two_column'],
                ['alignment' => 'centered'],
            ),
        );

        // 3. layout_frame + environment: giữ nền, bỏ trường khung cũ
        $this->assertSame(
            [
                'backdrop'    => 'giấy mỹ thuật kem',
                'frame_style' => 'arched_frame',
            ],
            $bridge->applyTraits(
                VisualIngredientCategory::LayoutFrame->value,
                'environment',
                [
                    'backdrop'     => 'giấy mỹ thuật kem',
                    'frame_style'  => 'thin_box',
                    'corner_style' => 'rounded',
                    'layout_split' => 'top_bottom',
                    'frame_details' => ['viền ngoài'],
                ],
                [
                    'backdrop'    => 'nền gỗ tối',
                    'frame_style' => 'arched_frame',
                ],
            ),
        );

        // 4. background_texture + environment: giữ khung của current, thay các trường nền khác
        $this->assertSame(
            [
                'frame_style'  => 'arched_frame',
                'corner_style' => 'sharp',
                'layout_split' => 'center_focus',
                'backdrop'     => 'giấy kraft nhám',
            ],
            $bridge->applyTraits(
                VisualIngredientCategory::BackgroundTexture->value,
                'environment',
                [
                    'frame_style'  => 'arched_frame',
                    'corner_style' => 'sharp',
                    'layout_split' => 'center_focus',
                    'backdrop'     => 'nền trơn trắng',
                    'surface_note' => 'bóng nhẹ',
                ],
                [
                    'frame_style' => 'double_border',
                    'backdrop'    => 'giấy kraft nhám',
                ],
            ),
        );

        // 5. background_texture + camera: chỉ thay BACKGROUND_CAMERA_SURFACE_FIELDS, giữ trường góc chụp
        $surfaceField = VisualReferenceRole::BACKGROUND_CAMERA_SURFACE_FIELDS[1]; // surface_texture
        $this->assertSame(
            [
                'shot_type'   => 'top_down',
                $surfaceField => 'vân giấy mỹ thuật',
            ],
            $bridge->applyTraits(
                VisualIngredientCategory::BackgroundTexture->value,
                'camera',
                [
                    'shot_type'         => 'top_down',
                    'render_mode'       => 'photo',
                    'surface_texture'   => 'glossy',
                    'texture_intensity' => 'high',
                    'detail_level'      => 'ultra',
                ],
                [
                    'shot_type'   => 'macro',
                    $surfaceField => 'vân giấy mỹ thuật',
                ],
            ),
        );

        // 6. decoration_motif + illustration: chỉ thay năm trường kỹ thuật vẽ.
        $this->assertSame(
            ['line_style' => 'flat_vector', 'shading' => 'cel'],
            $bridge->applyTraits(
                VisualIngredientCategory::DecorationMotif->value,
                'illustration',
                ['line_style' => 'flat_vector', 'shading' => 'cel'],
                ['line_style' => 'hand_inked'],
            ),
        );

        // 7. decoration_motif + decoration: thay nhóm nhưng luôn giữ `excluded_motifs` của Style
        $this->assertSame(
            [
                'motifs'          => ['lá dừa nước'],
                'excluded_motifs' => ['đầu lâu', 'chữ Trung Quốc'],
            ],
            $bridge->applyTraits(
                VisualIngredientCategory::DecorationMotif->value,
                'decoration',
                [
                    'motifs'          => ['hoa sen'],
                    'density'         => 'rich',
                    'excluded_motifs' => ['đầu lâu', 'chữ Trung Quốc'],
                ],
                [
                    'motifs' => ['lá dừa nước'],
                ],
            ),
        );

        // 8. decoration_motif + decoration: cả hai đều có `excluded_motifs` -> gộp và bỏ trùng
        $this->assertSame(
            [
                'motifs'          => ['lá dừa nước'],
                'excluded_motifs' => ['đầu lâu', 'chữ Trung Quốc', 'hoa nhựa'],
            ],
            $bridge->applyTraits(
                VisualIngredientCategory::DecorationMotif->value,
                'decoration',
                [
                    'motifs'          => ['hoa sen'],
                    'excluded_motifs' => ['đầu lâu', 'chữ Trung Quốc'],
                ],
                [
                    'motifs'          => ['lá dừa nước'],
                    'excluded_motifs' => ['chữ Trung Quốc', 'hoa nhựa'],
                ],
            ),
        );

        // 9. Sau lọc không còn trường hợp lệ -> giữ nguyên current
        $currentEnv = ['backdrop' => 'giấy kem', 'frame_style' => 'oval'];
        $this->assertSame(
            $currentEnv,
            $bridge->applyTraits(
                VisualIngredientCategory::LayoutFrame->value,
                'environment',
                $currentEnv,
                ['backdrop' => 'nền xanh'],
            ),
        );

        // 10. full_design, null và ngăn lạ -> gộp thẳng như array_merge($current, $traits)
        $this->assertSame(
            ['font_group' => 'clean_sans', 'weight' => 'bold', 'letter_spacing' => 'wide'],
            $bridge->applyTraits(
                VisualIngredientCategory::FullDesign->value,
                'typography',
                ['font_group' => 'clean_sans', 'weight' => 'bold'],
                ['letter_spacing' => 'wide'],
            ),
        );
        $this->assertSame(
            ['backdrop' => 'mới', 'frame_style' => 'cũ'],
            $bridge->applyTraits(
                null,
                'environment',
                ['backdrop' => 'cũ', 'frame_style' => 'cũ'],
                ['backdrop' => 'mới'],
            ),
        );
        $this->assertSame(
            ['backdrop' => 'mới', 'frame_style' => 'cũ'],
            $bridge->applyTraits(
                'unknown_category',
                'environment',
                ['backdrop' => 'cũ', 'frame_style' => 'cũ'],
                ['backdrop' => 'mới'],
            ),
        );
    }

    /**
     * CHỨC NĂNG: Kiểm tra `companionFields()` trả đúng 4 trường khung cho (`layout_frame`, `composition`)
     * và trả mảng rỗng cho mọi cặp khác.
     */
    public function test_companion_fields_returns_environment_frame_fields_only_for_layout_frame_composition(): void
    {
        $bridge = $this->makeBridge();

        $this->assertSame(
            ['environment' => ['frame_style', 'corner_style', 'layout_split', 'frame_details']],
            $bridge->companionFields(VisualIngredientCategory::LayoutFrame->value, 'composition'),
        );

        $this->assertSame([], $bridge->companionFields(VisualIngredientCategory::LayoutFrame->value, 'environment'));
        $this->assertSame([], $bridge->companionFields(VisualIngredientCategory::Typography->value, 'typography'));
        $this->assertSame([], $bridge->companionFields(VisualIngredientCategory::BackgroundTexture->value, 'environment'));
        $this->assertSame([], $bridge->companionFields(VisualIngredientCategory::FullDesign->value, 'composition'));
        $this->assertSame([], $bridge->companionFields(null, 'composition'));
    }
}
