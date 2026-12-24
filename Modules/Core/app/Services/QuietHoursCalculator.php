<?php

namespace Modules\Core\Services;

use Illuminate\Support\Carbon;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ tính toán & dời mốc thời gian qua Khung giờ Yên tĩnh
 * (`QuietHoursCalculator`) đặt tại `Modules/Core` (Tầng 0) để dùng chung
 * cho `AiWorkflow`, `OmniInbox`, `Center Agent` và `SocialPublisher`.
 * =====================================================================
 *
 * Mặc định tự né khung giờ đêm `22:00 – 08:00` (theo múi giờ cấu hình,
 * mặc định `Asia/Ho_Chi_Minh`) và dời sang `08:05` sáng hôm sau, bảo toàn
 * nguyên múi giờ gốc của đối tượng `Carbon` đầu vào (ví dụ `UTC` khi lưu DB).
 * =====================================================================
 */
class QuietHoursCalculator
{
    /**
     * Cộng `$delaySeconds` vào mốc `$from` rồi dời khỏi khung giờ yên tĩnh (nếu trúng).
     *
     * @param  array<string, mixed>  $options
     */
    public function scheduleAfterDelay(Carbon $from, int $delaySeconds, array $options = []): Carbon
    {
        $candidate = $from->copy()->addSeconds(max(1, $delaySeconds));

        return $this->adjust($candidate, $options);
    }

    /**
     * Kiểm tra một thời điểm có đang nằm trong khung giờ yên tĩnh hay không.
     *
     * @param  array<string, mixed>  $options
     */
    public function isWithinQuietHours(Carbon $moment, array $options = []): bool
    {
        if (! (bool) ($options['enabled'] ?? true)) {
            return false;
        }

        $timezone = (string) ($options['timezone'] ?? 'Asia/Ho_Chi_Minh');
        [$startH, $startM] = $this->parseHourMinute((string) ($options['start'] ?? '22:00'), 22, 0);
        [$endH, $endM] = $this->parseHourMinute((string) ($options['end'] ?? '08:00'), 8, 0);

        $local = $moment->copy()->setTimezone($timezone);
        $currentMin = ((int) $local->hour * 60) + (int) $local->minute;
        $startMin = ($startH * 60) + $startM;
        $endMin = ($endH * 60) + $endM;

        if ($startMin === $endMin) {
            return false;
        }

        // Khung giờ vắt qua nửa đêm (ví dụ 22:00 -> 08:00 sáng hôm sau).
        if ($startMin > $endMin) {
            return $currentMin >= $startMin || $currentMin < $endMin;
        }

        // Khung giờ trong cùng 1 ngày (ví dụ nghỉ trưa 12:00 -> 13:30).
        return $currentMin >= $startMin && $currentMin < $endMin;
    }

    /**
     * Điều chỉnh `$candidate` sang mốc `resume_after` gần nhất nếu rơi vào khung giờ yên tĩnh.
     *
     * @param  array<string, mixed>  $options
     */
    public function adjust(Carbon $candidate, array $options = []): Carbon
    {
        if (! (bool) ($options['enabled'] ?? true)) {
            return $candidate->copy();
        }

        $originalTz = $candidate->getTimezone();
        $timezone = (string) ($options['timezone'] ?? 'Asia/Ho_Chi_Minh');

        [$startH, $startM] = $this->parseHourMinute((string) ($options['start'] ?? '22:00'), 22, 0);
        [$endH, $endM] = $this->parseHourMinute((string) ($options['end'] ?? '08:00'), 8, 0);
        [$resumeH, $resumeM] = $this->parseHourMinute(
            (string) ($options['resume_after'] ?? '08:05'),
            $endH,
            min(59, $endM + 5),
        );

        $local = $candidate->copy()->setTimezone($timezone);
        $currentMin = ((int) $local->hour * 60) + (int) $local->minute;
        $startMin = ($startH * 60) + $startM;
        $endMin = ($endH * 60) + $endM;

        if ($startMin === $endMin) {
            return $candidate->copy();
        }

        if ($startMin > $endMin) {
            if ($currentMin >= $startMin) {
                return $local->copy()
                    ->addDay()
                    ->setTime($resumeH, $resumeM, 0)
                    ->setTimezone($originalTz);
            }

            if ($currentMin < $endMin) {
                return $local->copy()
                    ->setTime($resumeH, $resumeM, 0)
                    ->setTimezone($originalTz);
            }

            return $candidate->copy();
        }

        if ($currentMin >= $startMin && $currentMin < $endMin) {
            return $local->copy()
                ->setTime($resumeH, $resumeM, 0)
                ->setTimezone($originalTz);
        }

        return $candidate->copy();
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseHourMinute(string $raw, int $defaultH, int $defaultM): array
    {
        if (preg_match('/^\s*(\d{1,2}):(\d{2})\s*$/', $raw, $m) === 1) {
            $h = max(0, min(23, (int) $m[1]));
            $min = max(0, min(59, (int) $m[2]));

            return [$h, $min];
        }

        return [$defaultH, $defaultM];
    }
}
