<?php

namespace Modules\WritingStyle\Tests\Unit;

use Modules\WritingStyle\DTOs\WritingSampleInputDto;
use Modules\WritingStyle\Services\LinguisticMetricsCalculator;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Unit test LinguisticMetricsCalculator (định lượng PHP).
 * =====================================================================
 */
class LinguisticMetricsCalculatorTest extends TestCase
{
    public function test_analyze_sample_and_aggregate_compute_accurate_metrics(): void
    {
        $calc = new LinguisticMetricsCalculator();

        $sample1 = "Bạn có thấy dạo này chạy xưởng hơi mệt không? Mệt thật.\n\n"
            . "- Sáng kiểm đơn — chiều giao hàng...\n"
            . "- Tối vẫn cố giữ tinh thần vui nha 😊!";

        $m1 = $calc->analyzeSample($sample1);

        $this->assertGreaterThan(20, $m1['word_count']);
        $this->assertSame(2, $m1['paragraph_count']);
        $this->assertSame(4, $m1['sentence_count']);
        $this->assertSame(1, $m1['question_count']);
        $this->assertSame(1, $m1['exclamation_count']);
        $this->assertSame(25.0, $m1['question_ratio_pct']);
        $this->assertSame(25.0, $m1['exclamation_ratio_pct']);
        $this->assertSame(1, $m1['ellipsis_count']);
        $this->assertSame(1, $m1['em_dash_count']);
        $this->assertSame(2, $m1['bullet_line_count']);
        $this->assertSame(1, $m1['emoji_count']);

        $agg = $calc->aggregate([
            new WritingSampleInputDto('paste', 'Mẫu 1', null, $sample1, $m1['word_count'], $m1, 0),
            "Xưởng in hôm nay đơn nhiều.\n\nLàm hết sức thôi mà!",
        ]);

        $this->assertSame(2, $agg['sample_count']);
        $this->assertSame($m1['word_count'] + 11, $agg['total_words']);
        $this->assertSame(6, $agg['total_sentences']);
        $this->assertSame(4, $agg['total_paragraphs']);
    }
}
