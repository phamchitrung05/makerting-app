<?php

namespace Modules\VisualStyle\Services\Matching;

use InvalidArgumentException;
use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;
use Modules\VisualStyle\Support\VisualStyleToolPayloadHelper;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đọc danh sách và màu cấm dùng chung cho hai tool PHP.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - strings(): kiểm tra mảng, JSON hoặc danh sách phân cách dấu phẩy.
 * - avoid(): chuyển HEX và tên màu thành các dòng ý màu tương thích matcher.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Tham số tool → danh sách sạch hoặc lỗi nhập liệu.
 * =====================================================================
 */
final class VisualToolInputService
{
    /**
     * CHỨC NĂNG: Đọc danh sách, không coi JSON hỏng là dữ liệu rỗng.
     * INPUT: Giá trị thô, nhãn trường. OUTPUT: Danh sách chuỗi; ném InvalidArgumentException nếu sai.
     */
    public static function strings(mixed $raw, string $field): array
    {
        if (VisualStyleToolPayloadHelper::isOmitted($raw)) {
            return [];
        }
        if (is_string($raw)) {
            $raw = trim($raw);
            $raw = in_array($raw[0], ['[', '{', '"'], true)
                ? json_decode($raw, true)
                : explode(',', $raw);
        }
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw new InvalidArgumentException("{$field} phải là danh sách chuỗi hợp lệ.");
        }
        foreach ($raw as &$value) {
            if (! is_string($value) || trim($value) === '') {
                throw new InvalidArgumentException("{$field} chứa phần tử không hợp lệ.");
            }
            $value = trim($value);
        }
        unset($value);

        return array_values(array_unique($raw));
    }

    /**
     * CHỨC NĂNG: Tái dùng bộ phân tích màu tiếng Việt, giữ tên để so nhóm màu.
     * INPUT: Danh sách HEX/tên màu. OUTPUT: Dòng avoid; ném InvalidArgumentException nếu không nhận diện được.
     */
    public static function avoid(mixed $raw): array
    {
        $metrics = app(VisualColorMetrics::class);
        $parser = app(VisualColorPhraseParser::class);
        $rows = [];
        foreach (self::strings($raw, 'avoid_colors') as $value) {
            if ($hex = $metrics->normalizeHex($value)) {
                $rows[] = ['hex' => $hex, 'name' => null, 'role' => null];
                continue;
            }
            $intent = $parser->parse('tránh màu '.$value);
            if (count($intent->avoid) !== 1 || $intent->questions !== []) {
                throw new InvalidArgumentException("Không nhận diện được màu cần tránh: {$value}.");
            }
            $row = $intent->avoid[0];
            $rows[] = ['hex' => $row['hex'], 'name' => $row['name'], 'role' => null];
        }
        if (count($rows) > 8) {
            throw new InvalidArgumentException('Chỉ hỗ trợ tối đa 8 màu cần tránh.');
        }

        return $rows;
    }
}
