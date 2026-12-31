<?php

namespace Modules\AiWorkflow\Services\Schedule;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Enums\WorkflowScheduleSlotStatus;
use Modules\AiWorkflow\Models\AiWorkflowScheduleSlot;
use Modules\Core\Contracts\OwnerRoomMessengerContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chạy một lượt theo lịch và gửi kết quả vào phòng Điều hành.
 * =====================================================================
 *
 * - Lỗi AI tạm thời hoặc phòng đang bận: ném lại để job thử lại.
 * - Lỗi khác: không thử lại, vì có thể đã gửi tin rồi; ghi lỗi và báo vào
 *   phòng đúng một dòng.
 * - Bước AI Agent chỉ được dùng công cụ đọc (`read_only_tools`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - run(): chạy lượt.
 * - fail(): ghi lỗi và báo vào phòng.
 * =====================================================================
 */
class ScheduledWorkflowExecutor
{
    public const CHANNEL_TYPE = 'executive_room';

    public function __construct(
        private readonly WorkflowDispatcherContract $dispatcher,
        private readonly WorkflowScheduleReader $reader,
    ) {}

    /**
     * CHỨC NĂNG: Chạy một lượt đang chờ.
     * INPUT: int $slotId. OUTPUT: void.
     * SIDE EFFECT: chạy quy trình, có thể gửi tin vào phòng Điều hành, cập nhật lượt.
     * EXCEPTION: `AiGatewayException` tạm thời hoặc `LockTimeoutException` để job thử lại.
     */
    public function run(int $slotId): void
    {
        $claimed = AiWorkflowScheduleSlot::query()
            ->whereKey($slotId)
            ->whereIn('status', [WorkflowScheduleSlotStatus::Pending->value, WorkflowScheduleSlotStatus::Retrying->value])
            ->update(['status' => WorkflowScheduleSlotStatus::Running->value, 'updated_at' => now()]);

        $slot = AiWorkflowScheduleSlot::query()->with('workflow')->find($slotId);
        if ($claimed !== 1) {
            // Lần chạy trước chết giữa chừng: không rõ đã gửi tin chưa nên không chạy lại.
            if ($slot?->status === WorkflowScheduleSlotStatus::Running) {
                $this->fail($slotId, 'Lần chạy trước bị ngắt giữa chừng.');
            }

            return;
        }

        try {
            $this->execute($slot);
        } catch (Throwable $e) {
            if ($e instanceof LockTimeoutException || ($e instanceof AiGatewayException && $e->isTransient())) {
                $slot->update(['status' => WorkflowScheduleSlotStatus::Retrying, 'error' => $e->getMessage()]);

                throw $e;
            }

            report($e);
            $this->fail($slotId, $e->getMessage());
        }
    }

    /**
     * CHỨC NĂNG: Ghi lượt bị lỗi và báo một dòng vào phòng Điều hành (mỗi lượt báo tối đa một lần).
     * INPUT: int $slotId, string $error. SIDE EFFECT: cập nhật lượt, gửi tin.
     */
    public function fail(int $slotId, string $error): void
    {
        $slot = AiWorkflowScheduleSlot::query()->with('workflow')->find($slotId);
        if ($slot === null || $slot->status === WorkflowScheduleSlotStatus::Completed) {
            return;
        }

        $slot->update(['status' => WorkflowScheduleSlotStatus::Failed, 'error' => $error]);

        $firstNotice = AiWorkflowScheduleSlot::query()
            ->whereKey($slotId)
            ->whereNull('notified_at')
            ->update(['notified_at' => now()]) === 1;
        $room = $firstNotice ? $this->resolveRoom($slot) : null;
        if ($room === null) {
            return;
        }

        try {
            app(OwnerRoomMessengerContract::class)->sendToRoom($room['id'], sprintf(
                '"%s" hôm nay chưa chạy được, em sẽ thử lại vào lượt sau.',
                (string) $slot->workflow?->name,
            ));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * CHỨC NĂNG: Chạy quy trình với phòng nhận tin và ghi kết quả.
     * SIDE EFFECT: chạy quy trình, cập nhật lượt.
     */
    private function execute(AiWorkflowScheduleSlot $slot): void
    {
        $workflow = $slot->workflow;
        if ($workflow === null || $workflow->trashed() || ! $workflow->is_active) {
            $slot->update(['status' => WorkflowScheduleSlotStatus::Skipped, 'error' => null]);

            return;
        }

        $room = $this->resolveRoom($slot);
        if ($room === null) {
            $this->fail((int) $slot->id, 'Phòng Điều hành nhận tin không còn dùng được. Chọn lại phòng trên node Kích hoạt.');

            return;
        }

        if ($room['admin_user_id'] === null && $this->reader->hasAgentStep($this->publishedGraph($slot))) {
            $this->fail((int) $slot->id, 'Phòng Điều hành chưa gắn tài khoản Admin đại diện quyền nên AI Agent không tra được dữ liệu.');

            return;
        }

        $result = $this->dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_SCHEDULE_CRON,
            correlationType: self::CHANNEL_TYPE,
            correlationId: $room['id'],
            workflowId: (int) $workflow->id,
            userId: $room['admin_user_id'],
            messageText: sprintf(
                'Tới giờ chạy "%s" (%s).',
                $workflow->name,
                $slot->slot_at->copy()->setTimezone(WorkflowScheduleConfig::TIMEZONE)->format('H:i d/m/Y'),
            ),
            payload: [
                'read_only_tools'   => true,
                'context_variables' => ['executive_room_id' => $room['id']],
            ],
        ));

        $slot->update(['run_id' => $result['run_id'] ?? null]);
        $error = $this->resultError($result);
        if ($error !== null) {
            $this->fail((int) $slot->id, $error);

            return;
        }

        $slot->update(['status' => WorkflowScheduleSlotStatus::Completed, 'error' => null]);
    }

    /**
     * CHỨC NĂNG: Rút lỗi từ kết quả chạy. OUTPUT: ?string (`null` khi chạy xong).
     *
     * @param  array<string, mixed>  $result
     */
    private function resultError(array $result): ?string
    {
        if (($result['status'] ?? null) !== WorkflowRunStatus::Completed->value) {
            return (string) (($result['last_error'] ?? null) ?: 'Quy trình dừng ở trạng thái ' . ($result['status'] ?? 'không rõ') . '.');
        }

        foreach ($result['replies'] ?? [] as $reply) {
            if (($reply['mode'] ?? null) === 'skipped') {
                return 'Không gửi được tin vào phòng (lý do: ' . ($reply['reason'] ?? 'không rõ') . ').';
            }
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Tìm phòng nhận tin: phòng đã chọn trên node, hoặc phòng Điều hành mới nhất khi để trống.
     *
     * @return array{id: int, label: string, channel_name: ?string, admin_user_id: ?int}|null
     */
    private function resolveRoom(AiWorkflowScheduleSlot $slot): ?array
    {
        if (! app()->bound(OwnerRoomMessengerContract::class)) {
            return null;
        }

        $rooms = app(OwnerRoomMessengerContract::class)->listRooms();
        $roomId = $this->reader->configFromGraph($this->publishedGraph($slot))?->roomId;
        if ($roomId === null) {
            return $rooms[0] ?? null;
        }

        return collect($rooms)->firstWhere('id', $roomId);
    }

    /**
     * CHỨC NĂNG: Sơ đồ của phiên bản đang xuất bản.
     *
     * @return array<string, mixed>|null
     */
    private function publishedGraph(AiWorkflowScheduleSlot $slot): ?array
    {
        return $this->reader->publishedVersions([(int) $slot->workflow_id])->first()?->graph_json;
    }
}
