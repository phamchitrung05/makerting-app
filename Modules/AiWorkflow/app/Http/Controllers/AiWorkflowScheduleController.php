<?php

namespace Modules\AiWorkflow\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\AiWorkflow\Services\Schedule\WorkflowScheduleCalculator;
use Modules\AiWorkflow\Services\Schedule\WorkflowScheduleConfig;
use Modules\Core\Contracts\OwnerRoomMessengerContract;
use Modules\Core\Http\Responses\BaseResponse;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API phụ trợ cho ô chọn lịch trên node Kích hoạt.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - rooms(): các phòng Điều hành có thể nhận tin.
 * - preview(): kiểm tra lịch đang chọn và tính các lần chạy tới.
 * =====================================================================
 */
class AiWorkflowScheduleController extends Controller
{
    /** CHỨC NĂNG: Danh sách phòng Điều hành hợp lệ. OUTPUT: `{rooms: [...]}`. */
    public function rooms(): JsonResponse
    {
        $rooms = app()->bound(OwnerRoomMessengerContract::class)
            ? app(OwnerRoomMessengerContract::class)->listRooms()
            : [];

        return BaseResponse::success([
            'rooms' => array_map(static fn (array $room): array => [
                'id'           => $room['id'],
                'label'        => $room['label'],
                'channel_name' => $room['channel_name'],
                'has_admin'    => $room['admin_user_id'] !== null,
            ], $rooms),
        ], 'Lấy danh sách phòng Điều hành thành công');
    }

    /**
     * CHỨC NĂNG: Xem trước lịch. INPUT: `schedule` như trên node Kích hoạt.
     * OUTPUT: `{errors, label, next_runs}`; lịch chưa đủ thì `errors` có nội dung và `next_runs` rỗng.
     */
    public function preview(Request $request, WorkflowScheduleCalculator $calculator): JsonResponse
    {
        $data = ['schedule' => $request->input('schedule')];
        $config = WorkflowScheduleConfig::fromTriggerData($data);
        $nextRuns = [];

        if ($config !== null) {
            $cursor = now();
            for ($i = 0; $i < 3; $i++) {
                $cursor = $calculator->next($config, $cursor);
                $nextRuns[] = $cursor->toIso8601String();
            }
        }

        return BaseResponse::success([
            'errors'    => WorkflowScheduleConfig::errors($data),
            'label'     => $config?->label(),
            'next_runs' => $nextRuns,
        ], 'Xem trước lịch chạy thành công');
    }
}
