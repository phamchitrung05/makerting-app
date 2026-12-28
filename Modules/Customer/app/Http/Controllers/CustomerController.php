<?php

namespace Modules\Customer\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Contracts\CustomerFuzzyMatcherContract;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Customer\Contracts\CustomerInboxLinkContract;
use Modules\Customer\Contracts\CustomerOrderSummaryContract;
use Modules\Customer\Http\Requests\StoreCustomerRequest;
use Modules\Customer\Http\Requests\UpdateCustomerRequest;
use Modules\Customer\Http\Resources\CustomerResource;
use Modules\Customer\Models\Customer;
use Modules\Customer\Services\CustomerService;
use Modules\Customer\Tables\CustomerTableSchemaProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller CRUD API cho module Customer.
 * =====================================================================
 *
 * Cung cấp các endpoint quản trị danh sách khách hàng (`index`, `store`,
 * `show`, `update`, `destroy`) bám sát schema 8 cột của bảng `customers`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - index(Request $request): danh sách phân trang, lọc `search`/`is_active`, KPI.
 * - store(StoreCustomerRequest $request): tạo khách hàng mới (HTTP 201).
 * - show(Request $request, Customer $customer): chi tiết khách hàng.
 * - update(UpdateCustomerRequest $request, Customer $customer): cập nhật thông tin.
 * - destroy(Customer $customer): xóa khách hàng (HTTP 204).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP Request, `Customer` route model binding, `CustomerService`.
 * - OUTPUT: `JsonResponse` chuẩn `BaseResponse`.
 * =====================================================================
 */
class CustomerController extends Controller
{
    private const SORTABLE_COLUMNS = [
        'id',
        'name',
        'brand_name',
        'phone',
        'is_active',
        'orders_count',
        'last_order',
        'created_at',
    ];

    public function __construct(
        private readonly CustomerService $customerService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách khách hàng phân trang kèm bộ lọc và thống kê KPI.
     * =====================================================================
     *
     * INPUT: Request $request (`search`, `is_active`, `page`, `itemsPerPage`,
     *        `sortBy`, `sortDesc`).
     * OUTPUT: JsonResponse 200 chứa `{ items, itemsLength, status_counts }`.
     * SIDE EFFECT: chỉ đọc DB.
     * =====================================================================
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('itemsPerPage', (int) config('customer.per_page', 15)), 1), 100);
        $page = max((int) $request->integer('page', 1), 1);

        $searchTerm = trim($request->string('search')->toString());
        $query = Customer::query()
            ->with('avatarUsage.mediaAsset.media')
            ->search($searchTerm);

        $this->resolveOrderSummary()?->applyListMetrics($query);
        $this->resolveInboxLinks()?->applyListMetrics($query);

        (new CustomerTableSchemaProvider())->applyFilters($query, $request);

        $requestedSort = $request->string('sortBy', 'id')->toString();
        $sortColumn = in_array($requestedSort, self::SORTABLE_COLUMNS, true) ? $requestedSort : 'id';
        $sortDir = filter_var($request->query('sortDesc', true), FILTER_VALIDATE_BOOLEAN) ? 'desc' : 'asc';

        $paginator = $query
            ->orderBy($sortColumn, $sortDir)
            ->paginate($perPage, ['*'], 'page', $page);

        // Fallback khớp mờ tiếng Việt cho ô tìm kiếm Admin CRM khi gõ viết liền/không dấu (vd "baphouse" -> "BẮP HOUSE").
        if ($paginator->total() === 0 && $searchTerm !== '' && app()->bound(CustomerFuzzyMatcherContract::class)) {
            $fuzzyIds = array_column(
                app(CustomerFuzzyMatcherContract::class)->findBestMatches($searchTerm, limit: 50, minScore: 0.60, activeOnly: null),
                'customer_id',
            );
            if ($fuzzyIds !== []) {
                $fallbackQuery = Customer::query()
                    ->with('avatarUsage.mediaAsset.media')
                    ->whereIn('id', $fuzzyIds);

                $this->resolveOrderSummary()?->applyListMetrics($fallbackQuery);
                $this->resolveInboxLinks()?->applyListMetrics($fallbackQuery);
                (new CustomerTableSchemaProvider())->applyFilters($fallbackQuery, $request);

                $paginator = $fallbackQuery
                    ->orderBy($sortColumn, $sortDir)
                    ->paginate($perPage, ['*'], 'page', $page);
            }
        }

        return BaseResponse::success([
            'items'         => CustomerResource::collection($paginator->items())->resolve($request),
            'itemsLength'   => $paginator->total(),
            'status_counts' => $this->customerService->statusCounts(),
        ], 'Lấy danh sách khách hàng thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới một khách hàng vào bảng `customers`.
     * =====================================================================
     *
     * INPUT: StoreCustomerRequest $request.
     * OUTPUT: JsonResponse 201 chứa `CustomerResource`.
     * SIDE EFFECT: INSERT vào `customers`.
     * =====================================================================
     */
    public function store(StoreCustomerRequest $request): JsonResponse
    {
        $customer = $this->customerService->create($request->validated());

        return BaseResponse::created(
            (new CustomerResource($customer))->resolve($request),
            'Tạo khách hàng thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy chi tiết một khách hàng theo `id`.
     * =====================================================================
     *
     * INPUT: Request $request, Customer $customer.
     * OUTPUT: JsonResponse 200 chứa `CustomerResource`.
     * SIDE EFFECT: chỉ đọc DB.
     * =====================================================================
     */
    public function show(Request $request, Customer $customer): JsonResponse
    {
        $customer->loadMissing('avatarUsage.mediaAsset.media');

        $orderSummary = $this->resolveOrderSummary();
        if ($orderSummary !== null) {
            $metrics = $orderSummary->summaryForCustomer((int) $customer->id);
            $customer->setAttribute('orders_count', $metrics['orders_count']);
            $customer->setAttribute('active_orders_count', $metrics['active_orders_count'] ?? 0);
            $customer->setAttribute('total_spent', $metrics['total_spent']);
            $customer->setAttribute('recent_orders_payload', $orderSummary->recentOrdersForCustomer((int) $customer->id, 50));
        }

        $inboxLinks = $this->resolveInboxLinks();
        if ($inboxLinks !== null) {
            $customer->setAttribute('linked_chats_count', $inboxLinks->linkedChatsCount((int) $customer->id));
        }

        return BaseResponse::success(
            (new CustomerResource($customer))->resolve($request),
            'Lấy chi tiết khách hàng thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật thông tin một khách hàng hiện có.
     * =====================================================================
     *
     * INPUT: UpdateCustomerRequest $request, Customer $customer.
     * OUTPUT: JsonResponse 200 chứa `CustomerResource` sau cập nhật.
     * SIDE EFFECT: UPDATE bản ghi `customers`.
     * =====================================================================
     */
    public function update(UpdateCustomerRequest $request, Customer $customer): JsonResponse
    {
        $updated = $this->customerService->update($customer, $request->validated());

        return BaseResponse::success(
            (new CustomerResource($updated))->resolve($request),
            'Cập nhật khách hàng thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa khách hàng khỏi hệ thống.
     * =====================================================================
     *
     * INPUT: Customer $customer.
     * OUTPUT: JsonResponse 204.
     * SIDE EFFECT: DELETE khỏi `customers`.
     * =====================================================================
     */
    public function destroy(Request $request, Customer $customer): JsonResponse
    {
        $this->customerService->delete($customer, $request->user()?->id ? (int) $request->user()->id : null);

        return BaseResponse::noContent();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy contract tổng hợp đơn hàng nếu module Order đã đăng ký.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: ?CustomerOrderSummaryContract.
     * =====================================================================
     */
    private function resolveOrderSummary(): ?CustomerOrderSummaryContract
    {
        return app()->bound(CustomerOrderSummaryContract::class)
            ? app(CustomerOrderSummaryContract::class)
            : null;
    }

    /**
     * Lấy contract kiểm tra liên kết OmniInbox nếu module OmniInbox đã đăng ký.
     */
    private function resolveInboxLinks(): ?CustomerInboxLinkContract
    {
        return app()->bound(CustomerInboxLinkContract::class)
            ? app(CustomerInboxLinkContract::class)
            : null;
    }
}
