<?php

namespace Modules\VisualStyle\Tests\Unit;

use InvalidArgumentException;
use Modules\VisualStyle\Services\Ingredients\VisualColorPaletteTextParser;
use PHPUnit\Framework\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra đọc văn bản và liên kết Color Hunt.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_valid_input(): Kiểm tra dữ liệu hợp lệ.
 * - test_invalid_input(): Kiểm tra lỗi đọc.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu bảng màu giả lập.
 * - OUTPUT: Kết quả đối chiếu của PHPUnit.
 * =====================================================================
 */
class VisualColorPaletteTextParserTest extends TestCase
{
    /** Kiểm tra dữ liệu hợp lệ. Input: Nhiều dấu tách và URL. Output: Mã chuẩn không trùng. */
    public function test_valid_input(): void
    {
        $parser = new VisualColorPaletteTextParser();
        $this->assertSame(['#AABBCC', '#123456', '#FF0000', '#000000', '#FFFFFF'],
            $parser->parse("abc #aabbcc,\n123456; F00|000\t#fff"));
        foreach (['https://colorhunt.co/palette/', 'https://www.colorhunt.co/palette/'] as $prefix) {
            foreach (['', '/', '?x=1', '/?x=1&y=2'] as $suffix) {
                $this->assertSame(['#F9F7F7', '#DBE2EF', '#3F72AF', '#112D4E'],
                    $parser->parse($prefix.'f9f7f7dbe2ef3f72af112d4e'.$suffix));
            }
        }
        $this->assertCount(8, $parser->parse('000 111 222 333 444 555 666 777 #777777'));
    }

    /** Kiểm tra lỗi đọc. Input: Đoạn sai hoặc vượt giới hạn. Output: Ngoại lệ chỉ rõ nguyên nhân. */
    public function test_invalid_input(): void
    {
        $parser = new VisualColorPaletteTextParser();
        foreach ([
            ['', 'trống'], [' ,;| ', 'trống'], ['fff #zzx 000', '#zzx'],
            ['f9f7f7dbe2ef3f72af112d4e', 'f9f7f7dbe2ef3f72af112d4e'],
            ['https://colorhunt.co/palette/abc', '24'],
            ['https://colorhunt.co/palette/f9f7f7dbe2ef3f72af112d4e00', '24'],
            ['https://example.org/palette/f9f7f7dbe2ef3f72af112d4e', 'example.org'],
            ['000 111 222 333 444 555 666 777 888', '888'],
        ] as [$input, $error]) {
            try {
                $parser->parse($input);
                $this->fail("Không phát hiện lỗi trong {$input}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($error, $e->getMessage());
            }
        }
    }
}
