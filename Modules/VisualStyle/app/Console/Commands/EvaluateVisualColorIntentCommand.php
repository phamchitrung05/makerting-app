<?php

namespace Modules\VisualStyle\Console\Commands;

use Illuminate\Console\Command;
use Modules\VisualStyle\DTOs\VisualColorIntentDto;
use Modules\VisualStyle\Services\Matching\VisualBriefColorReader;
use Modules\VisualStyle\Services\Matching\VisualColorPhraseParser;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đối chiếu bộ câu màu cố định, mặc định chỉ dùng từ khóa.
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(): chọn câu, xác nhận chi phí và báo các câu lệch.
 * - signatureOf(): chuẩn hóa thứ tự, bỏ qua cách diễn đạt câu hỏi.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Fixture, giới hạn và cờ cho phép gọi AI.
 * - OUTPUT: Số câu đúng, chi tiết mong đợi và thực tế.
 * =====================================================================
 */
final class EvaluateVisualColorIntentCommand extends Command
{
    protected $signature = 'visual-style:color-intent-eval {--limit=} {--live}';
    protected $description = 'Đánh giá đọc ý màu bằng từ khóa hoặc AI sau khi xác nhận phí.';

    /**
     * CHỨC NĂNG: Đối chiếu từng câu thử và in tổng kết.
     * INPUT: Bộ dò từ khóa, tùy chọn lệnh. OUTPUT: Mã trạng thái.
     * SIDE EFFECT: Chỉ gọi AI khi bật chế độ trực tiếp và đã xác nhận.
     */
    public function handle(VisualColorPhraseParser $parser): int
    {
        $cases = json_decode(file_get_contents(__DIR__.'/../../../tests/Fixtures/color_intent_cases.json'), true, flags: JSON_THROW_ON_ERROR);
        $limit = $this->option('limit');
        if ($limit !== null) {
            if (! ctype_digit($limit) || (int) $limit < 1) {
                $this->error('Giới hạn phải là số nguyên dương.');

                return self::INVALID;
            }
            $cases = array_slice($cases, 0, (int) $limit);
        }

        $reader = null;
        if ($this->option('live')) {
            $calls = config('visualstyle.color_intent.enabled')
                ? count(array_filter($cases, fn ($case) => $parser->mentionsColor($case['text']))) : 0;
            $this->warn("Dự kiến tối đa {$calls} cuộc gọi AI có phí trước khi tra bộ nhớ đệm.");
            if (! $this->confirm('Tiếp tục đánh giá trực tiếp?', false)) {
                return self::SUCCESS;
            }
            $reader = app(VisualBriefColorReader::class);
        }

        $correct = $fallbacks = 0;
        foreach ($cases as $index => $case) {
            $reading = $reader?->read($case['text']);
            $fallbacks += (int) ($reading?->fallback ?? false);
            $actual = $this->signatureOf($reading?->intent ?? $parser->parse($case['text']));
            $expected = $case['expected'];
            sort($expected['roles']);
            sort($expected['avoid']);
            if ($actual === $expected) {
                $correct++;
                continue;
            }
            $this->line(($index + 1).'. '.$case['text']);
            $this->line('  Mong đợi '.json_encode($expected));
            $this->line('  Thực tế  '.json_encode($actual));
        }
        $this->info("Đúng {$correct}/".count($cases).' câu.'.($reader ? " Dự phòng bằng từ khóa: {$fallbacks}." : ''));

        return self::SUCCESS;
    }

    /** CHỨC NĂNG: So sánh vai trò, mã, phạm vi tránh và có cần hỏi lại. INPUT: DTO. OUTPUT: Mảng đối chiếu. */
    private function signatureOf(VisualColorIntentDto $intent): array
    {
        $result = [];
        foreach (['roles', 'avoid'] as $key) {
            $result[$key] = array_map(fn ($item) => ($item['role'] ?? '*').':'.$item['hex'], $intent->$key);
            sort($result[$key]);
        }
        $result['questions'] = $intent->questions !== [];

        return $result;
    }
}
