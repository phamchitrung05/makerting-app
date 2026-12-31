<?php

namespace Modules\AiWorkflow\Services\Schedule;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Modules\AiWorkflow\Enums\WorkflowScheduleSlotStatus;
use Modules\AiWorkflow\Jobs\RunScheduledWorkflowJob;
use Modules\AiWorkflow\Models\AiWorkflowScheduleSlot;
use Modules\AiWorkflow\Models\AiWorkflowVersion;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Mỗi phút xét quy trình nào tới giờ, giữ chỗ lượt chạy rồi
 * đưa vào hàng đợi.
 * =====================================================================
 *
 * - Giữ chỗ bằng khóa unique (`workflow_id`, `slot_at`): hai tiến trình cùng
 *   xét thì chỉ một bên đưa được job vào hàng đợi.
 * - Trễ không quá 60 phút thì chạy bù, quá thì ghi `missed`.
 * - Quy trình đang tắt thì ghi `skipped`, để bật lại không chạy bù lượt cũ.
 * - Lượt trước thời điểm xuất bản thì bỏ qua, không ghi gì.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - dispatchDue(): xét mọi quy trình tại một thời điểm.
 * - claim(): giữ chỗ một lượt.
 * - redispatchStuck(): đưa lại lượt đã giữ chỗ nhưng job bị mất.
 * =====================================================================
 */
class WorkflowScheduleDispatcher
{
    public const CATCH_UP_MINUTES = 60;

    /** Lượt `pending` lâu hơn mức này thì coi như job đã mất. */
    private const STUCK_MINUTES = 5;

    public function __construct(
        private readonly WorkflowScheduleReader $reader,
        private readonly WorkflowScheduleCalculator $calculator,
    ) {}

    /**
     * CHỨC NĂNG: Đưa các lượt tới giờ vào hàng đợi.
     * INPUT: ?CarbonInterface $now. OUTPUT: int số job đã đưa vào hàng đợi.
     * SIDE EFFECT: ghi `ai_workflow_schedule_slots`, dispatch `RunScheduledWorkflowJob`.
     */
    public function dispatchDue(?CarbonInterface $now = null): int
    {
        $at = CarbonImmutable::instance($now ?? now())->utc();
        $count = $this->redispatchStuck($at);

        foreach ($this->reader->publishedVersions() as $version) {
            $slotId = $this->claim($version, $at);
            if ($slotId !== null) {
                RunScheduledWorkflowJob::dispatch($slotId);
                $count++;
            }
        }

        return $count;
    }

    /**
     * CHỨC NĂNG: Giữ chỗ lượt gần nhất của một quy trình.
     * OUTPUT: ID lượt cần chạy, `null` khi không có gì để chạy. SIDE EFFECT: thêm một dòng lượt chạy.
     */
    private function claim(AiWorkflowVersion $version, CarbonImmutable $at): ?int
    {
        $config = $this->reader->configFromGraph($version->graph_json);
        if ($config === null) {
            return null;
        }

        $slotAt = $this->calculator->latestDue($config, $at);
        if ($version->published_at !== null && $slotAt->lessThanOrEqualTo($version->published_at)) {
            return null;
        }

        $key = ['workflow_id' => (int) $version->workflow_id, 'slot_at' => $slotAt->toDateTimeString()];
        if (AiWorkflowScheduleSlot::query()->where($key)->exists()) {
            return null;
        }

        $status = match (true) {
            ! $version->workflow->is_active                           => WorkflowScheduleSlotStatus::Skipped,
            $slotAt->addMinutes(self::CATCH_UP_MINUTES)->lessThan($at) => WorkflowScheduleSlotStatus::Missed,
            default                                                   => WorkflowScheduleSlotStatus::Pending,
        };

        $inserted = AiWorkflowScheduleSlot::query()->insertOrIgnore($key + [
            'status'     => $status->value,
            'created_at' => $at->toDateTimeString(),
            'updated_at' => $at->toDateTimeString(),
        ]);

        if ($inserted !== 1 || $status !== WorkflowScheduleSlotStatus::Pending) {
            return null;
        }

        return (int) AiWorkflowScheduleSlot::query()->where($key)->value('id');
    }

    /**
     * CHỨC NĂNG: Đưa lại lượt đã giữ chỗ mà job không tới được hàng đợi (vd tiến trình chết ngay sau khi ghi).
     * Job có khóa unique nên lượt còn nằm trong hàng đợi sẽ không bị đưa hai lần.
     * Kẹt tới quá giờ chạy bù thì ghi `missed`, không gửi báo cáo muộn.
     */
    private function redispatchStuck(CarbonImmutable $at): int
    {
        $stuck = AiWorkflowScheduleSlot::query()
            ->where('status', WorkflowScheduleSlotStatus::Pending->value)
            ->where('updated_at', '<=', $at->subMinutes(self::STUCK_MINUTES)->toDateTimeString());

        (clone $stuck)
            ->where('slot_at', '<', $at->subMinutes(self::CATCH_UP_MINUTES)->toDateTimeString())
            ->update(['status' => WorkflowScheduleSlotStatus::Missed->value]);

        $ids = $stuck
            ->orderBy('id')
            ->limit(50)
            ->pluck('id');

        foreach ($ids as $id) {
            RunScheduledWorkflowJob::dispatch((int) $id);
        }

        return $ids->count();
    }
}
