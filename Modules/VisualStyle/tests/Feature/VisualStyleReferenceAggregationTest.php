<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\VisualReferenceService;
use Modules\VisualStyle\Services\VisualStyleAggregationService;
use Modules\VisualStyle\Services\VisualStyleDnaDefinition;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test cho Task 1.4:
 * - Quyền riêng tư mặc định ảnh khách (`case_only`, không gửi tạo ảnh).
 * - Đổi vùng crop tăng `revision` và đánh dấu `is_stale` các phân tích cũ.
 * - Tổng hợp 8 DNA từ nhiều ảnh: đúng mẫu số theo vai trò, loại phản ví dụ,
 *   khử trùng ảnh cùng họ, tôn trọng trường đã khóa, xuất Diff và CHỈ ghi
 *   vào `draft_dna_json` (KHÔNG đè `dna_json` đang phát hành).
 * =====================================================================
 */
class VisualStyleReferenceAggregationTest extends TestCase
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

    public function test_customer_reference_defaults_to_case_only_and_crop_marks_old_analysis_stale(): void
    {
        /** @var VisualReferenceService $refService */
        $refService = app(VisualReferenceService::class);

        $ref = $refService->createReference([
            'media_asset_id' => $this->makeAsset('Customer Photo')->id,
            'source_type'    => VisualReferenceSource::Customer->value,
        ]);

        $this->assertSame(VisualReferenceUsageScope::CaseOnly->value, $ref->usage_scope);
        $this->assertFalse($ref->allow_image_gen_ref);
        $this->assertSame(1, $ref->revision);

        $oldAnalysis = VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $ref->id,
            'reference_revision'  => 1,
            'schema_version'      => '2.0',
            'raw_dna_json'        => ['typography' => ['font_group' => 'handwritten']],
            'is_stale'            => false,
        ]);

        $updated = $refService->updateCrop($ref, ['x' => 0.1, 'y' => 0.15, 'width' => 0.7, 'height' => 0.6]);

        $this->assertSame(2, $updated->revision);
        $this->assertSame(0.7, $updated->crop_rect_json['width']);
        $this->assertTrue((bool) $oldAnalysis->fresh()->is_stale);
        $this->assertNull($updated->latestAnalysis);
    }

    public function test_aggregation_respects_role_denominators_locks_family_dedup_negative_examples_and_draft_isolation(): void
    {
        /** @var VisualReferenceService $refService */
        $refService = app(VisualReferenceService::class);
        /** @var VisualStyleAggregationService $aggregator */
        $aggregator = app(VisualStyleAggregationService::class);

        $initialActiveDna = [
            'composition' => ['layout_mode' => 'centered', 'alignment' => 'center'],
            'color_mood'  => ['palette_hex' => ['#F5EBD2', '#E66414'], 'temperature' => 'warm'],
            'subject_rules' => ['preserve' => ['Giữ rõ logo'], 'forbidden' => ['Không watermark']],
        ];

        $style = VisualStyle::query()->create([
            'name'             => 'Tem Nhãn V2 Demo',
            'design_type'      => VisualDesignType::PrintLabel->value,
            'schema_version'   => '2.0',
            'dna_json'         => $initialActiveDna,
            'field_locks_json' => ['color_mood' => true],
            'status'           => VisualStyleStatus::Active->value,
            'is_enabled'       => true,
        ]);

        // Ảnh 1 (overall, family A) — nền be + cam, bố cục huy hiệu
        $ref1 = $refService->createReference([
            'media_asset_id'       => $this->makeAsset('Ref 1')->id,
            'source_type'          => VisualReferenceSource::Upload->value,
            'duplicate_family_key' => 'family-a',
        ]);
        $ref1->update(['status' => VisualReference::STATUS_READY]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $ref1->id,
            'reference_revision'  => 1,
            'raw_dna_json'        => [
                'composition' => ['layout_mode' => 'badge'],
                'color_mood'  => ['palette_hex' => ['#000000', '#111111']], // bị KHÓA nên không được đè!
                'subject_rules' => ['preserve' => ['Chữ sắc nét'], 'forbidden' => []],
            ],
        ]);
        $refService->attachToStyle($style, $ref1, ['role' => VisualReferenceRole::Overall->value]);

        // Ảnh 1b (cùng họ family-a — bản đổi màu) -> KHÔNG được tính là 2 họ độc lập!
        $ref1b = $refService->createReference([
            'media_asset_id'       => $this->makeAsset('Ref 1b recolor')->id,
            'source_type'          => VisualReferenceSource::Upload->value,
            'duplicate_family_key' => 'family-a',
        ]);
        $ref1b->update(['status' => VisualReference::STATUS_READY]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $ref1b->id,
            'reference_revision'  => 1,
            'raw_dna_json'        => [
                'composition' => ['layout_mode' => 'badge'],
            ],
        ]);
        $refService->attachToStyle($style, $ref1b, ['role' => VisualReferenceRole::Overall->value]);

        // Ảnh 2 (typography_only) — CHỈ học kiểu chữ, bỏ qua màu & bố cục
        $ref2 = $refService->createReference([
            'media_asset_id' => $this->makeAsset('Ref 2 typo')->id,
            'source_type'    => VisualReferenceSource::Upload->value,
        ]);
        $ref2->update(['status' => VisualReference::STATUS_READY]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $ref2->id,
            'reference_revision'  => 1,
            'raw_dna_json'        => [
                'composition' => ['layout_mode' => 'asymmetric'], // KHÔNG được phép lọt!
                'typography'  => ['font_group' => 'handwritten', 'letter_shape' => 'rounded'],
            ],
        ]);
        $refService->attachToStyle($style, $ref2, ['role' => VisualReferenceRole::TypographyOnly->value]);

        // Ảnh 3 (negative_example) — phản ví dụ tuyệt đối không tham gia tổng hợp tích cực
        $ref3 = $refService->createReference([
            'media_asset_id' => $this->makeAsset('Ref 3 negative')->id,
            'source_type'    => VisualReferenceSource::Upload->value,
        ]);
        $ref3->update(['status' => VisualReference::STATUS_READY]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $ref3->id,
            'reference_revision'  => 1,
            'raw_dna_json'        => [
                'illustration' => ['technique' => 'woodcut'], // KHÔNG được lọt!
            ],
        ]);
        $refService->attachToStyle($style, $ref3, ['role' => VisualReferenceRole::NegativeExample->value]);

        $res = $aggregator->aggregateToDraft($style);

        // 1. Bản đang phát hành (`dna_json`) KHÔNG hề bị ghi đè!
        $style->refresh();
        $this->assertSame($initialActiveDna, $style->dna_json);

        // 2. Bản nháp (`draft_dna_json`) giữ nguyên color_mood đã khóa, nhận layout badge từ ảnh 1 và typography từ ảnh 2
        $draft = $res['draft_dna'];
        $this->assertSame(['#F5EBD2', '#E66414'], $draft['color_mood']['palette_hex']);
        $this->assertSame('badge', $draft['composition']['layout_mode']); // KHÔNG phải 'asymmetric' từ ref2
        $this->assertSame('handwritten', $draft['typography']['font_group']);
        $this->assertSame([], $draft['illustration']); // phản ví dụ ref3 bị loại bỏ hoàn toàn!

        // 3. `subject_rules` vẫn độc lập và bổ sung gợi ý không mất rule cũ
        $this->assertContains('Giữ rõ logo', $draft['subject_rules']['preserve']);
        $this->assertContains('Chữ sắc nét', $draft['subject_rules']['preserve']);

        // 4. Meta & mẫu số chính xác: family-a gộp 2 ảnh thành 1 họ -> tổng 2 họ độc lập (family-a, ref2)
        $this->assertSame(2, $res['meta']['distinct_family_count']);
        $this->assertSame([$ref3->id], $res['meta']['negative_reference_ids']);
        $this->assertSame(1, $res['meta']['section_stats']['composition']['eligible_reference_count']);

        // 5. Bảng diff đánh dấu đúng `locked` cho color_mood.palette_hex và `changed` cho typography.font_group
        $diffByPath = collect($res['diff'])->keyBy('path');
        $this->assertTrue((bool) $diffByPath['color_mood.palette_hex']['locked']);
        $this->assertFalse((bool) $diffByPath['color_mood.palette_hex']['changed']);
        $this->assertTrue((bool) $diffByPath['typography.font_group']['changed']);
        $this->assertSame([$ref2->id], $diffByPath['typography.font_group']['supporting_reference_ids']);
    }

    public function test_schema_v2_and_normalize_v2_separate_content_exclusions(): void
    {
        $schema = VisualStyleDnaDefinition::schemaV2();
        $this->assertArrayHasKey('typography', $schema['properties']);
        $this->assertArrayHasKey('illustration', $schema['properties']);
        $this->assertArrayHasKey('decoration', $schema['properties']);
        $this->assertArrayHasKey('content_exclusions', $schema['properties']);
        $this->assertArrayHasKey('section_states', $schema['properties']);

        $normalized = VisualStyleDnaDefinition::normalizeDnaV2([
            'typography'         => ['font_group' => 'handwritten', 'weight' => 'invalid_weight'],
            'content_exclusions' => ['brand_names' => ['QUÁN DÂU MẪU'], 'contact_info' => ['0900111222']],
            'subject_rules'      => ['preserve' => ['Giữ rõ logo'], 'forbidden' => ['Không watermark']],
        ], VisualDesignType::PrintLabel->value);

        $this->assertSame('handwritten', $normalized['typography']['font_group']);
        $this->assertArrayNotHasKey('weight', $normalized['typography']);
        $this->assertSame(['QUÁN DÂU MẪU'], $normalized['content_exclusions']['brand_names']);
        $this->assertSame(['Giữ rõ logo'], $normalized['subject_rules']['preserve']);
    }
}
