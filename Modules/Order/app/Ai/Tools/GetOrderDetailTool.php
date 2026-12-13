<?php

namespace Modules\Order\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool AI `order.get_detail` đọc chi tiết một đơn hàng
 * theo `order_id` hoặc `order_code`.
 * =====================================================================
 */
class GetOrderDetailTool implements StudioToolContract
{
    public const KEY = 'order.get_detail';

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'order';
    }

    public function label(): string
    {
        return 'Xem chi tiết đơn hàng';
    }

    public function description(): string
    {
        return 'Lấy chi tiết đơn hàng gồm thông tin người nhận, các dòng sản phẩm/quy cách đặt, tổng tiền, số tiền đã cọc/thanh toán và tiến độ giao hàng theo order_id hoặc order_code.';
    }

    public function requiredPermission(): ?string
    {
        return 'order.view';
    }

    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner) implements Tool
        {
            public function __construct(
                protected GetOrderDetailTool $owner,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->executeGet($request->all());
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'order_id' => $schema->integer()
                        ->description('ID số nguyên của đơn hàng.'),
                    'order_code' => $schema->string()
                        ->description('Mã đơn hàng (ví dụ: ORD-20261213-ABCD).'),
                ];
            }
        };
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public function executeGet(array $args): string
    {
        $orderId = isset($args['order_id']) ? (int) $args['order_id'] : 0;
        $orderCode = strtoupper(trim((string) ($args['order_code'] ?? '')));

        if ($orderId <= 0 && $orderCode === '') {
            return json_encode(['ok' => false, 'error' => 'Cần truyền order_id hoặc order_code.'], JSON_UNESCAPED_UNICODE) ?: '{"ok":false}';
        }

        $order = Order::query()
            ->with('items')
            ->when($orderId > 0, fn ($q) => $q->where('id', $orderId))
            ->when($orderId <= 0 && $orderCode !== '', fn ($q) => $q->where('order_code', $orderCode))
            ->first();

        if (! $order) {
            return json_encode(['ok' => false, 'error' => 'Không tìm thấy đơn hàng yêu cầu.'], JSON_UNESCAPED_UNICODE) ?: '{"ok":false}';
        }

        return json_encode([
            'ok'                   => true,
            'order_id'             => (int) $order->id,
            'order_code'           => $order->order_code,
            'customer_name'        => $order->customer_name,
            'customer_phone'       => $order->customer_phone,
            'customer_address'     => $order->customer_address,
            'status'               => $order->statusEnum()->value,
            'status_label'         => $order->statusEnum()->label(),
            'payment_status'       => $order->paymentStatusEnum()->value,
            'payment_label'        => $order->paymentStatusEnum()->label(),
            'subtotal'             => (float) $order->subtotal,
            'discount_amount'      => (float) $order->discount_amount,
            'shipping_fee'         => (float) $order->shipping_fee,
            'total_amount'         => (float) $order->total_amount,
            'paid_amount'          => (float) $order->paid_amount,
            'remaining_amount'     => max(0, round((float) $order->total_amount - (float) $order->paid_amount, 2)),
            'expected_delivery_at' => $order->expected_delivery_at?->toIso8601String(),
            'note'                 => $order->note,
            'items'                => $order->items->map(static fn (OrderItem $item): array => [
                'product_name'        => $item->product_name,
                'variant_name'        => $item->variant_name,
                'sku'                 => $item->sku,
                'unit'                => $item->unit,
                'quantity'            => (int) $item->quantity,
                'unit_price'          => (float) $item->unit_price,
                'line_total'          => (float) $item->line_total,
                'specifications_note' => $item->specifications_note,
            ])->values()->all(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
