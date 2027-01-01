<?php

namespace Modules\VisualStyle\Tests\Unit;

use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;
use Modules\VisualStyle\Services\Imaging\VisualPaletteRoleAssigner;
use PHPUnit\Framework\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra vai trò và thứ tự màu.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_roles_by_size(): Kiểm tra số lượng vai trò.
 * - test_duplicates_and_limit(): Kiểm tra giới hạn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu bảng màu giả lập.
 * - OUTPUT: Kết quả đối chiếu của PHPUnit.
 * =====================================================================
 */
class VisualPaletteRoleAssignerTest extends TestCase
{
    /** Kiểm tra số lượng vai trò. Input: Một đến sáu màu. Output: Vai trò theo thứ tự nhập. */
    public function test_roles_by_size(): void
    {
        $assigner = new VisualPaletteRoleAssigner(new VisualColorMetrics());
        $colors = array_map(fn ($hex) => ['hex' => $hex], ['#FFF', '#000', '#ABC', '#F00', '#00F', '#888']);
        foreach ([
            1 => ['primary'],
            2 => ['background', 'primary'],
            3 => ['background', 'text', 'primary'],
            4 => ['background', 'text', 'secondary', 'primary'],
            6 => ['background', 'text', 'accent', 'primary', 'secondary', 'accent'],
        ] as $size => $expected) {
            $input = array_slice($colors, 0, $size);
            $rows = $assigner->assign($input);
            $this->assertSame($expected, array_column($rows, 'role'));
            $this->assertSame($rows, $assigner->assign($input, '#123'));
        }
        $this->assertSame(['text', 'background', 'primary'], array_column($assigner->assign(array_slice($colors, 0, 3), '000'), 'role'));
    }

    /** Kiểm tra giới hạn. Input: Màu trùng và hơn tám màu. Output: Giữ tỷ lệ đầu tiên và thứ tự. */
    public function test_duplicates_and_limit(): void
    {
        $assigner = new VisualPaletteRoleAssigner(new VisualColorMetrics());
        $colors = [['hex' => 'abc', 'ratio' => 0.3], ['hex' => '#AABBCC']];
        foreach (range(0, 8) as $n) {
            $colors[] = ['hex' => "#00$n"];
        }
        $rows = $assigner->assign($colors);
        $this->assertCount(8, $rows);
        $this->assertSame(['role' => 'background', 'hex' => '#AABBCC', 'ratio' => 0.3], $rows[0]);
        $this->assertNull($rows[1]['ratio']);
        $this->assertSame('#000066', $rows[7]['hex']);
    }

    /** CHỨC NĂNG: Kiểm tra diện tích trong ảnh. INPUT: Màu có tỷ lệ. OUTPUT: Mảng lớn là chủ đạo, chấm nhỏ không thành chữ. */
    public function test_area_from_image_decides_primary_and_text(): void
    {
        $assigner = new VisualPaletteRoleAssigner(new VisualColorMetrics());
        $colors = [
            ['hex' => '#C62828', 'ratio' => 0.4],
            ['hex' => '#FFF3E0', 'ratio' => 0.34],
            ['hex' => '#4E342E', 'ratio' => 0.15],
            ['hex' => '#F9A825', 'ratio' => 0.1],
            ['hex' => '#000000', 'ratio' => 0.01],
        ];
        $roles = array_column($assigner->assign($colors), 'role', 'hex');

        $this->assertSame('background', $roles['#FFF3E0']);
        $this->assertSame('text', $roles['#4E342E']);
        $this->assertSame('primary', $roles['#C62828']);
        $this->assertSame('secondary', $roles['#F9A825']);
        $this->assertSame('accent', $roles['#000000']);

        // Cùng các màu nhưng không biết tỷ lệ thì chỉ xét độ tươi và độ tương phản.
        $plain = array_map(static fn (array $color): array => ['hex' => $color['hex']], $colors);
        $roles = array_column($assigner->assign($plain), 'role', 'hex');
        $this->assertSame('primary', $roles['#F9A825']);
        $this->assertSame('text', $roles['#000000']);
    }
}
