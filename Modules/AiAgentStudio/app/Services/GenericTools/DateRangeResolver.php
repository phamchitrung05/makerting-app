<?php

namespace Modules\AiAgentStudio\Services\GenericTools;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa ngày giờ & khoảng thời gian nửa mở
 * `[day_start, next_day_start)` theo múi giờ doanh nghiệp
 * (mặc định `Asia/Ho_Chi_Minh`) cho bộ Generic Tools.
 * =====================================================================
 *
 * Dùng khoảng nửa mở (`>= day_start` và `< next_day_start`) giúp loại bỏ
 * hoàn toàn lỗi lệch mili-giây hoặc lọt nhầm bản ghi tạo lúc `00:00:00`
 * ngày hôm sau.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Chuỗi ngày (`YYYY-MM-DD`) hoặc ISO 8601 datetime kèm múi giờ.
 * - OUTPUT: `CarbonImmutable` chuẩn hóa hoặc cặp `[start, nextDayStart]`.
 * =====================================================================
 */
class DateRangeResolver
{
    /**
     * CHỨC NĂNG: Tạo khoảng nửa mở `[đầu ngày, đầu ngày kế tiếp)` từ chuỗi ngày `YYYY-MM-DD`.
     * INPUT: string $date, string $timezone.
     * OUTPUT: array{start: CarbonImmutable, end_exclusive: CarbonImmutable}|null.
     *
     * @return array{start: CarbonImmutable, end_exclusive: CarbonImmutable}|null
     */
    public function halfOpenDayRange(string $date, string $timezone = 'Asia/Ho_Chi_Minh'): ?array
    {
        $clean = trim($date);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean) !== 1) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $clean, $timezone);
        if ($parsed === false || $parsed->format('Y-m-d') !== $clean) {
            return null;
        }

        $start = $parsed->startOfDay();

        return [
            'start'         => $start,
            'end_exclusive' => $start->addDay()->startOfDay(),
        ];
    }

    /**
     * CHỨC NĂNG: Chuyển chuỗi `YYYY-MM-DD` hoặc ISO 8601 datetime thành `CarbonImmutable` theo múi giờ chỉ định.
     * INPUT: mixed $raw, string $timezone. OUTPUT: ?CarbonImmutable (null nếu sai định dạng).
     */
    public function parseDateTime(mixed $raw, string $timezone = 'Asia/Ho_Chi_Minh'): ?CarbonImmutable
    {
        if (! is_string($raw)) {
            return null;
        }

        $clean = trim($raw);
        if ($clean === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean) === 1) {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $clean, $timezone);

            return ($parsed !== false && $parsed->format('Y-m-d') === $clean)
                ? $parsed->startOfDay()
                : null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})$/', $clean) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::parse($clean)->setTimezone($timezone);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa chuỗi ngày về `CarbonImmutable` ISO 8601 dạng chuỗi có offset múi giờ.
     * INPUT: CarbonImmutable $dt, string $timezone. OUTPUT: string.
     */
    public function toIsoString(CarbonImmutable $dt, string $timezone = 'Asia/Ho_Chi_Minh'): string
    {
        return $dt->setTimezone($timezone)->toIso8601String();
    }
}
