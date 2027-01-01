<?php

namespace Modules\Order\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Modules\Order\Services\DebtAlert\OrderDebtAlertService;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Công cụ `order.send_debt_alert` — tổng hợp và gửi tin
 * báo nợ cho chủ shop vào phòng Điều hành (dành cho Workflow).
 * =====================================================================
 *
 * Hỗ trợ chế độ `sandbox_mode` / `shadow_mode` qua biến ngữ cảnh: khi bật
 * chỉ trả nội dung xem trước (`previewAlert`), tuyệt đối không gửi tin
 * và không ghi bảng `order_debt_alerts`. Phòng nhận chỉ lấy từ biến ngữ
 * cảnh `executive_room_id`, không nhận từ tham số của LLM.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận tùy chọn `OrderDebtAlertService`.
 * - key(), module(), label(), description(), requiredPermission(): khai báo metadata `StudioToolContract`.
 * - toolType(), impactLevel(): khai báo phân loại và mức tác động `HasToolMetadataContract`.
 * - toSdkTool(): dựng adapter `Laravel\Ai\Contracts\Tool` kèm schema chỉ có `days`.
 * - execute(): kiểm tra tham số, xử lý sandbox/shadow hoặc gửi tin thật và trả JSON.
 * - service(): lấy instance `OrderDebtAlertService` từ thuộc tính hoặc container.
 * - parseDays(): đọc và kiểm tra tham số `days` trong khoảng 1–365 (mặc định 5).
 * - resolveExecutiveRoomId(): đọc `executive_room_id` dương từ ngữ cảnh.
 * - isTruthyFlag(): chuẩn hóa cờ boolean `sandbox_mode` / `shadow_mode`.
 * - encodeJson(): mã hóa mảng kết quả thành chuỗi JSON UTF-8.
 * - workflowExecutionKind(), workflowCategoryLabel(), workflowFieldsSchema(): loại, nhóm và schema Workflow.
 * - Adapter SDK: __construct(), description(), handle(), schema(): nhận ngữ cảnh, gọi Tool và dựng schema.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): tham số và ngữ cảnh Agent → schema hoặc kết quả nghiệp vụ JSON.
 * =====================================================================
 */
class SendOrderDebtAlertTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    private const DEFAULT_DAYS = 5;

    private const MIN_DAYS = 1;

    private const MAX_DAYS = 365;

    /**
     * CHỨC NĂNG: Khai báo loại thực thi Workflow. INPUT: Không có. OUTPUT: KIND_PHP.
     */
    public function workflowExecutionKind(): string
    {
        return WorkflowCallableToolContract::KIND_PHP;
    }

    /**
     * CHỨC NĂNG: Gom nhóm công cụ trên Workflow. INPUT: Không có. OUTPUT: Nhãn tiếng Việt.
     */
    public function workflowCategoryLabel(): string
    {
        return 'Đơn hàng & Công nợ';
    }

    /**
     * CHỨC NĂNG: Dùng chung tham số cho Workflow và SDK. INPUT: Không có. OUTPUT: Danh sách trường.
     */
    public function workflowFieldsSchema(): array
    {
        return [
            [
                'key' => 'days', 'type' => 'integer', 'label' => 'Số ngày quá hạn tính báo nợ (1-365)', 'default' => 5,
                'description' => 'Số ngày đã trôi qua kể từ ngày giao hàng để tính nợ quá hạn (từ 1 đến 365, mặc định 5).',
            ],
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo công cụ gửi tin báo nợ với dịch vụ tùy chọn.
     * =====================================================================
     * INPUT : ?OrderDebtAlertService $debtAlertService.
     * OUTPUT: instance SendOrderDebtAlertTool.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function __construct(
        protected ?OrderDebtAlertService $debtAlertService = null,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả mã định danh duy nhất của công cụ.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: string `'order.send_debt_alert'`.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function key(): string
    {
        return 'order.send_debt_alert';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả slug module sở hữu công cụ.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: string `'order'`.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function module(): string
    {
        return 'order';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả nhãn hiển thị tiếng Việt trên giao diện chọn công cụ.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: string.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function label(): string
    {
        return 'Gửi báo nợ cho chủ shop';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả mô tả chức năng công cụ cho Admin và LLM.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: string.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function description(): string
    {
        return 'Tổng hợp tối đa 20 đơn hàng đã giao đủ hoặc quá N ngày mà khách chưa trả đủ (chưa được báo nợ thành công trước đó) và gửi tin báo nợ cho chủ shop vào phòng Điều hành.';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả tên quyền Spatie bắt buộc để thực thi công cụ.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: ?string `'settings.order_notices.manage'`.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function requiredPermission(): ?string
    {
        return 'settings.order_notices.manage';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo phân loại công cụ nghiệp vụ đặc thù của module.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: string (`TYPE_SPECIFIC`).
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo mức tác động gửi tin ra bên ngoài (`IMPACT_EXTERNAL`).
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: string (`IMPACT_EXTERNAL`).
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_EXTERNAL;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng adapter `Laravel\Ai\Contracts\Tool` gắn ngữ cảnh chạy.
     * =====================================================================
     * INPUT : AgentExecutionContextContract $context.
     * OUTPUT: Tool.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        /** CHỨC NĂNG FILE: Adapter SDK; INPUT: owner, context. OUTPUT: mô tả, schema, kết quả handle(). */
        return new class($owner, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo công cụ với dịch vụ hoặc ngữ cảnh tùy chọn. INPUT: dịch vụ/ngữ cảnh. OUTPUT: đối tượng công cụ. */
            public function __construct(
                protected SendOrderDebtAlertTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            /** CHỨC NĂNG: Hướng dẫn Agent sử dụng công cụ. INPUT: không có. OUTPUT: chuỗi mô tả. */
            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            /** CHỨC NĂNG: Chuyển tham số SDK cho công cụ nghiệp vụ. INPUT: $request. OUTPUT: JSON; gọi nghiệp vụ của Tool. */
            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            /** CHỨC NĂNG: Dựng schema dùng chung, giữ ràng buộc SDK. INPUT: $schema. OUTPUT: mảng thuộc tính SDK. */
            public function schema(JsonSchema $schema): array
            {
                $props = $this->owner->buildSdkSchemaFromWorkflowFields($schema);
                $props['days']->min(1)->max(365);

                return $props;
            }
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực thi logic xem trước hoặc gửi tin báo nợ theo tham số và ngữ cảnh.
     * =====================================================================
     * INPUT : array<string, mixed> $args, AgentExecutionContextContract $context.
     * OUTPUT: string JSON kết quả thực thi.
     * SIDE EFFECT: Nếu không ở `sandbox_mode`/`shadow_mode`, gửi tin vào phòng Điều hành và ghi `order_debt_alerts`.
     * =====================================================================
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        $days = $this->parseDays($args);
        if ($days === null) {
            return $this->encodeJson([
                'ok'      => false,
                'message' => 'Số ngày phải từ 1 đến 365.',
            ]);
        }

        $service = $this->service();

        if ($this->isTruthyFlag($context->variable('sandbox_mode')) || $this->isTruthyFlag($context->variable('shadow_mode'))) {
            $preview = $service->previewAlert($days);

            return $this->encodeJson([
                'ok'        => true,
                'sent'      => false,
                'preview'   => true,
                'count'     => $preview['count'],
                'remaining' => $preview['remaining'],
                'text'      => $preview['text'],
            ]);
        }

        $roomId = $this->resolveExecutiveRoomId($context);
        $result = $service->sendAlert($days, $roomId);

        if ($result['sent']) {
            return $this->encodeJson([
                'ok'        => true,
                'sent'      => true,
                'count'     => $result['count'],
                'remaining' => $result['remaining'],
            ]);
        }

        if ($result['reason'] === 'nothing_due') {
            return $this->encodeJson([
                'ok'        => true,
                'sent'      => false,
                'reason'    => 'nothing_due',
                'count'     => 0,
                'remaining' => 0,
            ]);
        }

        $reason = (string) ($result['reason'] ?? 'send_failed');
        $message = $reason === 'owner_room_missing'
            ? 'Chưa có phòng Điều hành để gửi tin báo nợ.'
            : sprintf('Không gửi được tin báo nợ (lý do: %s)', $reason);

        return $this->encodeJson([
            'ok'      => false,
            'sent'    => false,
            'reason'  => $reason,
            'message' => $message,
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy dịch vụ báo nợ từ constructor hoặc container Laravel.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: OrderDebtAlertService.
     * SIDE EFFECT: Resolve từ service container nếu chưa truyền qua constructor.
     * =====================================================================
     */
    private function service(): OrderDebtAlertService
    {
        return $this->debtAlertService ?? app(OrderDebtAlertService::class);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc và kiểm tra hợp lệ tham số `days` trong khoảng 1–365 (bỏ trống trả 5).
     * =====================================================================
     * INPUT : array<string, mixed> $args.
     * OUTPUT: ?int (`null` khi giá trị không phải số nguyên hợp lệ hoặc ngoài 1–365).
     * SIDE EFFECT: Không có.
     * =====================================================================
     *
     * @param  array<string, mixed>  $args
     */
    private function parseDays(array $args): ?int
    {
        if (! array_key_exists('days', $args) || $args['days'] === null) {
            return self::DEFAULT_DAYS;
        }

        $raw = $args['days'];
        if (is_string($raw) && trim($raw) === '') {
            return self::DEFAULT_DAYS;
        }

        if (is_int($raw)) {
            $days = $raw;
        } elseif (is_string($raw) && preg_match('/^-?\d+$/', trim($raw)) === 1) {
            $days = (int) trim($raw);
        } elseif (is_float($raw) && is_finite($raw) && floor($raw) === $raw) {
            $days = (int) $raw;
        } else {
            return null;
        }

        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            return null;
        }

        return $days;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc ID phòng Điều hành (số nguyên dương) từ biến ngữ cảnh `executive_room_id`.
     * =====================================================================
     * INPUT : AgentExecutionContextContract $context.
     * OUTPUT: ?int (`null` nếu không khai báo hoặc không phải số nguyên dương).
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function resolveExecutiveRoomId(AgentExecutionContextContract $context): ?int
    {
        $raw = $context->variable('executive_room_id');

        if (is_int($raw)) {
            return $raw > 0 ? $raw : null;
        }

        if (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
            $id = (int) trim($raw);

            return $id > 0 ? $id : null;
        }

        return null;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa cờ chế độ chạy thử (`sandbox_mode` / `shadow_mode`) về bool.
     * =====================================================================
     * INPUT : mixed $value.
     * OUTPUT: bool.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function isTruthyFlag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value === 1;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes'], true);
        }

        return false;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Mã hóa payload phản hồi sang chuỗi JSON giữ nguyên tiếng Việt.
     * =====================================================================
     * INPUT : array<string, mixed> $payload.
     * OUTPUT: string JSON.
     * SIDE EFFECT: Không có.
     * =====================================================================
     *
     * @param  array<string, mixed>  $payload
     */
    private function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }
}
