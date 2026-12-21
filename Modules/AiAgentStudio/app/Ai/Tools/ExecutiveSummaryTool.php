<?php

namespace Modules\AiAgentStudio\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\AiAgentStudio\Services\Report\ExecutiveSummaryExecutor;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;
use Modules\Core\Contracts\StudioToolContract;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `studio.executive_summary` tổng hợp số liệu báo cáo
 * (`COUNT` / `SUM`) đa module cho Center Agent / Chủ shop theo yêu cầu.
 * =====================================================================
 *
 * Chỉ chạy khi được Agent chủ động gọi (khi chủ shop hỏi về doanh thu,
 * đơn tồn, công nợ, đơn trễ hẹn, số ô chat cần xử lý, job lỗi hoặc chi phí AI).
 * Tuyệt đối không kéo từng dòng dữ liệu qua LLM mà tính toán trực tiếp ở SQL
 * của từng module thông qua `ReportMetricRegistryContract`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(?ExecutiveSummaryExecutor): inject bộ thực thi báo cáo.
 * - key() / module() / label() / description() / requiredPermission(): metadata tool Studio.
 * - toSdkTool(AgentExecutionContextContract): bọc thành Tool Laravel AI SDK kèm JSON Schema.
 * - execute(array, AgentExecutionContextContract): gọi executor và trả JSON UTF-8.
 * - resolveExecutor(): phân giải `ExecutiveSummaryExecutor` từ Container.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Tham số `domains`, `from`, `to` và `AgentExecutionContextContract`.
 * - OUTPUT: Chuỗi JSON `{ok, range, sections}` cho LLM tổng hợp báo cáo.
 * =====================================================================
 */
class ExecutiveSummaryTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'studio.executive_summary';

    public function __construct(
        protected readonly ?ExecutiveSummaryExecutor $executor = null,
    ) {}

    /** CHỨC NĂNG: Trả khóa định danh duy nhất `studio.executive_summary`. */
    public function key(): string
    {
        return self::KEY;
    }

    /** CHỨC NĂNG: Trả slug module sở hữu (`aiagentstudio`). */
    public function module(): string
    {
        return 'aiagentstudio';
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt hiển thị trên AI Agent Studio. */
    public function label(): string
    {
        return 'Báo cáo Tổng hợp Đa Module (COUNT/SUM)';
    }

    /** CHỨC NĂNG: Trả mô tả chi tiết cho Agent hiểu khi nào và cách gọi báo cáo. */
    public function description(): string
    {
        return 'Tính tổng hợp COUNT/SUM nhanh cho chủ shop (chỉ gọi khi chủ shop hỏi): doanh thu, đơn tồn, công nợ, đơn trễ hẹn giao (`order`), ô chat chờ hỗ trợ/chưa đọc theo kênh (`omni_inbox`), job lỗi/chi phí AI (`task_center`), khách hàng (`customer`).';
    }

    /**
     * CHỨC NĂNG: Quyền mức tool để null vì `ExecutiveSummaryExecutor` kiểm tra quyền Spatie
     * chi tiết trên từng `ReportMetricProviderContract`.
     */
    public function requiredPermission(): ?string
    {
        return null;
    }

    /** CHỨC NĂNG: Phân loại tool dùng chung (`generic`). INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_GENERIC;
    }

    /** CHỨC NĂNG: Mức tác động chỉ đọc (`read`). INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_READ;
    }

    /**
     * CHỨC NĂNG: Tạo wrapper Tool tương thích Laravel AI SDK kèm JSON Schema gọn nhẹ.
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected ExecutiveSummaryTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'domains' => $schema->array()
                        ->items($schema->string())
                        ->description('Danh sách domain cần tổng hợp: "order", "omni_inbox", "task_center", "customer" (bỏ trống hoặc ["all"] để lấy tất cả).'),
                    'from' => $schema->string()
                        ->description('Ngày bắt đầu tùy chọn (YYYY-MM-DD), bỏ trống nếu chủ shop hỏi hiện trạng tổng hợp hiện tại.'),
                    'to' => $schema->string()
                        ->description('Ngày kết thúc tùy chọn (YYYY-MM-DD), bỏ trống nếu lấy đến hiện tại.'),
                ];
            }
        };
    }

    /**
     * CHỨC NĂNG: Thực thi yêu cầu tổng hợp số liệu và trả JSON UTF-8.
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        $result = $this->resolveExecutor()->execute($args, $context);

        return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }

    /**
     * CHỨC NĂNG: Phân giải instance `ExecutiveSummaryExecutor` từ DI hoặc Container.
     * INPUT: không. OUTPUT: ExecutiveSummaryExecutor.
     */
    protected function resolveExecutor(): ExecutiveSummaryExecutor
    {
        if ($this->executor !== null) {
            return $this->executor;
        }

        if (app()->bound(ExecutiveSummaryExecutor::class)) {
            return app(ExecutiveSummaryExecutor::class);
        }

        return new ExecutiveSummaryExecutor(app(ReportMetricRegistryContract::class));
    }
}
