<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleReference;
use Modules\VisualStyle\Models\VisualStyleVersion;
use Modules\VisualStyle\Services\Benchmark\VisualStylePilotDatasetService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 3.1 — Bộ kho mẫu chuẩn 6 nhóm × 5 ảnh
 * (30 mẫu) và 30 brief kiểm thử độc lập (`10 text`, `10 image`, `10 hybrid`).
 * =====================================================================
 */
class VisualStylePilotDatasetTest extends TestCase
{
    use RefreshDatabase;

    public function test_pilot_dataset_is_structurally_valid_and_strictly_isolated(): void
    {
        /** @var VisualStylePilotDatasetService $service */
        $service = app(VisualStylePilotDatasetService::class);
        $report = $service->validateDataset();

        $this->assertTrue($report['valid'], 'Dataset lỗi: ' . implode(' | ', $report['errors']));
        $this->assertSame(6, $report['summary']['styles_count']);
        $this->assertSame(30, $report['summary']['references_count']);
        $this->assertSame(30, $report['summary']['briefs_count']);
        $this->assertSame(['text' => 10, 'image' => 10, 'hybrid' => 10], $report['summary']['mode_counts']);
        $this->assertGreaterThanOrEqual(4, $report['summary']['category_counts']['same_subject_diff_style'] ?? 0);
        $this->assertGreaterThanOrEqual(4, $report['summary']['category_counts']['diff_subject_same_style'] ?? 0);
        $this->assertGreaterThanOrEqual(2, $report['summary']['category_counts']['no_match'] ?? 0);
        $this->assertGreaterThanOrEqual(2, $report['summary']['category_counts']['needs_clarification'] ?? 0);
    }

    public function test_seed_corpus_creates_6_styles_30_references_and_is_idempotent(): void
    {
        /** @var VisualStylePilotDatasetService $service */
        $service = app(VisualStylePilotDatasetService::class);

        $first = $service->seedCorpus(syncEmbeddings: false);
        $this->assertCount(6, $first['styles']);
        $this->assertSame(30, $first['references_count']);

        $this->assertSame(6, VisualStyle::query()->count());
        $this->assertSame(30, VisualReference::query()->count());
        $this->assertSame(30, VisualStyleReference::query()->count());
        $this->assertSame(30, VisualReferenceAnalysis::query()->count());
        $this->assertSame(6, VisualStyleVersion::query()->count());

        $watercolor = VisualStyle::query()
            ->whereHas('slug', static fn ($q) => $q->where('slug', 'watercolor-food'))
            ->with(['slug', 'categories', 'tags', 'references.latestAnalysis'])
            ->firstOrFail();
        $this->assertSame('watercolor-food', $watercolor->slug_text);
        $this->assertSame('2.0', $watercolor->schema_version);
        $this->assertSame('print_label', $watercolor->design_type);
        $this->assertSame(1, $watercolor->active_version_number);
        $this->assertCount(5, $watercolor->references);
        $this->assertGreaterThanOrEqual(4, $watercolor->tags->count());

        $firstRef = $watercolor->references->first();
        $this->assertNotEmpty($firstRef->latestAnalysis?->metrics_json['palette_lab'] ?? []);
        $this->assertNotEmpty($firstRef->latestAnalysis?->content_exclusions_json['brand_names'] ?? []);

        // Chạy lần 2 phải idempotent tuyệt đối (không tăng bản ghi trùng).
        $second = $service->seedCorpus(syncEmbeddings: false);
        $this->assertCount(6, $second['styles']);
        $this->assertSame(6, VisualStyle::query()->count());
        $this->assertSame(30, VisualReference::query()->count());
        $this->assertSame(30, VisualStyleReference::query()->count());
        $this->assertSame(30, VisualReferenceAnalysis::query()->count());
        $this->assertSame(6, VisualStyleVersion::query()->count());
    }

    public function test_materialize_brief_reference_keeps_customer_privacy_and_isolation(): void
    {
        /** @var VisualStylePilotDatasetService $service */
        $service = app(VisualStylePilotDatasetService::class);
        $service->seedCorpus(syncEmbeddings: false);

        $briefs = $service->loadBriefs()['briefs'] ?? [];
        $chutBrief = collect($briefs)->firstWhere('id', 'B21');
        $this->assertIsArray($chutBrief);

        $qRef = $service->materializeBriefReference($chutBrief);
        $this->assertNotNull($qRef);
        $this->assertSame(VisualReferenceSource::Customer->value, $qRef->source_type);
        $this->assertSame(VisualReferenceUsageScope::CaseOnly->value, $qRef->usage_scope);
        $this->assertFalse($qRef->allow_image_gen_ref);
        $this->assertSame(0, $qRef->styles()->count());
        $this->assertContains('DÂU TÂY TƯƠI', $qRef->latestAnalysis?->content_exclusions_json['brand_names'] ?? []);
        $this->assertNotEmpty($qRef->latestAnalysis?->metrics_json['palette_lab'] ?? []);
    }
}
