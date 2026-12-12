<?php

namespace Modules\OmniInbox\Ai\Learning;

use Modules\OmniInbox\Models\InboxContact;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ ẩn danh thông tin cá nhân (PII) cho luồng tự học
 * AI OmniInbox (`PiiAnonymizer`).
 * =====================================================================
 *
 * Bảo vệ quyền riêng tư khách hàng trước khi lưu mẫu vào `inbox_qa_examples`
 * hoặc trả dữ liệu fallback từ hội thoại cũ cho AI Agent:
 * - Che số điện thoại VN/quốc tế (`0xxx...`, `+84...`) thành `[SĐT]` mà không
 *   làm hỏng giá tiền (vd: `500.000đ`, `1.200.000`).
 * - Che email thành `[EMAIL]` và link trang cá nhân Zalo/Facebook thành `[LINK CÁ NHÂN]`.
 * - Che tên khách, địa chỉ cụ thể, SĐT và email lấy từ `InboxContact` (nếu có).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - anonymize(): ẩn danh 1 chuỗi văn bản dựa trên pattern chung và `InboxContact`.
 * - anonymizeForContact(): helper rút gọn khi có sẵn đối tượng `InboxContact`.
 * - extractContactNameVariants(): tách tên thật an toàn khỏi danh xưng (`Chị Lan` -> `Lan` nếu đủ dài).
 * - isGenericDisplayName(): bỏ qua nhãn hệ thống như `Khách`, `Khách 1234`, `Nhóm Zalo ...`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : chuỗi văn bản gốc và tùy chọn `InboxContact` / mảng tên, địa chỉ nhạy cảm.
 * - OUTPUT: chuỗi văn bản đã thay thế PII bằng placeholder chuẩn `[SĐT]`, `[EMAIL]`, `[ĐỊA CHỈ]`, `[TÊN KHÁCH]`.
 * =====================================================================
 */
class PiiAnonymizer
{
    public const TOKEN_PHONE = '[SĐT]';
    public const TOKEN_EMAIL = '[EMAIL]';
    public const TOKEN_ADDRESS = '[ĐỊA CHỈ]';
    public const TOKEN_NAME = '[TÊN KHÁCH]';
    public const TOKEN_PROFILE_LINK = '[LINK CÁ NHÂN]';

    /**
     * =====================================================================
     * CHỨC NĂNG: Ẩn danh toàn bộ PII trong văn bản (pattern chung + ngữ cảnh khách hàng).
     * =====================================================================
     *
     * @param  list<string>  $extraNames
     * @param  list<string>  $extraAddresses
     */
    public function anonymize(
        string $text,
        ?InboxContact $contact = null,
        array $extraNames = [],
        array $extraAddresses = [],
    ): string {
        $result = trim($text);
        if ($result === '') {
            return '';
        }

        // 1. Che thông tin cụ thể của `InboxContact` trước khi chạy regex chung (địa chỉ dài, email, SĐT, tên).
        $addresses = $extraAddresses;
        if ($contact !== null && is_string($contact->address) && trim($contact->address) !== '') {
            $addresses[] = trim($contact->address);
        }

        foreach ($addresses as $addr) {
            $cleanAddr = trim($addr);
            if (mb_strlen($cleanAddr, 'UTF-8') < 8) {
                continue;
            }
            $result = preg_replace('/' . preg_quote($cleanAddr, '/') . '/iu', self::TOKEN_ADDRESS, $result) ?? $result;
        }

        if ($contact !== null && is_string($contact->email) && trim($contact->email) !== '') {
            $result = preg_replace(
                '/' . preg_quote(trim($contact->email), '/') . '/iu',
                self::TOKEN_EMAIL,
                $result,
            ) ?? $result;
        }

        if ($contact !== null && is_string($contact->phone) && trim($contact->phone) !== '') {
            $rawPhone = trim($contact->phone);
            $result = preg_replace(
                '/' . preg_quote($rawPhone, '/') . '/u',
                self::TOKEN_PHONE,
                $result,
            ) ?? $result;

            $digits = preg_replace('/\D+/', '', $rawPhone) ?? '';
            if (strlen($digits) >= 9) {
                $spacedPattern = implode('[\s.\-]?', str_split($digits));
                $result = preg_replace('/(?<!\d)' . $spacedPattern . '(?!\d)/u', self::TOKEN_PHONE, $result) ?? $result;
            }
        }

        // 2. Che link trang cá nhân Facebook / Zalo.
        $result = preg_replace(
            '/(?:https?:\/\/)?(?:www\.|m\.)?(?:zalo\.me|facebook\.com|fb\.com|fb\.me)\/[^\s<>"\')]+/iu',
            self::TOKEN_PROFILE_LINK,
            $result,
        ) ?? $result;

        // 3. Che Email theo định dạng chuẩn.
        $result = preg_replace(
            '/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/u',
            self::TOKEN_EMAIL,
            $result,
        ) ?? $result;

        // 4. Che số điện thoại Việt Nam / quốc tế đầu +84, 84 hoặc 0 (9-11 chữ số, không đụng giá tiền).
        $result = preg_replace(
            '/(?<!\d)(?:\+?84|0)(?:[\s.\-]?[1-9])(?:[\s.\-]?\d){7,9}(?!\d)/u',
            self::TOKEN_PHONE,
            $result,
        ) ?? $result;

        // 5. Che tên hiển thị của khách hàng (ưu tiên cụm dài trước để tránh thay thế nửa chừng).
        $names = $extraNames;
        if ($contact !== null && is_string($contact->display_name)) {
            $names = array_merge($names, $this->extractContactNameVariants($contact->display_name));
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
     * CHỨC NĂNG: Tách biến thể tên an toàn từ `display_name` (vd: `Chị Minh Anh` -> [`Chị Minh Anh`, `Minh Anh`]).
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

        // Chỉ thêm phần tên đã bỏ danh xưng nếu còn ít nhất 2 từ hoặc >= 4 ký tự để tránh đụng từ phổ thông.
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
     * CHỨC NĂNG: Nhận diện tên mặc định/nhãn chung không phải tên riêng cá nhân.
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
}
