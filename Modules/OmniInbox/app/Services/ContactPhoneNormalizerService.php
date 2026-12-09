<?php

namespace Modules\OmniInbox\Services;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa số điện thoại khách hàng OmniInbox về định
 * dạng số liền chuẩn Việt Nam (ví dụ: `0909111222`) để so khớp & gộp hội thoại.
 * =====================================================================
 *
 * Quy tắc chuẩn hóa:
 * - Loại bỏ toàn bộ ký tự không phải chữ số (khoảng trắng, `.`, `-`, `(`, `)`, `+`).
 * - Chuyển mã quốc gia Việt Nam đầu chuỗi (`0084...`, `84...`, `840...`) sang đầu `0`.
 * - Trả về `null` nếu chuỗi rỗng hoặc có ít hơn 7 chữ số (tránh gộp nhầm dữ liệu rác).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - normalize(?string $phone): chuẩn hóa số điện thoại về chuỗi chữ số chuẩn `0909111222`.
 * - normalizeSearchFragment(?string $term): trích đoạn chữ số dùng cho truy vấn tìm kiếm `LIKE`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ?string số điện thoại thô từ khách hàng, nhân viên hoặc AI tool.
 * - OUTPUT: ?string số điện thoại đã chuẩn hóa (`0909111222`) hoặc `null`.
 * =====================================================================
 */
class ContactPhoneNormalizerService
{
    /**
     * CHỨC NĂNG: Chuẩn hóa số điện thoại về dạng số liền chuẩn (`0909111222`).
     * INPUT: ?string $phone. OUTPUT: ?string (`null` nếu rỗng hoặc dưới 7 chữ số).
     */
    public static function normalize(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $trimmed = trim($phone);
        if ($trimmed === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
        if (strlen($digits) < 7) {
            return null;
        }

        if (str_starts_with($digits, '0084') && strlen($digits) >= 12) {
            $digits = '0' . substr($digits, 4);
        } elseif (str_starts_with($digits, '84') && strlen($digits) >= 10) {
            $digits = '0' . substr($digits, 2);
        }

        // Xử lý trường hợp nhập nhầm `+840909...` -> `00909...`
        if (str_starts_with($digits, '00') && strlen($digits) >= 10) {
            $rest = ltrim($digits, '0');
            if ($rest !== '') {
                $digits = '0' . $rest;
            }
        }

        $digits = substr($digits, 0, 32);

        return strlen($digits) >= 7 ? $digits : null;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa chuỗi tìm kiếm SĐT (hỗ trợ tìm cả SĐT đầy đủ lẫn đoạn số có dấu cách/chấm).
     * INPUT: ?string $term. OUTPUT: ?string chuỗi chữ số dùng trong điều kiện `LIKE` hoặc `null`.
     */
    public static function normalizeSearchFragment(?string $term): ?string
    {
        if ($term === null) {
            return null;
        }

        $full = self::normalize($term);
        if ($full !== null) {
            return $full;
        }

        $digits = preg_replace('/\D+/', '', trim($term)) ?? '';

        return strlen($digits) >= 3 ? substr($digits, 0, 32) : null;
    }
}
