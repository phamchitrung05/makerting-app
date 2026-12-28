<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Modules\VisualStyle\Services\Benchmark\VisualStyleBenchmarkService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 3.2 — Chạy Đánh giá so sánh A / B / C
 * trên kho 30 mẫu chuẩn & 30 brief độc lập, xác minh KPI Pilot:
 * - Mode C đạt Top-3 ≥ 80% và vượt trội hơn Mode A (5 DNA cũ).
 * - Từ chối đúng `no_match` & phát hiện đúng `needs_clarification`.
 * - 0 vi phạm ràng buộc cứng (không rò rỉ thương hiệu/SĐT mẫu, đúng khổ mm,
 *   cắt camera 2D, bảo toàn dấu tiếng Việt & bật cảnh báo OCR, tôn trọng case_only).
 * =====================================================================
 */
class VisualStyleBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    public function test_abc_benchmark_meets_pilot_kpi_and_zero_constraint_violations(): void
    {
        /** @var VisualStyleBenchmarkService $benchmark */
        $benchmark = app(VisualStyleBenchmarkService::class);
        $report = $benchmark->runAbcBenchmark(
            modes: ['A', 'B', 'C'],
            seedCorpusFirst: true,
            syncEmbeddings: false,
        );

        $this->assertSame(6, $report['corpus_summary']['styles_count']);
        $this->assertSame(30, $report['corpus_summary']['briefs_count']);

        $modeA = $report['modes']['A'];
        $modeB = $report['modes']['B'];
        $modeC = $report['modes']['C'];

        // Mode C bắt buộc đạt cổng Pilot: Top-3 >= 80% và 0 vi phạm ràng buộc cứng
        $this->assertGreaterThanOrEqual(
            VisualStyleBenchmarkService::PILOT_TOP3_TARGET,
            $modeC['top3_rate'],
            'Mode C Top-3 chưa đạt >= 80%: ' . json_encode($modeC['per_brief'], JSON_UNESCAPED_UNICODE),
        );
        $this->assertSame(
            0,
            $modeC['constraint_violations_count'],
            'Phát hiện vi phạm ràng buộc cứng ở Mode C: ' . implode(' | ', $modeC['constraint_violations']),
        );
        $this->assertTrue($modeC['pilot_gate_passed']);

        // Mode C vượt trội (hoặc tối thiểu không thua) Mode A (5 DNA cũ)
        $this->assertGreaterThanOrEqual($modeA['top1_rate'], $modeC['top1_rate']);
        $this->assertGreaterThanOrEqual($modeA['top3_rate'], $modeC['top3_rate']);
        $this->assertGreaterThanOrEqual($modeA['top3_rate'], $modeB['top3_rate']);

        // Từ chối đúng no_match và bắt đúng needs_clarification ở Mode C
        $noMatchItems = array_values(array_filter(
            $modeC['per_brief'],
            static fn (array $item): bool => $item['expected_decision'] === 'no_match',
        ));
        $this->assertSame(
            100.0,
            $modeC['no_match_rate'],
            'Chi tiết no_match: ' . json_encode($noMatchItems, JSON_UNESCAPED_UNICODE)
            . ' | A=' . $modeA['top1_rate'] . '/' . $modeA['top3_rate']
            . ' | B=' . $modeB['top1_rate'] . '/' . $modeB['top3_rate']
            . ' | C=' . $modeC['top1_rate'] . '/' . $modeC['top3_rate'],
        );
        $this->assertSame(100.0, $modeC['clarification_rate']);
        $this->assertSame(0, $modeC['image_gen_cost_vnd']);

        // Ca xuyên suốt CHÚT (B21) phải trúng watercolor-food ngay Top-1 và 0 vi phạm
        $b21 = collect($modeC['per_brief'])->firstWhere('id', 'B21');
        $this->assertIsArray($b21);
        $this->assertTrue($b21['top1_ok']);
        $this->assertSame([], $b21['violations']);
    }

    public function test_benchmark_artisan_command_outputs_valid_json_report(): void
    {
        $exitCode = Artisan::call('visual-style:benchmark', [
            '--modes'    => 'A,B,C',
            '--no-embed' => true,
            '--json'     => true,
        ]);

        $this->assertSame(0, $exitCode);

        $decoded = json_decode(Artisan::output(), true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('modes', $decoded);
        $this->assertArrayHasKey('A', $decoded['modes']);
        $this->assertArrayHasKey('B', $decoded['modes']);
        $this->assertArrayHasKey('C', $decoded['modes']);
        $this->assertTrue((bool) ($decoded['comparison']['mode_c_gate_passed'] ?? false));
    }
}
