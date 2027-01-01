<?php

namespace Modules\VisualStyle\Tests\Unit;

use Modules\VisualStyle\DTOs\VisualColorIntentDto;
use PHPUnit\Framework\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra biên dữ liệu ý màu dùng chung.
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_cleaning(): kiểm tra chuẩn hóa và giải quyết xung đột.
 * - test_limits(): kiểm tra giới hạn, dữ liệu lỗi và câu hỏi.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mảng màu thô.
 * - OUTPUT: Kết quả kiểm tra DTO.
 * =====================================================================
 */
class VisualColorIntentDtoTest extends TestCase
{
    /** CHỨC NĂNG: Lọc vai trò, mã sai và trùng. INPUT: Mảng thô. OUTPUT: Mảng đã chuẩn hóa. */
    public function test_cleaning(): void
    {
        $dto = VisualColorIntentDto::fromArray([
            'roles' => [
                ['role' => 'text', 'hex' => 'aaa'], ['role' => 'text', 'hex' => ' #abc ', 'name' => str_repeat('đ', 41)],
                ['role' => 'invalid', 'hex' => '#FFFFFF'], ['role' => 'background', 'hex' => '#xyz'],
                ['role' => 'accent', 'hex' => '#def'], ['role' => 'accent', 'hex' => '#123'],
            ],
            'avoid' => [
                ['hex' => '#abcdef', 'role' => 'abc'], ['hex' => 'abc', 'role' => 'text'],
                ['hex' => 'abc', 'role' => 'background'], ['hex' => 'fff'], ['hex' => '#DEF'],
            ],
        ], 'ai');
        self::assertSame('#AABBCC', $dto->hex('text'));
        self::assertNull($dto->hex('background'));
        self::assertSame(['#AABBCC', '#DDEEFF', '#112233'], array_column($dto->roles, 'hex'));
        self::assertSame(40, mb_strlen($dto->roles[0]['name']));
        self::assertSame(['background', null], array_column($dto->avoid, 'role'));
        self::assertSame('ai', $dto->toArray()['source']);
        self::assertFalse($dto->isEmpty());
    }

    /** CHỨC NĂNG: Chặn danh sách quá dài. INPUT: Dữ liệu lỗi và dài. OUTPUT: Số lượng hợp lệ. */
    public function test_limits(): void
    {
        $dto = VisualColorIntentDto::fromArray([
            'roles' => array_fill(0, 10, ['role' => 'accent', 'hex' => '#abc']),
            'avoid' => array_fill(0, 10, ['hex' => '#123']),
            'questions' => array_fill(0, 6, str_repeat('ê', 205)),
        ], 'staff');
        self::assertCount(8, $dto->roles);
        self::assertCount(8, $dto->avoid);
        self::assertCount(5, $dto->questions);
        self::assertSame(200, mb_strlen($dto->questions[0]));
        self::assertTrue(VisualColorIntentDto::fromArray(['roles' => [null, true], 'avoid' => 'lỗi', 'questions' => ['Màu gì?']], 'ai')->isEmpty());
    }
}
