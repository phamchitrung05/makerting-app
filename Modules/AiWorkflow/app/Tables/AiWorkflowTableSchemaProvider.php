<?php

namespace Modules\AiWorkflow\Tables;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Modules\AiWorkflow\Enums\WorkflowStatus;
use Modules\Core\Contracts\TableSchemaContract;
use Modules\Core\Contracts\WorkflowTriggerRegistryContract;
use Modules\Core\Services\TableFilterApplier;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Bộ lọc & Cột hiển thị chuẩn Core cho màn hình
 * `AiWorkflowList` (`scope = 'ai_workflow'`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - scope()              : trả khóa `'ai_workflow'`.
 * - requiredPermission() : yêu cầu quyền `'workflow.view'`.
 * - filters()            : bộ lọc theo phạm vi module, loại trigger, trạng thái, bật/tắt, ngày tạo.
 * - columns()            : cấu hình cột hiển thị mặc định & cột khóa cho bảng danh sách.
 * - applyFilters()       : áp điều kiện lọc an toàn qua `TableFilterApplier`.
 * =====================================================================
 */
class AiWorkflowTableSchemaProvider implements TableSchemaContract
{
    /**
     * @var array<string, string>
     */
    public const MODULE_SCOPE_LABELS = [
        'omni_inbox'    => 'OmniInbox (Tư vấn Chat)',
        'order'         => 'Đơn hàng & Báo giá',
        'content'       => 'Chiến dịch Nội dung',
        'blog'          => 'Blog & SEO',
        'social'        => 'Mạng xã hội',
        'video'         => 'Video Studio',
        'writing_style' => 'DNA Văn phong',
        'visual_style'  => 'DNA Hình ảnh',
        'youtube'       => 'YouTube Intelligence',
        'general'       => 'Đa năng (Chung)',
    ];

    public function scope(): string
    {
        return 'ai_workflow';
    }

    public function requiredPermission(): ?string
    {
        return 'workflow.view';
    }

    public function filters(): array
    {
        $scopeOptions = [];
        foreach (self::MODULE_SCOPE_LABELS as $value => $title) {
            $scopeOptions[] = ['title' => $title, 'value' => $value];
        }

        return [
            [
                'key'         => 'module_scope',
                'label'       => 'Phạm vi Module',
                'type'        => 'select',
                'placeholder' => 'Tất cả phạm vi',
                'options'     => $scopeOptions,
            ],
            [
                'key'         => 'trigger_type',
                'label'       => 'Nguồn kích hoạt',
                'type'        => 'select',
                'placeholder' => 'Tất cả nguồn',
                'options'     => $this->resolveTriggerOptions(),
            ],
            [
                'key'         => 'status',
                'label'       => 'Trạng thái xuất bản',
                'type'        => 'select',
                'placeholder' => 'Tất cả trạng thái',
                'options'     => array_map(
                    static fn (array $opt): array => ['title' => $opt['label'], 'value' => $opt['value']],
                    WorkflowStatus::options(),
                ),
            ],
            [
                'key'         => 'is_active',
                'label'       => 'Trạng thái bật/tắt',
                'type'        => 'boolean',
                'placeholder' => 'Tất cả',
                'options'     => [
                    ['title' => 'Đang bật', 'value' => '1'],
                    ['title' => 'Tạm tắt', 'value' => '0'],
                ],
            ],
            [
                'key'   => 'created_from',
                'label' => 'Từ ngày',
                'type'  => 'date',
            ],
            [
                'key'   => 'created_to',
                'label' => 'Đến ngày',
                'type'  => 'date',
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'title' => 'Quy trình & Mã', 'sortable' => true, 'default_visible' => true, 'locked' => true],
            ['key' => 'module_scope', 'title' => 'Phạm vi', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'trigger_type', 'title' => 'Nguồn kích hoạt', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'schedule_summary', 'title' => 'Lịch chạy', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'graph_summary', 'title' => 'Cấu trúc Sơ đồ', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'status', 'title' => 'Xuất bản', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'waiting_runs_count', 'title' => 'Phiên đang chờ', 'sortable' => true, 'align' => 'center', 'default_visible' => true, 'locked' => false],
            ['key' => 'is_active', 'title' => 'Kích hoạt', 'sortable' => true, 'align' => 'center', 'default_visible' => true, 'locked' => false],
            ['key' => 'updated_at', 'title' => 'Cập nhật gần nhất', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'actions', 'title' => 'Thao tác', 'sortable' => false, 'align' => 'end', 'default_visible' => true, 'locked' => true],
        ];
    }

    public function applyFilters(Builder $query, Request $request): Builder
    {
        return TableFilterApplier::apply($query, $request, [
            ['key' => 'module_scope', 'column' => 'module_scope', 'operator' => 'eq'],
            ['key' => 'trigger_type', 'column' => 'trigger_type', 'operator' => 'eq'],
            ['key' => 'status', 'column' => 'status', 'operator' => 'eq'],
            ['key' => 'is_active', 'column' => 'is_active', 'operator' => 'boolean'],
            ['key' => 'created_from', 'column' => 'created_at', 'operator' => 'date_gte'],
            ['key' => 'created_to', 'column' => 'created_at', 'operator' => 'date_lte'],
        ]);
    }

    /**
     * @return list<array{title: string, value: string}>
     */
    private function resolveTriggerOptions(): array
    {
        if (interface_exists(WorkflowTriggerRegistryContract::class) && app()->bound(WorkflowTriggerRegistryContract::class)) {
            $triggers = app(WorkflowTriggerRegistryContract::class)->all();
            if ($triggers !== []) {
                return array_values(array_map(
                    static fn (array $item): array => [
                        'title' => (string) ($item['label'] ?? $item['type'] ?? ''),
                        'value' => (string) ($item['type'] ?? ''),
                    ],
                    $triggers,
                ));
            }
        }

        return [
            ['title' => 'Tin nhắn Inbox mới', 'value' => 'inbox_message'],
            ['title' => 'Chạy theo lịch', 'value' => 'schedule_cron'],
            ['title' => 'Sự kiện hệ thống', 'value' => 'domain_event'],
            ['title' => 'Chạy thủ công / Sandbox', 'value' => 'manual'],
        ];
    }
}
