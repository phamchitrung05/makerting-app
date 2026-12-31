<?php

namespace Modules\Order\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\ConversationCustomerResolverContract;
use Modules\Core\Contracts\CustomerFuzzyMatcherContract;
use Modules\Core\Contracts\ProductServiceDirectoryContract;
use Modules\Customer\Models\Customer;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderSource;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Exceptions\PossibleDuplicateCustomerException;
use Modules\Order\Models\Order;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service tạo/cập nhật đơn nháp từ hội thoại chat
 * (`OrderChatDraftService`) dành cho AI Agent & luồng chốt đơn từ OmniInbox.
 * =====================================================================
 *
 * Nguyên tắc an toàn (server-side single source of truth):
 * - Chống tạo đơn trùng: mỗi `conversation_id` chỉ upsert 1 đơn nháp đang
 *   mở (`source = ai_agent`, `status = draft`, `payment_status = unpaid`,
 *   `paid_amount = 0` — chưa giữ chỗ tồn kho và chưa cộng doanh thu KPI).
 * - Cấm AI sửa đơn đã được nhân viên duyệt sang `pending`/`processing`/`completed`/`cancelled`
 *   hoặc đơn đã phát sinh thanh toán.
 * - Khóa giá hoàn toàn từ DB: loại bỏ mọi `unit_price`, `service_unit_price`,
 *   `discount_amount`, `status`, `payment_status`, `paid_amount` do LLM gửi lên
 *   và ủy quyền lại 100% cho `OrderService` + `OrderItemSnapshotResolver`.
 * - Xác thực tồn tại `product_id` / `product_variant_id` thật trong catalog
 *   (chặn ID bịa đặt từ LLM).
 * - Giải quyết khách CRM qua `ConversationCustomerResolverContract` (Tầng 0 Core).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `conversationId`, mảng dữ liệu items/note/shipping/customer fallback, `?int $userId`.
 * - OUTPUT: Mảng tóm tắt `{action, order_id, order_code, status, source, customer_id, subtotal, service_fee, total_amount, items_count, order}`.
 * =====================================================================
 */
class OrderChatDraftService
{
    public function __construct(
        protected readonly OrderService $orderService,
        protected readonly ?ConversationCustomerResolverContract $customerResolver = null,
        protected readonly ?CustomerFuzzyMatcherContract $customerMatcher = null,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới hoặc cập nhật đơn nháp AI (`source = ai_agent`, `status = draft`) cho 1 hội thoại.
     * =====================================================================
     * INPUT : int $conversationId, array<string, mixed> $payload (hỗ trợ `is_new_order` khi khách đặt thêm đơn mới sau đơn đã xác nhận), ?int $userId.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Tạo hoặc cập nhật `orders`/`order_items` trong transaction, có thể giải quyết/tạo khách CRM.
     * EXCEPTION/TRANSACTION: DB::transaction; ném ValidationException nếu dữ liệu không hợp lệ, đơn nháp đã phát sinh thanh toán, hoặc đã có đơn xác nhận mà thiếu `is_new_order=true`.
     * =====================================================================
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function upsertDraftFromChat(int $conversationId, array $payload, ?int $userId = null): array
    {
        if ($conversationId <= 0) {
            throw ValidationException::withMessages([
                'conversation_id' => ['Thiếu mã hội thoại hợp lệ để lên đơn nháp.'],
            ]);
        }

        [$sanitizedItems, $priceOverrideNotes] = $this->sanitizeAndValidateItems($payload['items'] ?? []);

        return DB::transaction(function () use ($conversationId, $payload, $sanitizedItems, $priceOverrideNotes, $userId): array {
            [$existing, $previous] = $this->resolveConversationAiOrders($conversationId);

            if ($existing === null && $previous !== null && empty($payload['is_new_order'])) {
                $status = (string) $previous->status;

                throw ValidationException::withMessages([
                    'order' => [
                        "Đơn #{$previous->order_code} đã chuyển sang trạng thái '{$status}', AI không thể chỉnh sửa. Vui lòng báo nhân viên cập nhật tay. Nếu khách muốn ĐẶT THÊM đơn khác thì gọi lại với is_new_order=true; nếu chưa rõ thì hỏi khách: \"Dạ mình đặt thêm đơn mới hay đổi đơn cũ ạ?\"",
                    ],
                ]);
            }

            $customerId = $this->resolveCustomerId($conversationId, $payload, $existing ?? $previous);

            $note = $this->nullableTrim($payload['note'] ?? null);
            $expectedDeliveryAt = $this->nullableTrim($payload['expected_delivery_at'] ?? null);
            $shippingMethodId = ! empty($payload['shipping_method_id']) ? (int) $payload['shipping_method_id'] : null;

            if ($existing !== null) {
                if (
                    (string) $existing->payment_status !== OrderPaymentStatus::Unpaid->value
                    || (float) $existing->paid_amount > 0
                ) {
                    throw ValidationException::withMessages([
                        'order' => ["Đơn #{$existing->order_code} đã phát sinh thanh toán, AI không thể tự chỉnh sửa. Vui lòng báo nhân viên xử lý."],
                    ]);
                }

                $updatePayload = [
                    'items'           => $sanitizedItems,
                    'status'          => OrderStatus::Draft->value,
                    'payment_status'  => OrderPaymentStatus::Unpaid->value,
                    'conversation_id' => $conversationId,
                ];
                if ($customerId !== null) {
                    $updatePayload['customer_id'] = $customerId;
                }
                if (array_key_exists('note', $payload)) {
                    $updatePayload['note'] = $note;
                }
                if (array_key_exists('expected_delivery_at', $payload)) {
                    $updatePayload['expected_delivery_at'] = $expectedDeliveryAt;
                }
                if ($shippingMethodId !== null) {
                    $updatePayload['shipping_method_id'] = $shippingMethodId;
                }
                if ($priceOverrideNotes !== []) {
                    $updatePayload['internal_note'] = $this->buildInternalNote($conversationId, $priceOverrideNotes);
                }

                $order = $this->orderService->update($existing, $updatePayload, $userId);
                $action = 'updated';
            } else {
                $createPayload = [
                    'conversation_id'      => $conversationId,
                    'customer_id'          => $customerId,
                    'source'               => OrderSource::AiAgent->value,
                    'status'               => OrderStatus::Draft->value,
                    'payment_status'       => OrderPaymentStatus::Unpaid->value,
                    'items'                => $sanitizedItems,
                    'note'                 => $note,
                    'internal_note'        => $this->buildInternalNote($conversationId, $priceOverrideNotes),
                    'expected_delivery_at' => $expectedDeliveryAt,
                    'shipping_method_id'   => $shippingMethodId,
                ];
                // Fallback tên/SĐT/địa chỉ chỉ dùng khi chưa có customer_id.
                if ($customerId === null) {
                    $fallbackName = $this->nullableTrim($payload['customer_name'] ?? null);
                    $fallbackPhone = $this->nullableTrim($payload['customer_phone'] ?? null);
                    if ($fallbackName !== null) {
                        if (empty($payload['confirm_create_new_customer'])) {
                            $this->guardAgainstDuplicateCustomer($fallbackName, $fallbackPhone);
                        }
                        $createPayload['customer_name'] = $fallbackName;
                        $createPayload['customer_phone'] = $fallbackPhone;
                        $createPayload['customer_address'] = $this->nullableTrim($payload['customer_address'] ?? null);
                    }
                }

                $order = $this->orderService->create($createPayload, $userId);
                $action = 'created';
            }

            return [
                'action'       => $action,
                'order_id'     => (int) $order->id,
                'order_code'   => (string) $order->order_code,
                'status'       => (string) $order->status,
                'source'       => (string) $order->source,
                'customer_id'  => $order->customer_id ? (int) $order->customer_id : null,
                'subtotal'     => (float) $order->subtotal,
                'service_fee'  => (float) $order->service_fee,
                'total_amount' => (float) $order->total_amount,
                'items_count'  => $order->items->count(),
                'order'        => $order,
            ];
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm đơn nháp AI đang mở và (nếu không có) đơn AI gần nhất
     * khác `draft`/`cancelled` của hội thoại.
     * =====================================================================
     * INPUT : int $conversationId (gọi bên trong DB::transaction).
     * OUTPUT: array{0: ?Order, 1: ?Order} — [$existingDraft, $previousOrder].
     * SIDE EFFECT: Khóa bản ghi bằng `lockForUpdate()`.
     * =====================================================================
     *
     * @return array{0: ?Order, 1: ?Order}
     */
    protected function resolveConversationAiOrders(int $conversationId): array
    {
        $existing = Order::query()
            ->where('conversation_id', $conversationId)
            ->where('source', OrderSource::AiAgent->value)
            ->where('status', OrderStatus::Draft->value)
            ->lockForUpdate()
            ->latest('id')
            ->first();

        if ($existing !== null) {
            return [$existing, null];
        }

        $previous = Order::query()
            ->where('conversation_id', $conversationId)
            ->where('source', OrderSource::AiAgent->value)
            ->whereNotIn('status', [
                OrderStatus::Draft->value,
                OrderStatus::Cancelled->value,
            ])
            ->lockForUpdate()
            ->latest('id')
            ->first();

        return [null, $previous];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới hoặc cập nhật Đơn nháp độc lập theo `customer_id`
     * (không gắn `conversation_id`) — CHỈ dành riêng cho Center Agent (`Mai`)
     * khi Chủ shop ra lệnh lên đơn trực tiếp cho khách CRM chưa có ô chat.
     * =====================================================================
     *
     * INPUT: array<string, mixed> $payload (`customer_id` hoặc `customer_name`, `order_id` tùy chọn, `items`, `note`, `expected_delivery_at`, `shipping_method_id`), ?int $userId.
     * OUTPUT: array<string, mixed>.
     * EXCEPTION: ValidationException nếu thiếu khách hàng, sai ID hoặc đơn nháp đã khóa chỉnh sửa.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function upsertStandaloneDraftForCenterAgent(array $payload, ?int $userId = null): array
    {
        [$sanitizedItems, $priceOverrideNotes] = $this->sanitizeAndValidateItems($payload['items'] ?? []);

        return DB::transaction(function () use ($payload, $sanitizedItems, $priceOverrideNotes, $userId): array {
            $orderId = ! empty($payload['order_id']) && is_numeric($payload['order_id'])
                ? (int) $payload['order_id']
                : null;

            $existing = null;
            if ($orderId !== null && $orderId > 0) {
                $existing = Order::query()
                    ->whereKey($orderId)
                    ->where('source', OrderSource::AiAgent->value)
                    ->lockForUpdate()
                    ->first();

                if ($existing === null) {
                    throw ValidationException::withMessages([
                        'order_id' => ["Không tìm thấy đơn nháp AI #{$orderId} để cập nhật."],
                    ]);
                }
            }

            $customerId = ! empty($payload['customer_id']) && is_numeric($payload['customer_id'])
                ? (int) $payload['customer_id']
                : ($existing?->customer_id ? (int) $existing->customer_id : null);

            if ($customerId !== null && class_exists(Customer::class)) {
                $customerExists = Customer::query()->whereKey($customerId)->exists();
                if (! $customerExists) {
                    throw ValidationException::withMessages([
                        'customer_id' => ["Không tìm thấy khách hàng CRM #{$customerId}."],
                    ]);
                }
            }

            $fallbackName = $this->nullableTrim($payload['customer_name'] ?? null);
            if ($customerId === null && $fallbackName === null) {
                throw ValidationException::withMessages([
                    'customer_id' => ['Cần cung cấp customer_id (từ studio.query_data entity="customer") hoặc customer_name để tạo đơn nháp.'],
                ]);
            }

            $note = $this->nullableTrim($payload['note'] ?? null);
            $expectedDeliveryAt = $this->nullableTrim($payload['expected_delivery_at'] ?? null);
            $shippingMethodId = ! empty($payload['shipping_method_id']) ? (int) $payload['shipping_method_id'] : null;

            if ($existing !== null) {
                $status = (string) $existing->status;
                if ($status !== OrderStatus::Draft->value) {
                    throw ValidationException::withMessages([
                        'order' => ["Đơn #{$existing->order_code} đã chuyển sang trạng thái '{$status}', AI không thể chỉnh sửa. Vui lòng báo nhân viên cập nhật tay."],
                    ]);
                }

                if (
                    (string) $existing->payment_status !== OrderPaymentStatus::Unpaid->value
                    || (float) $existing->paid_amount > 0
                ) {
                    throw ValidationException::withMessages([
                        'order' => ["Đơn #{$existing->order_code} đã phát sinh thanh toán, AI không thể tự chỉnh sửa. Vui lòng báo nhân viên xử lý."],
                    ]);
                }

                $updatePayload = [
                    'items'          => $sanitizedItems,
                    'status'         => OrderStatus::Draft->value,
                    'payment_status' => OrderPaymentStatus::Unpaid->value,
                ];
                if ($customerId !== null) {
                    $updatePayload['customer_id'] = $customerId;
                }
                if (array_key_exists('note', $payload)) {
                    $updatePayload['note'] = $note;
                }
                if (array_key_exists('expected_delivery_at', $payload)) {
                    $updatePayload['expected_delivery_at'] = $expectedDeliveryAt;
                }
                if ($shippingMethodId !== null) {
                    $updatePayload['shipping_method_id'] = $shippingMethodId;
                }
                if ($priceOverrideNotes !== []) {
                    $updatePayload['internal_note'] = $this->buildCenterAgentInternalNote($priceOverrideNotes);
                }

                $order = $this->orderService->update($existing, $updatePayload, $userId);
                $action = 'updated';
            } else {
                $createPayload = [
                    'conversation_id'      => null,
                    'customer_id'          => $customerId,
                    'source'               => OrderSource::AiAgent->value,
                    'status'               => OrderStatus::Draft->value,
                    'payment_status'       => OrderPaymentStatus::Unpaid->value,
                    'items'                => $sanitizedItems,
                    'note'                 => $note,
                    'internal_note'        => $this->buildCenterAgentInternalNote($priceOverrideNotes),
                    'expected_delivery_at' => $expectedDeliveryAt,
                    'shipping_method_id'   => $shippingMethodId,
                ];

                if ($customerId === null && $fallbackName !== null) {
                    $fallbackPhone = $this->nullableTrim($payload['customer_phone'] ?? null);
                    if (empty($payload['confirm_create_new_customer'])) {
                        $this->guardAgainstDuplicateCustomer($fallbackName, $fallbackPhone);
                    }
                    $createPayload['customer_name'] = $fallbackName;
                    $createPayload['customer_phone'] = $fallbackPhone;
                    $createPayload['customer_address'] = $this->nullableTrim($payload['customer_address'] ?? null);
                }

                $order = $this->orderService->create($createPayload, $userId);
                $action = 'created';
            }

            return [
                'action'       => $action,
                'order_id'     => (int) $order->id,
                'order_code'   => (string) $order->order_code,
                'status'       => (string) $order->status,
                'source'       => (string) $order->source,
                'customer_id'  => $order->customer_id ? (int) $order->customer_id : null,
                'subtotal'     => (float) $order->subtotal,
                'service_fee'  => (float) $order->service_fee,
                'total_amount' => (float) $order->total_amount,
                'items_count'  => $order->items->count(),
                'order'        => $order,
            ];
        });
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa danh sách dòng hàng, xác thực `product_id`/`product_variant_id` thật trong catalog.
     * - Mặc định khóa giá 100% từ DB (bỏ qua `unit_price` tự do do LLM gửi).
     * - Ngoại lệ có kiểm soát: chỉ chấp nhận `unit_price` khi có `price_source = 'owner_chat'`
     *   (Chủ shop / Nhân viên đã chủ động chốt đơn giá riêng ngay trong box chat) kèm ghi nhận truy vết vào `internal_note`.
     *
     * @param  mixed  $rawItems
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    protected function sanitizeAndValidateItems(mixed $rawItems): array
    {
        if (! is_array($rawItems) || $rawItems === []) {
            throw ValidationException::withMessages([
                'items' => ['Danh sách sản phẩm lên đơn không được để trống.'],
            ]);
        }

        $catalogLoaded = class_exists(Product::class) && class_exists(ProductVariant::class);
        $clean = [];
        $priceOverrideNotes = [];

        foreach (array_values($rawItems) as $index => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages([
                    "items.{$index}" => ['Dòng sản phẩm không đúng định dạng.'],
                ]);
            }

            $productId = ! empty($row['product_id']) ? (int) $row['product_id'] : null;
            $variantId = ! empty($row['product_variant_id']) ? (int) $row['product_variant_id'] : null;
            $quantity = isset($row['quantity']) ? (int) $row['quantity'] : 0;

            if ($quantity <= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => ['Số lượng phải lớn hơn 0.'],
                ]);
            }

            if ($productId === null && $variantId === null) {
                throw ValidationException::withMessages([
                    "items.{$index}" => ['Mỗi dòng hàng AI tạo bắt buộc phải có product_id hoặc product_variant_id thật từ danh mục.'],
                ]);
            }

            if ($catalogLoaded) {
                if ($variantId !== null) {
                    $variant = ProductVariant::query()->find($variantId);
                    if ($variant === null || ! $variant->is_active) {
                        throw ValidationException::withMessages([
                            "items.{$index}.product_variant_id" => ["Không tìm thấy biến thể đang mở bán #{$variantId}."],
                        ]);
                    }
                    if ($productId !== null && (int) $variant->product_id !== $productId) {
                        throw ValidationException::withMessages([
                            "items.{$index}.product_variant_id" => ["Biến thể #{$variantId} không thuộc sản phẩm #{$productId}."],
                        ]);
                    }
                    $productId = (int) $variant->product_id;
                }

                if ($productId !== null) {
                    $product = Product::query()->find($productId);
                    if ($product === null || $product->status !== 'active') {
                        throw ValidationException::withMessages([
                            "items.{$index}.product_id" => ["Không tìm thấy sản phẩm đang mở bán #{$productId}."],
                        ]);
                    }
                }
            }

            $item = [
                'product_id'         => $productId,
                'product_variant_id' => $variantId,
                'quantity'           => $quantity,
            ];

            // Ưu tiên đơn giá Chủ shop/Nhân viên chốt trực tiếp trong box chat (`price_source = 'owner_chat'`).
            // Nếu không có cờ `owner_chat`, cố ý KHÔNG truyền `unit_price` để OrderItemSnapshotResolver khóa giá DB.
            $priceSource = strtolower(trim((string) ($row['price_source'] ?? '')));
            if (
                $priceSource === 'owner_chat'
                && array_key_exists('unit_price', $row)
                && is_numeric($row['unit_price'])
                && (float) $row['unit_price'] >= 0
            ) {
                $agreedPrice = round((float) $row['unit_price'], 2);
                $item['unit_price'] = $agreedPrice;
                $reason = $this->nullableTrim($row['price_override_reason'] ?? null);
                $formattedPrice = number_format($agreedPrice, 0, ',', '.') . 'đ';
                $priceOverrideNotes[] = 'Dòng #' . ($index + 1) . ': ' . $formattedPrice . ($reason !== null ? " ({$reason})" : ' (Chủ shop chốt trong chat)');
            }

            if (! empty($row['product_service_id']) && is_numeric($row['product_service_id']) && (int) $row['product_service_id'] > 0) {
                $item['product_service_id'] = (int) $row['product_service_id'];
            } elseif (($serviceName = $this->nullableTrim($row['service_name'] ?? null)) !== null) {
                $matchedServiceId = $this->resolveProductServiceIdByName($serviceName, $productId);
                if ($matchedServiceId !== null) {
                    $item['product_service_id'] = $matchedServiceId;
                }
            }
            if (($note = $this->nullableTrim($row['note'] ?? null)) !== null) {
                $item['note'] = $note;
            }
            if (($specNote = $this->nullableTrim($row['specifications_note'] ?? null)) !== null) {
                $item['specifications_note'] = $specNote;
            }

            $clean[] = $item;
        }

        return [$clean, $priceOverrideNotes];
    }

    /**
     * @param  list<string>  $priceOverrideNotes
     */
    protected function buildInternalNote(int $conversationId, array $priceOverrideNotes): string
    {
        $base = "Đơn nháp tự động từ Trợ lý AI (hội thoại #{$conversationId}).";
        if ($priceOverrideNotes === []) {
            return $base;
        }

        return $base . ' [Ưu tiên giá Chủ shop chốt trong chat — ' . implode('; ', $priceOverrideNotes) . ']';
    }

    /**
     * @param  list<string>  $priceOverrideNotes
     */
    protected function buildCenterAgentInternalNote(array $priceOverrideNotes): string
    {
        $base = 'Đơn nháp tạo trực tiếp từ Center Agent theo chỉ thị Chủ shop.';
        if ($priceOverrideNotes === []) {
            return $base;
        }

        return $base . ' [Ưu tiên giá Chủ shop chốt — ' . implode('; ', $priceOverrideNotes) . ']';
    }

    /**
     * CHỨC NĂNG: Giải quyết `customer_id` qua `ConversationCustomerResolverContract` (không phụ thuộc cứng `OmniInbox`).
     *
     * @param  array<string, mixed>  $payload
     */
    protected function resolveCustomerId(int $conversationId, array $payload, ?Order $existing): ?int
    {
        if (! empty($existing?->customer_id)) {
            return (int) $existing->customer_id;
        }

        // Cho phép AI truyền trực tiếp `customer_id` sau khi đối chiếu cảnh báo `POSSIBLE_DUPLICATE_CUSTOMER`.
        $explicitCustomerId = ! empty($payload['customer_id']) && is_numeric($payload['customer_id'])
            ? (int) $payload['customer_id']
            : 0;
        if ($explicitCustomerId > 0) {
            if (! class_exists(Customer::class) || Customer::query()->whereKey($explicitCustomerId)->exists()) {
                return $explicitCustomerId;
            }
            throw ValidationException::withMessages([
                'customer_id' => ["Không tìm thấy khách hàng CRM #{$explicitCustomerId}."],
            ]);
        }

        $resolver = $this->customerResolver ?? (
            interface_exists(ConversationCustomerResolverContract::class) && app()->bound(ConversationCustomerResolverContract::class)
                ? app(ConversationCustomerResolverContract::class)
                : null
        );

        if ($resolver === null) {
            return null;
        }

        return $resolver->resolveOrCreateCustomerIdForConversation(
            conversationId: $conversationId,
            fallbackName: $this->nullableTrim($payload['customer_name'] ?? null),
            fallbackPhone: $this->nullableTrim($payload['customer_phone'] ?? null),
            fallbackAddress: $this->nullableTrim($payload['customer_address'] ?? null),
            confirmCreateNew: (bool) ($payload['confirm_create_new_customer'] ?? false),
        );
    }

    protected function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * CHỨC NĂNG: Chốt chặn chống tạo khách hàng CRM trùng tên/SĐT trước khi tạo mới từ AI.
     * Nếu phát hiện ứng viên khớp mờ `>= 75%`, ném `PossibleDuplicateCustomerException` để AI
     * đối chiếu và chọn đúng `customer_id` cũ (hoặc hỏi lại chủ shop).
     */
    protected function guardAgainstDuplicateCustomer(string $name, ?string $phone = null): void
    {
        $matcher = $this->customerMatcher ?? (
            interface_exists(CustomerFuzzyMatcherContract::class) && app()->bound(CustomerFuzzyMatcherContract::class)
                ? app(CustomerFuzzyMatcherContract::class)
                : null
        );

        if ($matcher === null) {
            return;
        }

        $candidates = $matcher->findPossibleDuplicates(
            name: $name,
            phone: $phone,
            limit: 5,
            minScore: 0.75,
        );

        if ($candidates !== []) {
            throw new PossibleDuplicateCustomerException(
                requestedName: $name,
                requestedPhone: $phone,
                candidates: $candidates,
            );
        }
    }

    /**
     * CHỨC NĂNG: Tự khớp `product_service_id` từ tên dịch vụ (vd "in ly", "Dịch vụ in ly")
     * trong phạm vi danh mục của sản phẩm khi AI truyền `service_name` thay vì ID số.
     */
    protected function resolveProductServiceIdByName(string $serviceName, ?int $productId): ?int
    {
        if (! interface_exists(ProductServiceDirectoryContract::class) || ! app()->bound(ProductServiceDirectoryContract::class)) {
            return null;
        }

        $services = app(ProductServiceDirectoryContract::class)->serviceOptions(true);
        if ($services === []) {
            return null;
        }

        $productCatIds = [];
        if ($productId !== null && class_exists(Product::class)) {
            $product = Product::query()->with('categories:id')->find($productId);
            $productCatIds = $product?->categories->pluck('id')->map(static fn ($id): int => (int) $id)->all() ?? [];
        }

        $needle = mb_strtolower($serviceName);
        foreach ($services as $svc) {
            $svcCatIds = array_map('intval', $svc['category_ids'] ?? []);
            if ($productCatIds !== [] && $svcCatIds !== [] && array_intersect($productCatIds, $svcCatIds) === []) {
                continue;
            }
            $name = mb_strtolower((string) ($svc['name'] ?? ''));
            if ($name !== '' && (str_contains($name, $needle) || str_contains($needle, $name))) {
                return (int) $svc['id'];
            }
        }

        return null;
    }
}
