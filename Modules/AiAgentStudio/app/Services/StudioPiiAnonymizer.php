<?php

namespace Modules\AiAgentStudio\Services;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ ẩn danh thông tin cá nhân (PII) dùng chung tại
 * Tầng 3 (`AiAgentStudio\Services\StudioPiiAnonymizer`).
 * =====================================================================
 *
 * Bảo vệ dữ liệu nhạy cảm của khách hàng trước khi ghi vào kho tri thức
 * chung `ai_agent_knowledge_items` mà không phụ thuộc chéo lên các
 * module Tầng 4 (chỉ nhận ngữ cảnh văn bản thuần qua `$piiContext`):
 * - Che số điện thoại VN/quốc tế (`0xxx...`, `+84...`) thành `[SĐT]`,
 *   tránh đụng vào giá tiền (vd: `500.000đ`, `1.200.000`).
 * - Che email thành `[EMAIL]` và link trang cá nhân Zalo/FB thành `[LINK CÁ NHÂN]`.
 * - Che tên khách, địa chỉ, SĐT, email bổ sung truyền qua `$piiContext`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - anonymize()                  : ẩn danh văn bản bằng regex chuẩn + `$piiContext`.
 * - extractContactNameVariants() : tách biến thể tên an toàn khỏi danh xưng (`Chị Lan` -> `Lan`).
 * - isGenericDisplayName()       : bỏ qua nhãn chung (`Khách`, `Shop`, `Admin`, `Nhóm Zalo...`).
 * - collectStringList()          : gom mảng chuỗi hợp lệ từ `$piiContext`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `string $text` + tùy chọn `array $piiContext` (`names`, `addresses`, `phones`, `emails`, `display_name`, `address`, `phone`, `email`).
 * - OUTPUT: chuỗi đã thay thế PII bằng các placeholder chuẩn.
 * =====================================================================
 */
class StudioPiiAnonymizer
{
    public const TOKEN_PHONE = '[SĐT]';
    public const TOKEN_EMAIL = '[EMAIL]';
    public const TOKEN_ADDRESS = '[ĐỊA CHỈ]';
    public const TOKEN_NAME = '[TÊN KHÁCH]';
    public const TOKEN_PROFILE_LINK = '[LINK CÁ NHÂN]';

    /**
     * CHỨC NĂNG: Ẩn danh toàn bộ PII trong chuỗi văn bản dựa theo pattern chung và ngữ cảnh truyền vào.
     * INPUT: string $text, array<string, mixed> $piiContext. OUTPUT: string.
     *
     * @param  array<string, mixed>  $piiContext
     */
    public function anonymize(string $text, array $piiContext = []): string
    {
        $result = trim($text);
        if ($result === '') {
            return '';
        }

        // 1. Che địa chỉ cụ thể trước khi chạy regex chung.
        $addresses = $this->collectStringList($piiContext, 'addresses', 'address');
        foreach ($addresses as $addr) {
            if (mb_strlen($addr, 'UTF-8') < 8) {
                continue;
            }
            $result = preg_replace('/' . preg_quote($addr, '/') . '/iu', self::TOKEN_ADDRESS, $result) ?? $result;
        }

        // 2. Che email tường minh từ ngữ cảnh (nếu có).
        foreach ($this->collectStringList($piiContext, 'emails', 'email') as $email) {
            $result = preg_replace('/' . preg_quote($email, '/') . '/iu', self::TOKEN_EMAIL, $result) ?? $result;
        }

        // 3. Che SĐT tường minh (kể cả biến thể có dấu chấm/gạch/khoảng trắng).
        foreach ($this->collectStringList($piiContext, 'phones', 'phone') as $rawPhone) {
            $result = preg_replace('/' . preg_quote($rawPhone, '/') . '/u', self::TOKEN_PHONE, $result) ?? $result;

            $digits = preg_replace('/\D+/', '', $rawPhone) ?? '';
            if (strlen($digits) >= 9) {
                $spacedPattern = implode('[\s.\-]?', str_split($digits));
                $result = preg_replace('/(?<!\d)' . $spacedPattern . '(?!\d)/u', self::TOKEN_PHONE, $result) ?? $result;
            }
        }

        // 4. Che link trang cá nhân Zalo / Facebook.
        $result = preg_replace(
            '/(?:https?:\/\/)?(?:www\.|m\.)?(?:zalo\.me|facebook\.com|fb\.com|fb\.me)\/[^\s<>"\')]+/iu',
            self::TOKEN_PROFILE_LINK,
            $result,
        ) ?? $result;

        // 5. Che Email theo định dạng chuẩn.
        $result = preg_replace(
            '/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/u',
            self::TOKEN_EMAIL,
            $result,
        ) ?? $result;

        // 6. Che SĐT Việt Nam / quốc tế đầu +84, 84 hoặc 0 (9-11 số, không chạm giá tiền).
        $result = preg_replace(
            '/(?<!\d)(?:\+?84|0)(?:[\s.\-]?[1-9])(?:[\s.\-]?\d){7,9}(?!\d)/u',
            self::TOKEN_PHONE,
            $result,
        ) ?? $result;

        // 7. Che tên hiển thị của khách hàng (ưu tiên cụm dài trước).
        $names = $this->collectStringList($piiContext, 'names');
        $displayName = isset($piiContext['display_name']) ? trim((string) $piiContext['display_name']) : '';
        if ($displayName !== '') {
            $names = array_merge($names, $this->extractContactNameVariants($displayName));
        }

        $names = array_values(array_unique(array_filter(
            array_map(static fn (string $n): string => trim($n), $names),
            fn (string $n): bool => ! $this->isGenericDisplayName($n) && mb_strlen($n, 'UTF-8') >= 3,
        )));

        usort($names, static fn (string $a, string $b): int => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));

        foreach ($names as $name) {
            $escaped = preg_quote($name, '/');
            $result = preg_replace('/(?<!\p{L})' . $escaped . '(?!\p{L})/iu', self::TOKEN_NAME, $result) ?? $result;
        }

        return $result;
    }

    /**
     * CHỨC NĂNG: Tách biến thể tên an toàn khỏi danh xưng (`Chị Minh Anh` -> [`Chị Minh Anh`, `Minh Anh`]).
     * INPUT: string $displayName. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    protected function extractContactNameVariants(string $displayName): array
    {
        $clean = trim($displayName);
        if ($clean === '' || $this->isGenericDisplayName($clean)) {
            return [];
        }

        $variants = [$clean];
        $stripped = preg_replace('/^(?:anh|chị|chi|em|cô|co|chú|chu|bác|bac|mr\.?|ms\.?|mrs\.?)\s+/iu', '', $clean);
        $stripped = trim((string) $stripped);

        if (
            $stripped !== ''
            && $stripped !== $clean
            && (str_contains($stripped, ' ') || mb_strlen($stripped, 'UTF-8') >= 4)
        ) {
            $variants[] = $stripped;
        }

        return $variants;
    }

    /**
     * CHỨC NĂNG: Nhận diện nhãn mặc định không phải tên riêng cá nhân.
     * INPUT: string $name. OUTPUT: bool.
     */
    protected function isGenericDisplayName(string $name): bool
    {
        $lower = mb_strtolower(trim($name), 'UTF-8');
        if ($lower === '' || in_array($lower, ['khách', 'khach', 'admin', 'shop', 'nhân viên', 'chủ shop', 'trợ lý'], true)) {
            return true;
        }

        return str_starts_with($lower, 'khách ')
            || str_starts_with($lower, 'nhóm zalo')
            || str_starts_with($lower, 'nhom zalo');
    }

    /**
     * CHỨC NĂNG: Gom danh sách chuỗi sạch từ mảng khóa nhiều phần tử và/hoặc khóa đơn trong `$piiContext`.
     * INPUT: array<string, mixed> $context, string $pluralKey, ?string $singularKey. OUTPUT: list<string>.
     *
     * @param  array<string, mixed>  $context
     * @return list<string>
     */
    protected function collectStringList(array $context, string $pluralKey, ?string $singularKey = null): array
    {
        $values = [];

        if (isset($context[$pluralKey]) && is_array($context[$pluralKey])) {
            foreach ($context[$pluralKey] as $entry) {
                $clean = trim((string) $entry);
                if ($clean !== '') {
                    $values[] = $clean;
                }
            }
        }

        if ($singularKey !== null && isset($context[$singularKey])) {
            $clean = trim((string) $context[$singularKey]);
            if ($clean !== '') {
                $values[] = $clean;
            }
        }

        return array_values(array_unique($values));
    }
}
