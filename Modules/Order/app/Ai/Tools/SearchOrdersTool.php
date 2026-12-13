<?php

namespace Modules\Order\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Order\Models\Order;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool AI `order.search` tra cứu đơn hàng theo mã đơn,
 * số điện thoại hoặc tên khách hàng.
 * =====================================================================
 */
class SearchOrdersTool implements StudioToolContract
{
    public const KEY = 'order.search';

    private const DEFAULT_LIMIT = 8;

    private const MAX_LIMIT = 20;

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
        return 'Tìm kiếm đơn hàng';
    }

    public function description(): string
    {
        return 'Tìm kiếm đơn hàng theo mã đơn (order_code), số điện thoại hoặc tên khách hàng và trạng thái xử lý.';
    }

    public function requiredPermission(): ?string
    {
        return 'order.view';
    }

    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;
        $maxLimit = self::MAX_LIMIT;

        return new class($owner, $maxLimit) implements Tool
        {
            public function __construct(
                protected SearchOrdersTool $owner,
                protected int $maxLimit,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->executeSearch($request->all());
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'keyword' => $schema->string()
                        ->description('Mã đơn hàng, số điện thoại hoặc tên khách hàng cần tra cứu.'),
                    'status' => $schema->string()
                        ->description('Lọc theo trạng thái đơn: pending, confirmed, in_production, shipping, completed, cancelled.'),
                    'limit' => $schema->integer()
                        ->min(1)
                        ->max($this->maxLimit)
                        ->description('Số lượng đơn tối đa trả về (mặc định 8, tối đa 20).'),
                ];
            }
        };
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public function executeSearch(array $args): string
    {
        $keyword = trim((string) ($args['keyword'] ?? ''));
        $status = trim((string) ($args['status'] ?? ''));
        $limit = max(1, min(self::MAX_LIMIT, (int) ($args['limit'] ?? self::DEFAULT_LIMIT)));

        $items = Order::query()
            ->withCount('items')
            ->when($keyword !== '', fn (Builder $q) => $q->search($keyword))
            ->when($status !== '', fn (Builder $q) => $q->status($status))
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(static fn (Order $order): array => [
                'order_id'       => (int) $order->id,
                'order_code'     => $order->order_code,
                'customer_name'  => $order->customer_name,
                'customer_phone' => $order->customer_phone,
                'status'         => $order->statusEnum()->value,
                'status_label'   => $order->statusEnum()->label(),
                'payment_status' => $order->paymentStatusEnum()->value,
                'payment_label'  => $order->paymentStatusEnum()->label(),
                'total_amount'   => (float) $order->total_amount,
                'paid_amount'    => (float) $order->paid_amount,
                'items_count'    => (int) $order->items_count,
                'created_at'     => $order->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return json_encode([
            'ok'    => true,
            'count' => count($items),
            'items' => $items,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
