<?php

namespace Modules\VisualStyle\Tests\Unit;

use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;
use Modules\VisualStyle\Services\Matching\VisualBriefSignalParser;
use Modules\VisualStyle\Services\Matching\VisualColorPhraseParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khóa hành vi đọc màu tiếng Việt theo từng câu.
 * CÁC HÀM/METHOD TRONG FILE:
 * - phrases() / test_phrases(): đối chiếu vai trò, phủ định và câu hỏi.
 * - test_signals(): kiểm tra tín hiệu tìm mẫu.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Brief giả lập.
 * - OUTPUT: Kết quả so sánh với ý màu mong đợi.
 * =====================================================================
 */
class VisualColorPhraseParserTest extends TestCase
{
    /** CHỨC NĂNG: Liệt kê câu mẫu. INPUT: Không. OUTPUT: Câu, màu chọn, màu tránh và có hỏi lại không. */
    public static function phrases(): iterable
    {
        $whiteRed = ['background:#FFFFFF', 'text:#DC2626'];
        yield ['nền đỏ', ['background:#DC2626']];
        yield ['nền trắng chữ đỏ', $whiteRed];
        yield ['NEN TRANG CHU DO', $whiteRed];
        yield ['đổi sang màu tím', ['primary:#7C3AED']];
        yield ['xanh', [], [], true];
        yield ['đổi sang xanh', [], [], true];
        yield ['không muốn dùng nền trắng', [], ['background:#FFFFFF']];
        yield ['màu đỏ và màu vàng, #123456', ['primary:#DC2626', 'secondary:#F59E0B', 'accent:#123456']];
        yield ['nền xanh chữ trắng', ['text:#FFFFFF'], [], true];
        yield ['không lấy màu đỏ nữa', [], [':#DC2626']];
        yield ['chữ không dùng màu đỏ', [], ['text:#DC2626']];
        yield ['đừng dùng nền trắng', [], ['background:#FFFFFF']];
        yield ['nền trắng chữ đỏ, bỏ màu vàng', $whiteRed, [':#F59E0B']];
        yield ['không dùng nền trắng mà dùng nền be', ['background:#F5EBD2'], ['background:#FFFFFF']];
        yield ['đổi nền từ trắng sang be', ['background:#F5EBD2']];
        yield ['đổi màu đỏ thành màu xanh dương', ['primary:#1D4ED8'], [':#DC2626']];
        yield ['nền trắng, in màu đỏ', ['background:#FFFFFF', 'primary:#DC2626']];
        yield ['màu đỏ và vàng', ['primary:#DC2626', 'secondary:#F59E0B']];
        yield ['viền vàng, họa tiết hồng', ['accent:#F59E0B', 'accent:#F4A6B8']];
        yield ['Chữ CHÚT màu đỏ, nền be', ['text:#DC2626', 'background:#F5EBD2']];
        yield ['nền be, à thôi nền hồng phấn', ['background:#FADADD']];
        yield ['nền xanh lá nhạt', ['background:#77AB7A']];
        yield ['nền #1E88E5 chữ trắng', ['background:#1E88E5', 'text:#FFFFFF']];
        yield ['nền trắng không viền', ['background:#FFFFFF']];
        yield ['nền nhạt hơn', [], [], true];
        yield ['nền đậm hơn', [], [], true];
        yield ['đổi sang xoài, nền be, bỏ nhân vật', ['background:#F5EBD2']];
        yield ['màu đỏ với vàng, xanh lá mạ', ['primary:#DC2626', 'secondary:#F59E0B', 'accent:#84CC16']];
        yield ['đổi nền sang xanh dương', ['background:#1D4ED8']];
        yield ['tránh chữ màu gold', [], ['text:#D4AF37']];
        yield ['nền đỏ đậm', ['background:#A51D1D']];
        yield ['màu tím pastel', ['primary:#CBB0F8']];
        // Các câu từng bị hiểu ngược ý.
        yield ['k lấy màu cam đâu ạ', [], [':#EA580C']];
        yield ["ne\u{0302}\u{0300}n đo\u{0309}", ['background:#DC2626']];
        yield ['nền trắng không viền chữ đỏ', $whiteRed];
        yield ['bỏ viền vàng chữ đỏ', ['text:#DC2626'], ['accent:#F59E0B']];
        yield ['nền không phải màu trắng mà là màu kem', ['background:#F7F1E1'], ['background:#FFFFFF']];
        yield ['đừng đổi màu đỏ', ['primary:#DC2626']];
        yield ['đừng đổi sang màu đỏ', [], [':#DC2626']];
        yield ['không muốn đổi thành màu tím', [], [':#7C3AED']];
        yield ['không lấy màu đỏ đổi sang vàng', ['primary:#F59E0B'], [':#DC2626']];
        yield ['không dùng màu nền trắng', [], ['background:#FFFFFF']];
        foreach (['tem trà xanh, hồng trà, đậu đỏ', 'tiệm kem của bé', 'đổi sang mẫu đó', 'in 1 màu',
            'vẽ màu nước', 'màu sắc tươi tắn', 'tên quán Hồng Đào', 'nền do khách chọn', 'bé thích kem'] as $text) {
            yield [$text, []];
        }
    }

    /** CHỨC NĂNG: So khớp đúng thứ tự và phạm vi. INPUT: Dòng mẫu. OUTPUT: Các khẳng định. */
    #[DataProvider('phrases')]
    public function test_phrases(string $text, array $roles, array $avoid = [], bool $question = false): void
    {
        $dto = (new VisualColorPhraseParser())->parse($text);
        $pair = static fn ($item) => $item['role'].':'.$item['hex'];
        self::assertSame('keywords', $dto->source);
        self::assertSame($roles, array_map($pair, $dto->roles));
        self::assertSame($avoid, array_map($pair, $dto->avoid));
        self::assertSame($question, $dto->questions !== []);
        if ($text === 'nền xanh lá nhạt') {
            $metrics = new VisualColorMetrics();
            self::assertGreaterThan($metrics->luminance('#2E7D32'), $metrics->luminance($dto->hex('background')));
        }
    }

    /** CHỨC NĂNG: Kiểm tra màu đích và xác nhận rỗng. INPUT: Brief có phủ định. OUTPUT: Tín hiệu sạch. */
    public function test_signals(): void
    {
        $parser = new VisualBriefSignalParser();
        $parsed = $parser->parse('nền xanh chữ trắng, bỏ màu đỏ', explicitOverrides: ['palette_hex' => ['#123456', '#dc2626']]);
        self::assertSame(['#123456', '#FFFFFF'], $parsed['target_colors_hex']);
        self::assertSame($parsed['target_colors_hex'], array_column($parsed['target_palette_lab'], 'hex'));
        self::assertSame(['Khách muốn xanh lá hay xanh dương?'], $parsed['color_intent']['questions']);
        self::assertSame([], $parsed['conflicts']);
        self::assertSame([], $parsed['clarification_questions']);
        self::assertTrue($parser->parse('bỏ màu đỏ')['overrides']['color_overridden']);
        self::assertArrayNotHasKey('color_mood', $parser->parse('tiệm kem của bé')['dna_signals']);
        self::assertSame([], $parser->parse('đừng dùng nền trắng mà dùng nền đen')['conflicts']);
        $empty = $parser->parse('đổi màu nền đỏ', explicitOverrides: ['color_intent' => []]);
        self::assertFalse($empty['overrides']['color_overridden']);
        self::assertSame('staff', $empty['color_intent']['source']);
        self::assertSame([], $empty['target_colors_hex']);
    }
}
