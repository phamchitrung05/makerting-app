<?php

namespace Modules\TaskCenter\Ai\Entities;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu đọc `task_run` trong TaskCenter
 * cho Universal Data Query Tool (`studio.query_data`).
 * =====================================================================
 *
 * Giúp Center Agent / Agent quản trị theo dõi tình trạng các tác vụ nền
 * (AI Tự học, Escalate OmniInbox, sinh ảnh mockup, video/blog jobs), đặc biệt
 * lọc nhanh các tiến trình đang chạy hoặc bị lỗi (`failed`) mà không lộ raw
 * payload nhạy cảm.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - entity() / module() / label() / description() / requiredPermission(): metadata & quyền `task-center.view`.
 * - allowedFields() / defaultFields() / allowedFilters() / allowedIncludes() / allowedSorts(): schema đọc.
 * - executeQuery(QueryEntityRequestDto): thực thi truy vấn `SystemTaskRun`.
 * - applyFilters() / applySort() / mapRow(): lọc, sắp xếp và chuẩn hóa dữ liệu tiến trình.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `QueryEntityRequestDto` từ `StudioDataQueryExecutor`.
 * - OUTPUT: Danh sách bản ghi `SystemTaskRun` đã chuẩn hóa `list<array<string, mixed>>`.
 * =====================================================================
 */
class TaskRunQueryEntity implements QueryableEntityContract
{
    public const ENTITY_KEY = 'task_run';

    /** CHỨC NĂNG: Trả khóa entity 'task_run'. INPUT: không. OUTPUT: string. */
    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    /** CHỨC NĂNG: Trả slug module sở hữu 'taskcenter'. INPUT: không. OUTPUT: string. */
    public function module(): string
    {
        return 'taskcenter';
    }

    /** CHỨC NĂNG: Trả nhãn hiển thị tiếng Việt trên AI Agent Studio. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Tiến trình nền (TaskCenter)';
    }

    /** CHỨC NĂNG: Trả mô tả ngắn phạm vi đọc nhật ký tiến trình AI & tác vụ nền. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Theo dõi các tiến trình nền toàn hệ thống (AI Tự học, Cảnh báo nhân viên, sinh ảnh, xử lý nội dung): xem tiến trình đang chạy, hàng đợi hoặc lỗi (truyền UUID vào `code` để xem chi tiết).';
    }

    /** CHỨC NĂNG: Trả quyền Spatie bắt buộc (`task-center.view`). INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'task-center.view';
    }

    /**
     * CHỨC NĂNG: Khai báo tập trường an toàn của tiến trình nền.
     *
     * @return array<string, string>
     */
    public function allowedFields(): array
    {
        return [
            'id'            => 'UUID tiến trình',
            'module'        => 'Module phát sinh (omni_inbox, visual_style, ai_agent_studio...)',
            'task_type'     => 'Loại tác vụ (ai_learning, escalation, generate_mockup...)',
            'title'         => 'Tiêu đề tác vụ',
            'status'        => 'Trạng thái (queued, running, completed, partial, failed, cancelled)',
            'progress'      => 'Phần trăm hoàn thành (0..100)',
            'taskable_type' => 'Loại đối tượng gốc (inbox_conversation...)',
            'taskable_id'   => 'ID đối tượng gốc',
            'initiated_by'  => 'ID user khởi tạo tác vụ',
            'error_code'    => 'Mã lỗi (nếu thất bại)',
            'error_message' => 'Thông báo lỗi chi tiết (nếu thất bại)',
            'last_message'  => 'Thông điệp tiến độ mới nhất từ meta',
            'customer_name' => 'Tên khách hàng liên quan (nếu có trong meta)',
            'started_at'    => 'Thời điểm bắt đầu chạy (ISO 8601)',
            'completed_at'  => 'Thời điểm kết thúc (ISO 8601)',
            'created_at'    => 'Thời điểm đưa vào hàng đợi (ISO 8601)',
        ];
    }

    /**
     * CHỨC NĂNG: Bộ trường mặc định khi AI không truyền `fields`.
     *
     * @return list<string>
     */
    public function defaultFields(): array
    {
        return [
            'id',
            'module',
            'task_type',
            'title',
            'status',
            'progress',
            'customer_name',
            'error_code',
            'error_message',
            'last_message',
            'created_at',
        ];
    }

    /**
     * CHỨC NĂNG: Bộ lọc hợp lệ cho tiến trình nền.
     *
     * @return array<string, string>
     */
    public function allowedFilters(): array
    {
        return [
            'module'      => 'Lọc theo module: omni_inbox, visual_style, ai_agent_studio...',
            'task_type'   => 'Lọc theo loại tác vụ: ai_learning, escalation...',
            'status'      => 'Lọc theo trạng thái: queued, running, completed, partial, failed, cancelled',
            'taskable_id' => 'Lọc các task gắn với ID đối tượng cụ thể (vd conversation_id)',
            'failed_only' => 'true = chỉ lấy các tác vụ đang failed hoặc partial',
            'active_only' => 'true = chỉ lấy các tác vụ đang queued hoặc running',
        ];
    }

    /**
     * CHỨC NĂNG: Không có relation include bổ sung.
     *
     * @return array<string, string>
     */
    public function allowedIncludes(): array
    {
        return [];
    }

    /**
     * CHỨC NĂNG: Danh sách cột được phép sắp xếp.
     *
     * @return list<string>
     */
    public function allowedSorts(): array
    {
        return ['created_at', 'started_at', 'completed_at', 'progress'];
    }

    /**
     * CHỨC NĂNG: Thực thi truy vấn tiến trình nền từ `system_task_runs`.
     *
     * @return list<array<string, mixed>>
     */
    public function executeQuery(QueryEntityRequestDto $request): array
    {
        $query = SystemTaskRun::query();

        if ($request->code !== null && trim($request->code) !== '') {
            $code = trim($request->code);
            $query->where(static function (Builder $sub) use ($code): void {
                $sub->where('id', $code)->orWhere('dedupe_key', $code);
            });
        } else {
            $this->applyFilters($query, $request);
        }

        $this->applySort($query, $request->sort);

        return $query
            ->limit(max(1, $request->limit))
            ->get()
            ->map(fn (SystemTaskRun $task): array => $this->mapRow($task, $request))
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Áp dụng tìm kiếm từ khóa và các bộ lọc trạng thái/module cho `SystemTaskRun`.
     */
    protected function applyFilters(Builder $query, QueryEntityRequestDto $request): void
    {
        if ($request->keyword !== null && trim($request->keyword) !== '') {
            $kw = trim($request->keyword);
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $kw);
            $like = "%{$escaped}%";
            $query->where(static function (Builder $sub) use ($like, $kw): void {
                $sub->where('id', $kw)
                    ->orWhere('title', 'like', $like)
                    ->orWhere('error_message', 'like', $like)
                    ->orWhere('task_type', 'like', $like);
            });
        }

        foreach (['module', 'task_type', 'status', 'taskable_id'] as $field) {
            if (($val = trim((string) $request->filter($field, ''))) !== '') {
                $query->where($field, $val);
            }
        }

        if (filter_var($request->filter('failed_only', false), FILTER_VALIDATE_BOOLEAN)) {
            $query->whereIn('status', [SystemTaskRun::STATUS_FAILED, SystemTaskRun::STATUS_PARTIAL]);
        }

        if (filter_var($request->filter('active_only', false), FILTER_VALIDATE_BOOLEAN)) {
            $query->active();
        }
    }

    /**
     * CHỨC NĂNG: Sắp xếp danh sách tiến trình (mặc định mới nhất trước).
     */
    protected function applySort(Builder $query, ?string $sort): void
    {
        if ($sort === null || trim($sort) === '') {
            $query->orderByDesc('created_at');

            return;
        }

        $desc = str_starts_with($sort, '-');
        $col = ltrim($sort, '-');
        $query->orderBy($col, $desc ? 'desc' : 'asc');
    }

    /**
     * CHỨC NĂNG: Ánh xạ bản ghi `SystemTaskRun` sang mảng trường được chọn.
     *
     * @return array<string, mixed>
     */
    protected function mapRow(SystemTaskRun $task, QueryEntityRequestDto $request): array
    {
        $fields = array_flip($request->fields);
        $meta = is_array($task->meta_json) ? $task->meta_json : [];

        $all = [
            'id'            => (string) $task->id,
            'module'        => (string) $task->module,
            'task_type'     => (string) $task->task_type,
            'title'         => (string) $task->title,
            'status'        => (string) $task->status,
            'progress'      => (int) ($task->progress ?? 0),
            'taskable_type' => $task->taskable_type,
            'taskable_id'   => $task->taskable_id,
            'initiated_by'  => $task->initiated_by ? (int) $task->initiated_by : null,
            'error_code'    => $task->error_code,
            'error_message' => $task->error_message,
            'last_message'  => $meta['last_message'] ?? null,
            'customer_name' => $meta['customer_name'] ?? null,
            'started_at'    => $task->started_at?->toIso8601String(),
            'completed_at'  => $task->completed_at?->toIso8601String(),
            'created_at'    => $task->created_at?->toIso8601String(),
        ];

        $row = [];
        foreach ($all as $key => $val) {
            if (isset($fields[$key])) {
                $row[$key] = $val;
            }
        }

        return $row;
    }
}
