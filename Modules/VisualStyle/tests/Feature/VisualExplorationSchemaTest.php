<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualExplorationAngle;
use Modules\VisualStyle\Enums\VisualExplorationPackStatus;
use Modules\VisualStyle\Enums\VisualExplorationStrategy;
use Modules\VisualStyle\Enums\VisualExplorationVariantStatus;
use Modules\VisualStyle\Enums\VisualStyleMixStatus;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualCustomerTasteProfile;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualExplorationVariant;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleMix;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test Task 2.1 — Kiểm tra schema, ràng buộc,
 * quan hệ, ép kiểu và helper cho 3 bảng Exploration Pack & Taste Profile
 * cùng 4 Enum của Giai đoạn 2.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_pack_defaults_and_enum_casts_after_refresh(): kiểm tra giá trị mặc định và enum của pack.
 * - test_variants_ordered_by_sort_order_json_casts_and_unique_slot_constraint(): kiểm tra sắp xếp, JSON và unique (pack_id, slot_code).
 * - test_cascade_delete_pack_and_null_on_delete_mix(): kiểm tra cascade khi xóa pack và nullOnDelete khi xóa mix.
 * - test_customer_taste_profile_unique_customer_id_and_json_casts(): kiểm tra unique customer_id và ép kiểu JSON hồ sơ gu.
 * - test_make_branch_case_id_format_and_utf8_truncation(): kiểm tra chuẩn hóa và cắt chuỗi UTF-8 ≤ 120 ký tự.
 * - test_strategy_resolve_variant_count_covers_all_branches(): kiểm tra đủ nhánh resolveVariantCount.
 * - test_configured_max_variants_caps_every_strategy(): `max_variants` chặn mọi chiến lược, cấu hình sai không vượt 1..7.
 * =====================================================================
 */
class VisualExplorationSchemaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Kiểm tra tạo pack tối thiểu có đúng giá trị mặc định và kiểu Enum sau refresh().
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi DB SQLite test.
     */
    public function test_pack_defaults_and_enum_casts_after_refresh(): void
    {
        $pack = VisualExplorationPack::query()->create([
            'case_id'     => 'CASE-2026-001',
            'design_type' => VisualDesignType::PrintLabel->value,
            'brief_text'  => 'Tem nhãn cà phê rang xay phong cách mộc ấm áp.',
        ]);

        $pack->refresh();

        $this->assertSame(VisualExplorationStrategy::Balanced4, $pack->strategy);
        $this->assertInstanceOf(VisualExplorationStrategy::class, $pack->strategy);
        $this->assertSame(4, $pack->variant_count);
        $this->assertSame('1:1', $pack->aspect_ratio);
        $this->assertSame(VisualExplorationPackStatus::Planned, $pack->status);
        $this->assertInstanceOf(VisualExplorationPackStatus::class, $pack->status);
        $this->assertSame(0, $pack->generation_attempts);
    }

    /**
     * CHỨC NĂNG: Kiểm tra quan hệ `variants` trả đúng thứ tự `sort_order`,
     * ép kiểu JSON chính xác và ném `QueryException` khi trùng `(pack_id, slot_code)`.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi DB SQLite test.
     */
    public function test_variants_ordered_by_sort_order_json_casts_and_unique_slot_constraint(): void
    {
        $pack = VisualExplorationPack::query()->create([
            'case_id'     => 'CASE-2026-002',
            'design_type' => VisualDesignType::PrintLabel->value,
            'brief_text'  => 'Nhãn trà sữa dâu tươi dễ thương.',
        ]);

        $dnaSources = [
            'typography' => 'ref:22',
            'decoration' => 'ref:18',
        ];

        VisualExplorationVariant::query()->create([
            'pack_id'          => $pack->id,
            'slot_code'        => 'C',
            'branch_case_id'   => VisualExplorationVariant::makeBranchCaseId($pack->case_id, $pack->id, 'C'),
            'label'            => 'Phương án C — Đổi phong cách nền',
            'angle_key'        => VisualExplorationAngle::AltStylePalette,
            'dna_sources_json' => ['background' => 'ref:31'],
            'sort_order'       => 3,
        ]);

        VisualExplorationVariant::query()->create([
            'pack_id'          => $pack->id,
            'slot_code'        => 'A',
            'branch_case_id'   => VisualExplorationVariant::makeBranchCaseId($pack->case_id, $pack->id, 'A'),
            'label'            => 'Phương án A — Đúng sát yêu cầu nhất',
            'angle_key'        => VisualExplorationAngle::BestFit,
            'dna_sources_json' => $dnaSources,
            'sort_order'       => 1,
        ]);

        VisualExplorationVariant::query()->create([
            'pack_id'        => $pack->id,
            'slot_code'      => 'B',
            'branch_case_id' => VisualExplorationVariant::makeBranchCaseId($pack->case_id, $pack->id, 'B'),
            'label'          => 'Phương án B — Đổi kiểu chữ & khung',
            'angle_key'      => VisualExplorationAngle::AltTypography,
            'sort_order'     => 2,
        ]);

        $variants = $pack->variants()->get();

        $this->assertSame(['A', 'B', 'C'], $variants->pluck('slot_code')->all());
        $this->assertSame($dnaSources, $variants[0]->dna_sources_json);
        $this->assertSame(VisualExplorationAngle::BestFit, $variants[0]->angle_key);
        $this->assertSame(VisualExplorationVariantStatus::Planned, $variants[0]->status);

        $this->expectException(QueryException::class);

        VisualExplorationVariant::query()->create([
            'pack_id'        => $pack->id,
            'slot_code'      => 'A',
            'branch_case_id' => VisualExplorationVariant::makeBranchCaseId($pack->case_id, $pack->id, 'A'),
            'label'          => 'Trùng slot A',
            'angle_key'      => VisualExplorationAngle::CustomHybrid,
            'sort_order'     => 4,
        ]);
    }

    /**
     * CHỨC NĂNG: Kiểm tra xóa pack thì xóa dây chuyền variants; xóa mix thì
     * variant vẫn còn và `visual_style_mix_id` được đặt về null.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi/xóa DB SQLite test.
     */
    public function test_cascade_delete_pack_and_null_on_delete_mix(): void
    {
        $style = VisualStyle::query()->create([
            'name'                  => 'Phong cách Tối giản Ấm',
            'schema_version'        => '2.0',
            'design_type'           => VisualDesignType::PrintLabel->value,
            'status'                => VisualStyleStatus::Active->value,
            'is_enabled'            => true,
            'active_version_number' => 1,
            'dna_json'              => ['color_mood' => ['temperature' => 'warm']],
        ]);

        $pack = VisualExplorationPack::query()->create([
            'case_id'     => 'CASE-2026-003',
            'design_type' => VisualDesignType::PrintLabel->value,
            'brief_text'  => 'Nhãn mật ong rừng nguyên chất.',
        ]);

        $branchCaseId = VisualExplorationVariant::makeBranchCaseId($pack->case_id, $pack->id, 'A');

        $mix = VisualStyleMix::query()->create([
            'case_id'       => $branchCaseId,
            'brief_version' => 1,
            'style_id'      => $style->id,
            'style_version' => 1,
            'design_type'   => VisualDesignType::PrintLabel->value,
            'status'        => VisualStyleMixStatus::Draft->value,
        ]);

        $variant = VisualExplorationVariant::query()->create([
            'pack_id'             => $pack->id,
            'slot_code'           => 'A',
            'branch_case_id'      => $branchCaseId,
            'label'               => 'Phương án A',
            'angle_key'           => VisualExplorationAngle::BestFit,
            'visual_style_mix_id' => $mix->id,
            'style_id'            => $style->id,
            'sort_order'          => 1,
        ]);

        $mix->delete();
        $variant->refresh();

        $this->assertNotNull(VisualExplorationVariant::query()->find($variant->id));
        $this->assertNull($variant->visual_style_mix_id);

        $pack->delete();

        $this->assertNull(VisualExplorationVariant::query()->find($variant->id));
    }

    /**
     * CHỨC NĂNG: Kiểm tra `customer_id` trong hồ sơ gu là duy nhất và các cột
     * JSON gu đọc ra đúng cấu trúc mảng.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi DB SQLite test.
     */
    public function test_customer_taste_profile_unique_customer_id_and_json_casts(): void
    {
        $preferredDesignTypes = ['print_label' => 3, 'packaging' => 1];
        $preferredStyles = [
            [
                'style_id'         => 10,
                'design_type'      => 'print_label',
                'score'            => 0.92,
                'selected_count'   => 3,
                'last_selected_at' => '2026-12-30T10:00:00+07:00',
            ],
        ];
        $preferredIngredients = [
            'typography' => [
                [
                    'reference_id'     => 22,
                    'design_type'      => 'print_label',
                    'score'            => 0.88,
                    'selected_count'   => 2,
                    'last_selected_at' => '2026-12-30T10:00:00+07:00',
                ],
            ],
        ];
        $preferredPalette = ['print_label' => ['#C81E1E', '#F59E0B']];
        $dislikedTraits = ['neon_colors', 'comic_font'];

        $profile = VisualCustomerTasteProfile::query()->create([
            'customer_id'                   => 9001,
            'preferred_design_types_json'   => $preferredDesignTypes,
            'preferred_style_ids_json'      => $preferredStyles,
            'preferred_ingredient_ids_json' => $preferredIngredients,
            'preferred_palette_hex_json'    => $preferredPalette,
            'disliked_traits_json'          => $dislikedTraits,
            'taste_summary'                 => 'Tem nhãn: chuộng phong cách tối giản ấm, chữ serif.',
            'selection_count'               => 4,
        ]);

        $profile->refresh();

        $this->assertSame(9001, $profile->customer_id);
        $this->assertSame($preferredDesignTypes, $profile->preferred_design_types_json);
        $this->assertSame($preferredStyles, $profile->preferred_style_ids_json);
        $this->assertSame($preferredIngredients, $profile->preferred_ingredient_ids_json);
        $this->assertSame($preferredPalette, $profile->preferred_palette_hex_json);
        $this->assertSame($dislikedTraits, $profile->disliked_traits_json);
        $this->assertSame(4, $profile->selection_count);

        $this->expectException(QueryException::class);

        VisualCustomerTasteProfile::query()->create([
            'customer_id' => 9001,
        ]);
    }

    /**
     * CHỨC NĂNG: Kiểm tra `makeBranchCaseId` định dạng chuẩn và cắt `caseId`
     * 120 ký tự tiếng Việt có dấu còn đúng 120 ký tự, giữ nguyên đuôi và tách biệt theo slot.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: không.
     */
    public function test_make_branch_case_id_format_and_utf8_truncation(): void
    {
        $this->assertSame(
            'CASE-101:pack-12:slot-A',
            VisualExplorationVariant::makeBranchCaseId('CASE-101', 12, 'a')
        );

        $vietnameseCaseId = str_repeat('ĐơnHàngInẤn-MẫuSố01-', 6);
        $this->assertSame(120, mb_strlen($vietnameseCaseId, 'UTF-8'));

        $branchA = VisualExplorationVariant::makeBranchCaseId($vietnameseCaseId, 12, 'a');
        $branchB = VisualExplorationVariant::makeBranchCaseId($vietnameseCaseId, 12, 'b');

        $this->assertSame(VisualExplorationVariant::BRANCH_CASE_ID_MAX_LENGTH, mb_strlen($branchA, 'UTF-8'));
        $this->assertSame(VisualExplorationVariant::BRANCH_CASE_ID_MAX_LENGTH, mb_strlen($branchB, 'UTF-8'));
        $this->assertStringEndsWith(':pack-12:slot-A', $branchA);
        $this->assertStringEndsWith(':pack-12:slot-B', $branchB);
        $this->assertNotSame($branchA, $branchB);
    }

    /**
     * CHỨC NĂNG: Kiểm tra `VisualExplorationStrategy::resolveVariantCount()` cho
     * đầy đủ các chiến lược cố định và nhánh Custom (null, 1, 5, 99).
     * INPUT : không. OUTPUT: void. SIDE EFFECT: không.
     */
    public function test_strategy_resolve_variant_count_covers_all_branches(): void
    {
        $this->assertSame(3, VisualExplorationStrategy::Quick3->resolveVariantCount());
        $this->assertSame(3, VisualExplorationStrategy::Quick3->resolveVariantCount(7));

        $this->assertSame(4, VisualExplorationStrategy::Balanced4->resolveVariantCount());
        $this->assertSame(4, VisualExplorationStrategy::Balanced4->resolveVariantCount(6));

        $this->assertSame(6, VisualExplorationStrategy::Wide6->resolveVariantCount());
        $this->assertSame(6, VisualExplorationStrategy::Wide6->resolveVariantCount(3));

        $this->assertSame(4, VisualExplorationStrategy::Custom->resolveVariantCount(null));
        $this->assertSame(3, VisualExplorationStrategy::Custom->resolveVariantCount(1));
        $this->assertSame(5, VisualExplorationStrategy::Custom->resolveVariantCount(5));
        $this->assertSame(7, VisualExplorationStrategy::Custom->resolveVariantCount(99));
    }

    /**
     * CHỨC NĂNG: Hạ `max_variants` thì mọi chiến lược đều bị cắt theo; cấu hình sai vẫn nằm trong 1..7.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: đổi config trong test.
     */
    public function test_configured_max_variants_caps_every_strategy(): void
    {
        config()->set('visualstyle.exploration.max_variants', 3);
        $this->assertSame(3, VisualExplorationStrategy::Wide6->resolveVariantCount());
        $this->assertSame(3, VisualExplorationStrategy::Balanced4->resolveVariantCount());
        $this->assertSame(3, VisualExplorationStrategy::Custom->resolveVariantCount(6));
        $this->assertSame(3, VisualExplorationStrategy::Custom->resolveVariantCount());

        // Tối thiểu không được lớn hơn tối đa.
        config()->set('visualstyle.exploration.max_variants', 2);
        $this->assertSame(2, VisualExplorationStrategy::minVariants());

        config()->set('visualstyle.exploration.max_variants', 50);
        $this->assertSame(7, VisualExplorationStrategy::maxVariants());
        config()->set('visualstyle.exploration.max_variants', 0);
        $this->assertSame(1, VisualExplorationStrategy::maxVariants());

        config()->set('visualstyle.exploration.max_variants', 7);
        config()->set('visualstyle.exploration.default_variants', 5);
        $this->assertSame(5, VisualExplorationStrategy::Custom->resolveVariantCount());
    }
}
