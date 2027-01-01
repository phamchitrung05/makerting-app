<?php

namespace Modules\VisualStyle\Tests\Unit;

use Generator;
use InvalidArgumentException;
use Modules\VisualStyle\Enums\VisualColorHarmony as Harmony;
use Modules\VisualStyle\Services\Harmony\VisualColorHarmonyService;
use Modules\VisualStyle\Services\Harmony\VisualOklchConverter;
use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra nhận diện và dựng bảng theo chín kiểu phối.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_definitions(): Đối chiếu nhãn và góc xoay.
 * - test_detect(): Kiểm tra các nhóm góc và màu trung tính.
 * - combinations() / test_build(): Đối chiếu từng cặp và từng kiểu phối.
 * - test_complementary(): Kiểm tra góc của nền, chữ và hai ô đối lập.
 * - test_tonal_variants(): Phân biệt đơn sắc và sắc độ.
 * - test_duplicate_mains(): Chặn hai mã cùng một màu.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các cặp màu giả lập và kiểu phối.
 * - OUTPUT: Kết quả đối chiếu của PHPUnit.
 * =====================================================================
 */
final class VisualColorHarmonyServiceTest extends TestCase
{
    /** Kiểm tra enum. Input: Bảng tên và góc. Output: Đúng chín kiểu có mô tả. */
    public function test_definitions(): void
    {
        $expected = [
            'analogous' => ['Liền kề', [-30, 30]],
            'monochromatic' => ['Đơn sắc', []],
            'triad' => ['Bộ ba', [120, 240]],
            'complementary' => ['Đối lập', [180]],
            'split_complementary' => ['Đối lập lệch', [150, 210]],
            'double_split' => ['Đối lập lệch kép', [-30, 30, 150, 210]],
            'square' => ['Hình vuông', [90, 180, 270]],
            'compound' => ['Phức hợp', [30, 150, 180]],
            'shades' => ['Sắc độ', []],
        ];
        self::assertCount(9, Harmony::cases());
        foreach ($expected as $value => [$label, $offsets]) {
            $type = Harmony::from($value);
            self::assertSame($label, $type->label());
            self::assertSame($offsets, $type->offsets());
            self::assertNotEmpty($type->description());
        }
    }

    /** Nhận diện hai chiều. Input: Các cặp góc biết trước. Output: Kiểu phối gần nhất. */
    public function test_detect(): void
    {
        $service = new VisualColorHarmonyService();
        foreach ([
            ['#133458', '#86C79A', Harmony::square],
            ['#CA6E8C', '#C56F99', Harmony::monochromatic],
            ['#CA6E8C', '#CE7162', Harmony::analogous],
            ['#CA6E8C', '#869A3E', Harmony::triad],
            ['#CA6E8C', '#53A367', Harmony::split_complementary],
            ['#CA6E8C', '#00A692', Harmony::complementary],
            ['#133458', '#888889', Harmony::monochromatic],
        ] as [$a, $b, $type]) {
            self::assertSame($type, $service->detect($a, $b));
            self::assertSame($type, $service->detect($b, $a));
        }
    }

    /** Lập tích các trường hợp. Input: Không. Output: Kiểu phối và hai mã khác nhau. */
    public static function combinations(): Generator
    {
        foreach (Harmony::cases() as $type) {
            foreach ([
                ['#133458', '#86C79A'], ['#000000', '#FFFFFF'], ['#333333', '#999999'],
                ['#777777', '#888888'], ['#123456', '#123457'], ['#FFFF00', '#FFAA00'],
                ['#FF0000', '#0000FF'], ['#FF0000', '#00FF00'], ['#4F8D9C', '#EDF7BD'],
                ['#FFFFFF', '#133458'], ['#0000FF', '#555555'], ['#00FFFF', '#FF00FF'],
                ['#FEFEFE', '#FDFDFD'], ['#010101', '#020202'], ['#887777', '#889999'],
                ['#8A7070', '#C78144'], ['#eff8f1', '#86C79A'], ['#133458', '#142333'],
            ] as [$a, $b]) {
                yield "$type->value $a $b" => [$type, $a, $b];
            }
        }
    }

    /** Dựng hai lần. Input: Kiểu phối và cặp màu. Output: Tám màu ổn định, đủ xa và đúng tỷ lệ. */
    #[DataProvider('combinations')]
    public function test_build(Harmony $type, string $a, string $b): void
    {
        $converter = new VisualOklchConverter();
        $metrics = new VisualColorMetrics();
        $service = new VisualColorHarmonyService($converter, $metrics);
        $palette = $service->build($type, $a, $b);
        self::assertSame($palette, $service->build($type, $a, $b));
        $hex = array_column($palette, 'hex');
        self::assertSame([$a, $b], array_slice($hex, 0, 2));
        self::assertCount(8, array_unique(array_map($metrics->normalizeHex(...), $hex)));
        self::assertSame(['primary', 'secondary', 'background', 'text', 'accent', 'accent', 'accent', 'accent'],
            array_column($palette, 'role'));
        $ratios = array_column($palette, 'ratio');
        self::assertSame([0.25, 0.15, 0.40, 0.08, 0.03, 0.03, 0.03, 0.03], $ratios);
        self::assertSame(1.0, array_sum($ratios));
        self::assertGreaterThanOrEqual(4.5, $metrics->contrastRatio($hex[2], $hex[3]));

        $colors = array_map($converter->fromHex(...), $hex);
        self::assertEqualsWithDelta(0.97, $colors[2]['l'], 0.012);
        self::assertLessThanOrEqual(0.015, $colors[2]['c']);
        self::assertEqualsWithDelta(0.25, $colors[3]['l'], 0.012);
        self::assertLessThanOrEqual(0.04, $colors[3]['c']);
        for ($i = 4; $i < 8; $i++) {
            if ($colors[$i]['c'] >= 0.03) {
                self::assertGreaterThanOrEqual(0.55, $colors[$i]['l']);
                self::assertLessThanOrEqual(0.78, $colors[$i]['l']);
            }
            if ($type !== Harmony::shades) {
                self::assertGreaterThanOrEqual(0.09, $colors[$i]['c']);
                self::assertLessThanOrEqual(0.15, $colors[$i]['c']);
            }
            for ($j = 0; $j < $i; $j++) {
                self::assertGreaterThanOrEqual(0.06, $converter->distance($hex[$i], $hex[$j]));
            }
        }
        if ($type->offsets()) {
            $h = $colors[0]['c'] >= 0.03 ? $colors[0]['h'] : ($colors[1]['c'] >= 0.03 ? $colors[1]['h'] : 60);
            self::assertLessThan(2, $converter->hueDifference($h + $type->offsets()[0], $colors[4]['h']));
        }
    }

    /** Đo sắc đối lập. Input: Xanh đậm và xanh lá. Output: Đúng góc nền, chữ, nhấn vàng nâu và tím. */
    public function test_complementary(): void
    {
        $converter = new VisualOklchConverter();
        $palette = (new VisualColorHarmonyService())->build(Harmony::complementary, '#133458', '#86C79A');
        foreach ([2 => 154, 3 => 253, 4 => 73, 5 => 334] as $i => $angle) {
            $h = $converter->fromHex($palette[$i]['hex'])['h'];
            self::assertEqualsWithDelta($angle, $h, 3);
        }
    }

    /** So sánh biến thể. Input: Màu vừa gam. Output: C chỉ được giữ nguyên ở kiểu sắc độ. */
    public function test_tonal_variants(): void
    {
        $converter = new VisualOklchConverter();
        foreach ([Harmony::monochromatic, Harmony::shades] as $type) {
            $palette = (new VisualColorHarmonyService())->build($type, '#CA6E8C', '#869A3E');
            $colors = array_map($converter->fromHex(...), array_column($palette, 'hex'));
            foreach (array_slice($colors, 4) as $i => $accent) {
                $base = $colors[$i % 2];
                self::assertLessThan(1, $converter->hueDifference($base['h'], $accent['h']));
                self::assertGreaterThan(0.06, abs($base['l'] - $accent['l']));
                self::assertSame($type === Harmony::shades, abs($base['c'] - $accent['c']) < 0.003);
            }
        }
    }

    /** Kiểm tra mã trùng. Input: Hai cách viết màu trắng. Output: InvalidArgumentException. */
    public function test_duplicate_mains(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new VisualColorHarmonyService())->build(Harmony::shades, '#fff', 'FFFFFF');
    }
}
