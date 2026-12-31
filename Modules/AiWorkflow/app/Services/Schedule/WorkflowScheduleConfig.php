<?php

namespace Modules\AiWorkflow\Services\Schedule;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình lịch của node Trigger (`node.data.schedule`),
 * đã kiểm tra và chuẩn hóa. Giờ luôn hiểu theo giờ Việt Nam.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - fromTriggerData(): đọc từ dữ liệu node, `null` khi chưa hợp lệ.
 * - errors(): danh sách lỗi tiếng Việt để hiện trên node.
 * - label(): mô tả ngắn, vd "Thứ 2, Thứ 6 lúc 08:00".
 * =====================================================================
 */
final readonly class WorkflowScheduleConfig
{
    public const TIMEZONE = 'Asia/Ho_Chi_Minh';

    public const DAILY = 'daily';

    public const WEEKLY = 'weekly';

    public const MONTHLY = 'monthly';

    /**
     * @param  list<int>  $weekdays  1 = Thứ 2 ... 7 = Chủ nhật
     */
    private function __construct(
        public string $frequency,
        public int $hour,
        public int $minute,
        public array $weekdays,
        public int $monthDay,
        public ?int $roomId,
    ) {}

    /**
     * CHỨC NĂNG: Dựng cấu hình từ dữ liệu node Trigger.
     * INPUT: array $data (có `schedule`, `room_id`). OUTPUT: ?self (`null` khi còn lỗi).
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromTriggerData(array $data): ?self
    {
        if (self::errors($data) !== []) {
            return null;
        }

        $schedule = $data['schedule'];
        [$hour, $minute] = array_map('intval', explode(':', (string) $schedule['time']));
        $roomId = (int) ($data['room_id'] ?? 0);

        return new self(
            frequency: (string) $schedule['frequency'],
            hour: $hour,
            minute: $minute,
            weekdays: self::weekdays($schedule),
            monthDay: (int) ($schedule['month_day'] ?? 1),
            roomId: $roomId > 0 ? $roomId : null,
        );
    }

    /**
     * CHỨC NĂNG: Kiểm tra cấu hình lịch. INPUT: dữ liệu node Trigger. OUTPUT: list<string> lỗi.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public static function errors(array $data): array
    {
        $schedule = is_array($data['schedule'] ?? null) ? $data['schedule'] : [];
        $frequency = $schedule['frequency'] ?? null;
        $errors = [];

        if (! in_array($frequency, [self::DAILY, self::WEEKLY, self::MONTHLY], true)) {
            $errors[] = 'Chưa chọn tần suất chạy (hằng ngày, theo thứ hoặc theo ngày trong tháng).';
        }

        if (! is_string($schedule['time'] ?? null) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $schedule['time']) !== 1) {
            $errors[] = 'Chưa chọn giờ chạy (HH:mm).';
        }

        if ($frequency === self::WEEKLY && self::weekdays($schedule) === []) {
            $errors[] = 'Chưa chọn thứ nào trong tuần.';
        }

        if ($frequency === self::MONTHLY) {
            $day = filter_var($schedule['month_day'] ?? null, FILTER_VALIDATE_INT);
            if ($day === false || $day < 1 || $day > 31) {
                $errors[] = 'Ngày trong tháng phải từ 1 đến 31.';
            }
        }

        return $errors;
    }

    /** CHỨC NĂNG: Mô tả lịch bằng tiếng Việt cho giao diện. OUTPUT: string. */
    public function label(): string
    {
        $when = match ($this->frequency) {
            self::WEEKLY  => implode(', ', array_map(
                static fn (int $day): string => $day === 7 ? 'Chủ nhật' : 'Thứ ' . ($day + 1),
                $this->weekdays,
            )),
            self::MONTHLY => 'Ngày ' . $this->monthDay . ' hằng tháng',
            default       => 'Hằng ngày',
        };

        return sprintf('%s lúc %02d:%02d', $when, $this->hour, $this->minute);
    }

    /**
     * CHỨC NĂNG: Lọc danh sách thứ hợp lệ (1-7), bỏ trùng và sắp tăng dần.
     *
     * @param  array<string, mixed>  $schedule
     * @return list<int>
     */
    private static function weekdays(array $schedule): array
    {
        $raw = is_array($schedule['weekdays'] ?? null) ? $schedule['weekdays'] : [];
        $days = array_filter(
            array_map(static fn (mixed $day): int => is_numeric($day) ? (int) $day : 0, $raw),
            static fn (int $day): bool => $day >= 1 && $day <= 7,
        );
        $days = array_values(array_unique($days));
        sort($days);

        return $days;
    }
}
