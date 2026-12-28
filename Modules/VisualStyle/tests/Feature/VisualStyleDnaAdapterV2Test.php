<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Models\User;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;
use Modules\VisualStyle\Services\VisualStyleDnaDefinition;
use Modules\VisualStyle\Services\VisualStyleSnapshotService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test cho Task 1.2 — Adapter `5 → 8 DNA`,
 * 6 Preset loại thiết kế, `subject_rules` độc lập và kiểm tra xung đột
 * họa tiết (`required_motifs` ∩ `excluded_motifs`).
 * =====================================================================
 */
class VisualStyleDnaAdapterV2Test extends TestCase
{
    use RefreshDatabase;

    private function viewerToken(): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::firstOrCreate(['name' => 'visual.style.view', 'guard_name' => 'admin']);

        $user = User::query()->create([
            'name'     => 'DNA V2 Viewer',
            'email'    => 'dna-v2-viewer-' . uniqid('', true) . '@example.test',
            'password' => Hash::make('secret123'),
        ]);
        $user->givePermissionTo('visual.style.view');

        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    public function test_legacy_v1_payload_preserves_all_five_groups_tab6_subject_rules_and_marks_new_sections_unset(): void
    {
        $legacyV1 = [
            'composition' => ['camera_angle' => 'eye_level', 'framing_rule' => 'centered', 'depth_of_field' => 'shallow_dof'],
            'camera'      => ['lens_type' => '85mm', 'shot_medium' => 'photograph', 'perspective' => 'medium'],
            'lighting'    => ['tone' => 'studio_clean', 'key_light' => 'softbox'],
            'environment' => ['setting' => 'studio', 'backdrop' => 'Nền xám mịn', 'atmosphere' => 'clean'],
            'color_mood'  => ['palette_hex' => ['#FFFFFF', '#1E293B', '#D97706'], 'temperature' => 'neutral'],
            'subject_rules' => [
                'preserve'  => ['Giữ rõ logo', 'Giữ dáng sản phẩm'],
                'forbidden' => ['Không watermark'],
            ],
            'legacy_custom_note' => 'Không được làm mất trường lạ',
        ];

        $v2 = VisualStyleDnaAdapter::toCanonicalV2($legacyV1, '1.0', VisualDesignType::ProductPhoto->value);

        $this->assertSame('2.0', $v2['schema_version']);
        $this->assertSame('1.0', $v2['source_schema_version']);

        // Tab 6 `subject_rules` phải giữ nguyên y hệt bản gốc, tuyệt đối không bị hiểu nhầm thành typography
        $this->assertSame($legacyV1['subject_rules'], $v2['subject_rules']);
        $this->assertSame([], $v2['typography']);
        $this->assertSame(VisualStyleDnaAdapter::STATE_UNSET, $v2['section_states']['typography']);
        $this->assertSame(VisualStyleDnaAdapter::STATE_UNSET, $v2['section_states']['illustration']);
        $this->assertSame(VisualStyleDnaAdapter::STATE_UNSET, $v2['section_states']['decoration']);

        // 5 nhóm cũ và khóa lạ đều còn nguyên
        $this->assertSame(VisualStyleDnaAdapter::STATE_APPLICABLE, $v2['section_states']['composition']);
        $this->assertSame('85mm', $v2['camera']['lens_type']);
        $this->assertSame('Không được làm mất trường lạ', $v2['extra_fields']['legacy_custom_note']);
    }

    public function test_switching_preset_hides_camera_for_flat_2d_without_deleting_saved_data(): void
    {
        $raw = [
            'composition' => ['camera_angle' => 'high_angle', 'depth_of_field' => 'shallow_dof', 'layout_mode' => 'badge'],
            'camera'      => ['lens_type' => '50mm', 'photography_style' => 'commercial_product', 'render_mode' => 'flat_2d'],
            'lighting'    => ['lighting_mode' => 'flat', 'key_light' => 'softbox', 'direction' => 'front'],
            'typography'  => ['font_group' => 'handwritten', 'letter_shape' => 'rounded'],
        ];

        $canonical = VisualStyleDnaAdapter::toCanonicalV2($raw, '2.0', VisualDesignType::ProductPhoto->value);

        // Khi xem dưới preset Tem nhãn 2D -> ẩn các trường camera/ống kính và ánh sáng nguồn
        $labelView = VisualStyleDnaAdapter::forDesignType($canonical, VisualDesignType::PrintLabel->value);
        $this->assertArrayNotHasKey('lens_type', $labelView['camera']);
        $this->assertArrayNotHasKey('photography_style', $labelView['camera']);
        $this->assertArrayNotHasKey('depth_of_field', $labelView['composition']);
        $this->assertArrayNotHasKey('camera_angle', $labelView['composition']);
        $this->assertArrayNotHasKey('key_light', $labelView['lighting']);
        $this->assertSame('badge', $labelView['composition']['layout_mode']);
        $this->assertSame('handwritten', $labelView['typography']['font_group']);

        // Đổi ngược về Ảnh sản phẩm -> dữ liệu gốc vẫn còn nguyên 100%
        $photoView = VisualStyleDnaAdapter::forDesignType($canonical, VisualDesignType::ProductPhoto->value);
        $this->assertSame('50mm', $photoView['camera']['lens_type']);
        $this->assertSame('shallow_dof', $photoView['composition']['depth_of_field']);

        // Kiểm chứng VisualStyleSnapshotService tự lọc theo design_type
        $labelStyle = VisualStyle::query()->create([
            'name'           => 'Tem Trà Sữa 2D',
            'design_type'    => VisualDesignType::PrintLabel->value,
            'schema_version' => '2.0',
            'dna_json'       => $raw,
            'status'         => VisualStyleStatus::Active->value,
            'is_enabled'     => true,
        ]);
        $snapshot = app(VisualStyleSnapshotService::class)->snapshot($labelStyle);
        $this->assertSame(VisualDesignType::PrintLabel->value, $snapshot->designType);
        $this->assertArrayNotHasKey('lens_type', $snapshot->dnaGroup('camera'));
        $this->assertSame('handwritten', $snapshot->dnaGroup('typography')['font_group']);
        // DB gốc vẫn bảo toàn lens_type = 50mm
        $this->assertSame('50mm', $labelStyle->fresh()->dna_json['camera']['lens_type']);
    }

    public function test_validate_dna_v2_detects_decoration_conflicts_and_accepts_typography_only_core_dna(): void
    {
        $conflictErrors = VisualStyleDnaDefinition::validateDnaV2([
            'decoration' => [
                'required_motifs' => ['Trái tim', 'hoa mai'],
                'excluded_motifs' => ['trái tim', 'giọt nước'],
            ],
        ]);
        $this->assertNotEmpty($conflictErrors);
        $this->assertStringContainsString('trái tim', $conflictErrors[0]);

        $this->assertTrue(VisualStyleDnaDefinition::hasCoreDna([
            'typography' => ['font_group' => 'rounded_sans'],
        ]));

        $this->assertSame([], VisualStyleDnaDefinition::validateDnaV2(VisualStyleDnaDefinition::emptyDnaV2('logo')));
    }

    public function test_options_api_exposes_8_dna_v2_presets_and_keeps_v1_keys_intact(): void
    {
        $res = $this->withHeaders($this->viewerToken())
            ->getJson('/api/v1/admin/visual-style/styles/options')
            ->assertOk()
            ->assertJsonPath('data.v2_schema_version', '2.0')
            ->assertJsonPath('data.dna_sections', ['composition', 'camera', 'lighting', 'environment', 'color_mood'])
            ->assertJsonPath('data.dna_sections_v2', [
                'composition', 'camera', 'lighting', 'environment', 'color_mood', 'typography', 'illustration', 'decoration',
            ]);

        $data = $res->json('data');
        $this->assertCount(6, $data['design_type_presets']);
        $this->assertArrayHasKey('print_label', $data['design_type_presets']);
        $this->assertArrayHasKey('typography', $data['dna_fields_v2']);
        $this->assertArrayHasKey('illustration', $data['dna_fields_v2']);
        $this->assertArrayHasKey('decoration', $data['dna_fields_v2']);
        $this->assertArrayHasKey('logo', $data['subject_rule_roles']);
        $this->assertSame('unset', $data['empty_dna_v2']['section_states']['typography']);
    }
}
