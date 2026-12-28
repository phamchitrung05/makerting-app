<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Enums\VisualStyleVersionStatus;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleReference;
use Modules\VisualStyle\Models\VisualStyleVersion;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test nền tảng Visual Style V2 (Task 1.1):
 * - Schema 4 bảng mới + 4 cột mở rộng trên `visual_styles`.
 * - Chạy lệnh `visual-style:backfill-v2` 2 lần không tạo bản ghi trùng.
 * - Bảo toàn nguyên vẹn ID, `schema_version`, 5 nhóm DNA & `subject_rules`.
 * - Kiểm tra quan hệ Eloquent giữa Style ↔ Reference ↔ Analysis ↔ Version.
 * =====================================================================
 */
class VisualStyleV2FoundationTest extends TestCase
{
    use RefreshDatabase;

    private function makeAsset(string $title = 'Legacy Ref'): MediaAsset
    {
        return MediaAsset::query()->create([
            'kind'            => MediaAsset::KIND_IMAGE,
            'visibility'      => MediaAsset::VISIBILITY_PUBLIC,
            'folder'          => 'visual-styles',
            'title'           => $title,
            'checksum_sha256' => hash('sha256', uniqid($title, true)),
        ]);
    }

    public function test_v2_schema_columns_and_tables_exist(): void
    {
        foreach (['design_type', 'active_version_number', 'draft_dna_json', 'field_locks_json'] as $col) {
            $this->assertTrue(Schema::hasColumn('visual_styles', $col), "Missing column visual_styles.{$col}");
        }

        foreach (['visual_references', 'visual_style_references', 'visual_reference_analyses', 'visual_style_versions'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing table {$table}");
        }
    }

    public function test_backfill_command_is_idempotent_and_preserves_legacy_v1_data(): void
    {
        $asset = $this->makeAsset('Photo Studio Ref');
        $legacyDna = [
            'composition' => ['framing_rule' => 'centered', 'negative_space' => 'generous'],
            'camera'      => ['lens_type' => '85mm', 'shot_medium' => 'photograph'],
            'lighting'    => ['tone' => 'studio_clean'],
            'environment' => ['setting' => 'studio'],
            'color_mood'  => ['palette_hex' => ['#FFFFFF', '#111111', '#D97706']],
            'subject_rules' => [
                'preserve'  => ['Giữ rõ logo', 'Giữ dáng sản phẩm'],
                'forbidden' => ['Không watermark'],
            ],
        ];

        $styleWithRef = VisualStyle::query()->create([
            'name'               => 'Style Ảnh Chụp Cũ',
            'reference_media_id' => $asset->id,
            'dna_json'           => $legacyDna,
            'schema_version'     => '1.0',
            'negative_prompt'    => 'blurry, watermark',
            'status'             => VisualStyleStatus::Active->value,
            'version'            => 1,
            'is_enabled'         => true,
        ]);

        $styleWithoutRef = VisualStyle::query()->create([
            'name'           => 'Style Nháp Không Ảnh',
            'dna_json'       => null,
            'schema_version' => '1.0',
            'status'         => VisualStyleStatus::Draft->value,
            'version'        => 1,
            'is_enabled'     => true,
        ]);

        // Chạy backfill lần 1
        $this->artisan('visual-style:backfill-v2')->assertExitCode(0);

        $this->assertSame(1, VisualReference::query()->count());
        $this->assertSame(1, VisualStyleReference::query()->count());
        $this->assertSame(2, VisualStyleVersion::query()->count());

        // Chạy backfill lần 2 — phải tuyệt đối không tạo bản ghi trùng
        $this->artisan('visual-style:backfill-v2')->assertExitCode(0);

        $this->assertSame(1, VisualReference::query()->count());
        $this->assertSame(1, VisualStyleReference::query()->count());
        $this->assertSame(2, VisualStyleVersion::query()->count());

        // Kiểm tra dữ liệu cũ được bảo toàn 100%
        $styleWithRef->refresh();
        $this->assertSame(VisualDesignType::ProductPhoto->value, $styleWithRef->design_type);
        $this->assertSame('1.0', $styleWithRef->schema_version);
        $this->assertSame($asset->id, $styleWithRef->reference_media_id);
        $this->assertSame($legacyDna, $styleWithRef->dna_json);

        $ver1 = $styleWithRef->versions()->first();
        $this->assertNotNull($ver1);
        $this->assertSame(1, $ver1->version_number);
        $this->assertSame('1.0', $ver1->schema_version);
        $this->assertSame(VisualStyleVersionStatus::Published->value, $ver1->status);
        $this->assertSame($legacyDna['subject_rules'], $ver1->subject_rules_json);
        $this->assertSame([$styleWithRef->references->first()->id], $ver1->source_reference_ids_json);

        $draftVer = $styleWithoutRef->versions()->first();
        $this->assertNotNull($draftVer);
        $this->assertSame(VisualStyleVersionStatus::Draft->value, $draftVer->status);
        $this->assertSame([], $draftVer->source_reference_ids_json);
    }

    public function test_multi_reference_and_analysis_relationships_work(): void
    {
        $style = VisualStyle::query()->create([
            'name'        => 'Tem Nhãn Màu Nước',
            'design_type' => VisualDesignType::PrintLabel->value,
            'status'      => VisualStyleStatus::Draft->value,
        ]);

        $refTypo = VisualReference::query()->create([
            'media_asset_id' => $this->makeAsset('Font Sample')->id,
            'source_type'    => VisualReferenceSource::Upload->value,
            'crop_rect_json' => ['x' => 0.1, 'y' => 0.2, 'width' => 0.6, 'height' => 0.3],
            'revision'       => 2,
        ]);

        $analysis = VisualReferenceAnalysis::query()->create([
            'visual_reference_id'     => $refTypo->id,
            'reference_revision'      => 2,
            'schema_version'          => '2.0',
            'raw_dna_json'            => ['typography' => ['brand' => ['letter_shape' => 'round']]],
            'section_states_json'     => ['typography' => 'applicable', 'camera' => 'not_applicable'],
            'content_exclusions_json' => ['brand_name' => 'CÀ PHÊ MẪU', 'phone' => '0900000000'],
            'confidence'              => 0.91,
        ]);

        VisualStyleReference::query()->create([
            'visual_style_id'     => $style->id,
            'visual_reference_id' => $refTypo->id,
            'role'                => VisualReferenceRole::TypographyOnly->value,
            'allowed_traits_json' => VisualReferenceRole::TypographyOnly->defaultAllowedTraits(),
        ]);

        $this->assertCount(1, $style->references);
        $this->assertSame(VisualReferenceRole::TypographyOnly->value, $style->references->first()->pivot->role);
        $this->assertSame($analysis->id, $refTypo->latestAnalysis?->id);
        $this->assertSame('CÀ PHÊ MẪU', $refTypo->latestAnalysis?->content_exclusions_json['brand_name']);
    }
}
