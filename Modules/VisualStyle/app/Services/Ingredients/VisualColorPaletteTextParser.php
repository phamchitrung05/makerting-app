<?php

namespace Modules\VisualStyle\Services\Ingredients;

use InvalidArgumentException;
use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đọc bảng màu từ văn bản hoặc đường dẫn Color Hunt ngay tại chỗ.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Dùng chung quy tắc mã màu.
 * - parse(): Tách và kiểm tra từng mã.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Chuỗi do người dùng nhập.
 * - OUTPUT: Danh sách mã chuẩn hoặc InvalidArgumentException.
 * =====================================================================
 */
final class VisualColorPaletteTextParser
{
    /** CHỨC NĂNG: Dùng chung quy tắc mã màu. INPUT: Bộ đo màu. OUTPUT: Bộ đọc văn bản. */
    public function __construct(private readonly VisualColorMetrics $metrics = new VisualColorMetrics()) {}

    /** CHỨC NĂNG: Tách và kiểm tra từng mã. INPUT: Văn bản. OUTPUT: Một đến tám màu hoặc InvalidArgumentException chỉ rõ lỗi. */
    public function parse(string $text): array
    {
        $text = trim($text);
        if (preg_match('~^https://(?:www\.)?colorhunt\.co/palette/([a-f0-9]{24})/?(?:\?[^\s]*)?$~iD', $text, $match)) {
            $parts = str_split($match[1], 6);
        } elseif (str_contains($text, '://')) {
            throw new InvalidArgumentException("Liên kết không hợp lệ: {$text}. Chỉ nhận https://colorhunt.co/palette/ với 24 ký tự hex.");
        } else {
            $parts = preg_split('/[\s,;|]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        }

        $colors = [];
        foreach ($parts ?: [] as $part) {
            $hex = $this->metrics->normalizeHex($part);
            if ($hex === null) {
                throw new InvalidArgumentException("Mã màu không hợp lệ: {$part}. Hãy tách riêng từng mã 3 hoặc 6 ký tự hex.");
            }
            $colors[$hex] = $hex;
            if (count($colors) > 8) {
                throw new InvalidArgumentException("Bảng màu có tối đa 8 màu, mã vượt giới hạn: {$part}.");
            }
        }
        if ($colors === []) {
            throw new InvalidArgumentException('Bảng màu trống, hãy nhập ít nhất một mã màu.');
        }

        return array_values($colors);
    }
}
