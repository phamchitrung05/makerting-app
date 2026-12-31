<?php

namespace Modules\AiWorkflow\Services\Schedule;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tính lượt chạy gần nhất đã tới giờ và lượt kế tiếp của
 * một lịch. Tính theo giờ Việt Nam, trả về mốc UTC.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - latestDue(): lượt gần nhất có giờ <= hiện tại.
 * - next(): lượt đầu tiên có giờ > hiện tại.
 * =====================================================================
 */
class WorkflowScheduleCalculator
{
    /** Hai lượt liên tiếp của lịch theo tháng cách nhau tối đa 31 ngày. */
    private const SEARCH_DAYS = 32;

    /** CHỨC NĂNG: Lượt gần nhất đã tới giờ. INPUT: lịch, thời điểm. OUTPUT: CarbonImmutable UTC. */
    public function latestDue(WorkflowScheduleConfig $config, CarbonInterface $now): CarbonImmutable
    {
        return $this->search($config, $now, -1, static fn (CarbonImmutable $slot, CarbonImmutable $at): bool => $slot->lessThanOrEqualTo($at));
    }

    /** CHỨC NĂNG: Lượt kế tiếp sau thời điểm đang xét. INPUT: lịch, thời điểm. OUTPUT: CarbonImmutable UTC. */
    public function next(WorkflowScheduleConfig $config, CarbonInterface $now): CarbonImmutable
    {
        return $this->search($config, $now, 1, static fn (CarbonImmutable $slot, CarbonImmutable $at): bool => $slot->greaterThan($at));
    }

    /**
     * CHỨC NĂNG: Dò từng ngày theo hướng `$step` tới lượt đầu tiên thỏa điều kiện.
     *
     * @param  callable(CarbonImmutable, CarbonImmutable): bool  $accept
     */
    private function search(WorkflowScheduleConfig $config, CarbonInterface $now, int $step, callable $accept): CarbonImmutable
    {
        $at = CarbonImmutable::instance($now)->setTimezone(WorkflowScheduleConfig::TIMEZONE);
        $today = $at->startOfDay();

        for ($offset = 0; $offset <= self::SEARCH_DAYS; $offset++) {
            $day = $today->addDays($offset * $step);
            if (! $this->matchesDay($config, $day)) {
                continue;
            }

            $slot = $day->setTime($config->hour, $config->minute);
            if ($accept($slot, $at)) {
                return $slot->utc();
            }
        }

        // Không thể xảy ra với cấu hình đã qua `WorkflowScheduleConfig::errors()`.
        throw new \LogicException('Không tính được lượt chạy từ cấu hình lịch.');
    }

    /** CHỨC NĂNG: Ngày này có thuộc lịch không. Tháng thiếu ngày thì lấy ngày cuối tháng. */
    private function matchesDay(WorkflowScheduleConfig $config, CarbonImmutable $day): bool
    {
        return match ($config->frequency) {
            WorkflowScheduleConfig::WEEKLY  => in_array($day->dayOfWeekIso, $config->weekdays, true),
            WorkflowScheduleConfig::MONTHLY => $day->day === min($config->monthDay, $day->daysInMonth),
            default                         => true,
        };
    }
}
