<?php

namespace Modules\Order\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Modules\Core\Contracts\ConversationMessengerContract;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Order\Enums\OrderNoticeStatus;
use Modules\Order\Http\Requests\ListOrderCustomerConversationsRequest;
use Modules\Order\Http\Requests\ListOrderCustomerNoticesRequest;
use Modules\Order\Http\Resources\OrderCustomerNoticeResource;
use Modules\Order\Models\OrderCustomerNotice;
use Modules\Order\Services\CustomerNotice\OrderCustomerNoticeActionService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản lý tin thông báo đơn hàng và hội thoại khách (`OrderCustomerNoticeController`).
 * =====================================================================
 *
 * Cung cấp các endpoint dưới `/api/v1/admin/order`:
 * - Danh sách tin thông báo theo `order_id` hoặc tin cần chú ý theo `conversation_id`.
 * - Duyệt gửi / gửi lại tin thông báo (`send`).
 * - Hủy tin đang chờ soạn / chờ gửi (`cancel`).
 * - Tra cứu danh sách hội thoại của khách CRM để gắn vào đơn hàng (`conversations`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - index(): trả `{ items: [...] }` tin thông báo mới nhất trước.
 * - send(): duyệt gửi (hoặc gửi lại khi lỗi) một tin thông báo.
 * - cancel(): hủy gửi một tin thông báo.
 * - conversations(): trả `{ items, current }` hội thoại của khách qua `ConversationMessengerContract`.
 * - formatNoticeItems(): map danh sách sang `OrderCustomerNoticeResource` với `deliveryStatuses` nạp 1 lần.
 * =====================================================================
 */
class OrderCustomerNoticeController extends Controller
{
    /** CHỨC NĂNG: Tiêm `OrderCustomerNoticeActionService`. */
    public function __construct(
        private readonly OrderCustomerNoticeActionService $actionService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách tin thông báo theo `order_id` hoặc theo `conversation_id`.
     * =====================================================================
     *
     * INPUT: ListOrderCustomerNoticesRequest $request.
     * OUTPUT: JsonResponse (`BaseResponse` chứa `{ items: [...] }`, mới nhất trước).
     * SIDE EFFECT: Gọi `ConversationMessengerContract::deliveryStatuses` tối đa 1 lần cho cả danh sách.
     * =====================================================================
     */
    public function index(ListOrderCustomerNoticesRequest $request): JsonResponse
    {
        $orderId = $request->validated('order_id');
        if ($orderId !== null) {
            $notices = OrderCustomerNotice::query()
                ->with(['order' => static fn ($q) => $q->withTrashed()])
                ->where('order_id', (int) $orderId)
                ->orderByDesc('id')
                ->get();

            $deliveryMap = OrderCustomerNoticeResource::fetchDeliveryMap($notices);

            return BaseResponse::success([
                'items' => $this->formatNoticeItems($notices, $deliveryMap, $request),
            ]);
        }

        $conversationId = (int) $request->validated('conversation_id');
        $sevenDaysAgo = now()->subDays(7);

        $candidates = OrderCustomerNotice::query()
            ->with(['order' => static fn ($q) => $q->withTrashed()])
            ->where('conversation_id', $conversationId)
            ->where(static function ($query) use ($sevenDaysAgo): void {
                $query->whereIn('status', [
                    OrderNoticeStatus::Scheduled->value,
                    OrderNoticeStatus::AwaitingApproval->value,
                ])->orWhere(static function ($sentQuery) use ($sevenDaysAgo): void {
                    $sentQuery->where('status', OrderNoticeStatus::Sent->value)
                        ->whereNotNull('message_id')
                        ->where('sent_at', '>=', $sevenDaysAgo);
                });
            })
            ->orderByDesc('id')
            ->get();

        $deliveryMap = OrderCustomerNoticeResource::fetchDeliveryMap($candidates);

        $attentionNotices = $candidates->filter(static function (OrderCustomerNotice $notice) use ($deliveryMap): bool {
            if (in_array((string) $notice->status, [
                OrderNoticeStatus::Scheduled->value,
                OrderNoticeStatus::AwaitingApproval->value,
            ], true)) {
                return true;
            }

            if ((string) $notice->status === OrderNoticeStatus::Sent->value && $notice->message_id) {
                $deliveryStatus = $deliveryMap[(int) $notice->message_id]['status'] ?? null;

                return $deliveryStatus === 'failed';
            }

            return false;
        })->values();

        return BaseResponse::success([
            'items' => $this->formatNoticeItems($attentionNotices, $deliveryMap, $request),
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên bấm duyệt gửi (hoặc gửi lại khi gửi thật bị lỗi) một tin thông báo.
     * =====================================================================
     *
     * INPUT: Request $request, OrderCustomerNotice $notice.
     * OUTPUT: JsonResponse (`BaseResponse` chứa `OrderCustomerNoticeResource`).
     * SIDE EFFECT: Gửi tin qua `ConversationMessengerContract` và cập nhật trạng thái `sent`.
     * =====================================================================
     */
    public function send(Request $request, OrderCustomerNotice $notice): JsonResponse
    {
        $updated = $this->actionService->send($notice, $request->user()?->id);
        $updated->loadMissing(['order' => static fn ($q) => $q->withTrashed()]);

        $deliveryMap = OrderCustomerNoticeResource::fetchDeliveryMap([$updated]);
        $deliveryInfo = $updated->message_id
            ? ($deliveryMap[(int) $updated->message_id] ?? null)
            : null;

        return BaseResponse::success(
            (new OrderCustomerNoticeResource($updated, $deliveryInfo))->resolve($request),
            'Đã gửi tin thông báo đơn hàng cho khách',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên bấm hủy gửi một tin thông báo đang chờ soạn hoặc chờ gửi.
     * =====================================================================
     *
     * INPUT: Request $request, OrderCustomerNotice $notice.
     * OUTPUT: JsonResponse (`BaseResponse` chứa `OrderCustomerNoticeResource`).
     * SIDE EFFECT: Cập nhật trạng thái tin sang `cancelled`.
     * =====================================================================
     */
    public function cancel(Request $request, OrderCustomerNotice $notice): JsonResponse
    {
        $updated = $this->actionService->cancel($notice, $request->user()?->id);
        $updated->loadMissing(['order' => static fn ($q) => $q->withTrashed()]);

        return BaseResponse::success(
            (new OrderCustomerNoticeResource($updated))->resolve($request),
            'Đã hủy gửi tin thông báo đơn hàng',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách hội thoại của một khách CRM và thông tin hội thoại hiện đang chọn.
     * =====================================================================
     *
     * INPUT: ListOrderCustomerConversationsRequest $request.
     * OUTPUT: JsonResponse (`BaseResponse` chứa `{ items: [...], current: ?array }`).
     * SIDE EFFECT: Không ghi DB; nếu `ConversationMessengerContract` chưa bind thì trả rỗng.
     * =====================================================================
     */
    public function conversations(ListOrderCustomerConversationsRequest $request): JsonResponse
    {
        if (! app()->bound(ConversationMessengerContract::class)) {
            return BaseResponse::success([
                'items'   => [],
                'current' => null,
            ]);
        }

        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);

        $customerId = $request->validated('customer_id');
        $conversationId = $request->validated('conversation_id');

        return BaseResponse::success([
            'items'   => $customerId !== null ? $messenger->conversationsForCustomer((int) $customerId) : [],
            'current' => $conversationId !== null ? $messenger->describeConversation((int) $conversationId) : null,
        ]);
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa tập `OrderCustomerNotice` sang mảng dữ liệu resource với map `deliveryStatuses` có sẵn.
     *
     * @param  Collection<int, OrderCustomerNotice>  $notices
     * @param  array<int, array{status: string, error: ?string}>  $deliveryMap
     * @return list<array<string, mixed>>
     */
    private function formatNoticeItems(Collection $notices, array $deliveryMap, Request $request): array
    {
        $items = [];
        foreach ($notices as $notice) {
            $deliveryInfo = $notice->message_id
                ? ($deliveryMap[(int) $notice->message_id] ?? null)
                : null;

            $items[] = (new OrderCustomerNoticeResource($notice, $deliveryInfo))->resolve($request);
        }

        return $items;
    }
}
