<?php

namespace Modules\Customer\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Customer\Enums\CustomerNoteType;
use Modules\Customer\Enums\CustomerSource;
use Modules\Customer\Enums\CustomerStatus;
use Modules\Customer\Enums\CustomerType;
use Modules\Customer\Http\Requests\StoreCustomerRequest;
use Modules\Customer\Http\Requests\UpdateCustomerRequest;
use Modules\Customer\Http\Resources\CustomerResource;
use Modules\Customer\Models\Customer;
use Modules\Customer\Services\CustomerService;
use Modules\Identity\Models\ChannelGroup;
use Modules\Identity\Models\User;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller CRUD quản lý hồ sơ khách hàng CRM.
 * =====================================================================
 *
 * Cung cấp các endpoint dưới `/api/v1/admin/customer/customers`:
 * - GET    /customers/options       : Trả danh mục enum, nhân sự, nhóm kênh cho UI.
 * - GET    /customers               : Danh sách phân trang cho `VDataTableServer` + KPI `status_counts`.
 * - POST   /customers               : Tạo mới khách hàng.
 * - GET    /customers/{customer}    : Xem chi tiết khách hàng kèm nhật ký chăm sóc.
 * - PUT    /customers/{customer}    : Cập nhật hồ sơ khách hàng.
 * - DELETE /customers/{customer}    : Xóa mềm khách hàng.
 * - POST   /customers/{id}/restore  : Khôi phục khách hàng đã xóa mềm.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(CustomerService $customerService): inject service nghiệp vụ.
 * - options(): trả options cho bộ lọc và form nhập liệu.
 * - index(Request $request): lọc, sắp xếp và phân trang danh sách khách hàng.
 * - store(StoreCustomerRequest $request): tạo khách hàng mới (201).
 * - show(Request $request, Customer $customer): trả chi tiết khách hàng (200).
 * - update(UpdateCustomerRequest $request, Customer $customer): cập nhật khách hàng (200).
 * - destroy(Customer $customer): xóa mềm khách hàng (204).
 * - restore(Request $request, int $id): khôi phục khách hàng đã xóa mềm (200).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP requests đã xác thực `auth:sanctum` và qua middleware quyền `customer.*`.
 * - OUTPUT: `JsonResponse` theo chuẩn `BaseResponse`.
 * =====================================================================
 */
class CustomerController extends Controller
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo controller với `CustomerService`.
     * =====================================================================
     *
     * INPUT: CustomerService $customerService.
     * OUTPUT: void.
     * =====================================================================
     */
    public function __construct(
        private readonly CustomerService $customerService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả các tập lựa chọn danh mục dùng chung cho UI Customer.
     * =====================================================================
     *
     * INPUT: không.
     * OUTPUT: JsonResponse 200 gồm `customer_types`, `statuses`, `sources`,
     *         `note_types`, `users`, `channel_groups`.
     * SIDE EFFECT: chỉ đọc DB danh sách nhân sự và nhóm kênh đang hoạt động.
     * =====================================================================
     */
    public function options(): JsonResponse
    {
        $users = User::query()
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        $channelGroups = ChannelGroup::query()
            ->active()
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'color']);

        return BaseResponse::success([
            'customer_types' => CustomerType::options(),
            'statuses'       => CustomerStatus::options(),
            'sources'        => CustomerSource::options(),
            'note_types'     => CustomerNoteType::options(),
            'users'          => $users,
            'channel_groups' => $channelGroups,
        ], 'Lấy cấu hình khách hàng thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách khách hàng phân trang kèm bộ lọc & thống kê KPI.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request hỗ trợ `search`, `status` (hỗ trợ `'trashed'`),
     *   `customer_type`, `source`, `assigned_user_id`, `channel_group_id`,
     *   `category_id`, `tag_id`, `sortBy`/`sort_by`, `sortDesc`/`sort_desc`,
     *   `itemsPerPage`/`per_page`, `page`.
     *
     * OUTPUT:
     * - JsonResponse 200 theo format `data.items`, `data.itemsLength`, `data.status_counts`
     *   và `meta.pagination`.
     *
     * SIDE EFFECT: đọc DB kèm eager load `assignedUser`, `channelGroup`,
     *              `avatarMedia`, `categories`, `tags` và count `customerNotes`.
     * =====================================================================
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->integer('itemsPerPage', $request->integer('per_page', (int) config('customer.per_page', 15)))));
        $status = trim((string) $request->query('status', ''));

        $query = Customer::query()
            ->with([
                'assignedUser:id,name,email',
                'channelGroup:id,name,code,color',
                'avatarMedia',
                'categories',
                'tags',
            ])
            ->withCount('customerNotes');

        if ($status === 'trashed' || $request->boolean('only_trashed')) {
            $query->onlyTrashed();
        } elseif ($status !== '' && $status !== 'all') {
            $query->status($status);
        }

        $query
            ->search($request->query('search'))
            ->customerType($request->query('customer_type'))
            ->source($request->query('source'))
            ->when(
                $request->filled('assigned_user_id'),
                static fn ($q) => $q->where('assigned_user_id', (int) $request->query('assigned_user_id')),
            )
            ->when(
                $request->filled('channel_group_id'),
                static fn ($q) => $q->where('channel_group_id', (int) $request->query('channel_group_id')),
            )
            ->when(
                $request->filled('category_id'),
                static fn ($q) => $q->whereHas('categories', static fn ($sub) => $sub->where('categories.id', (int) $request->query('category_id'))),
            )
            ->when(
                $request->filled('tag_id'),
                static fn ($q) => $q->whereHas('tags', static fn ($sub) => $sub->where('tags.id', (int) $request->query('tag_id'))),
            );

        $sortBy = trim((string) $request->query('sortBy', $request->query('sort_by', 'id')));
        $sortDesc = $request->boolean('sortDesc', $request->boolean('sort_desc', true));
        $allowedSorts = ['id', 'code', 'name', 'status', 'last_contacted_at', 'created_at', 'updated_at'];

        if (in_array($sortBy, $allowedSorts, true)) {
            $query->orderBy($sortBy, $sortDesc ? 'desc' : 'asc');
        } else {
            $query->orderByDesc('id');
        }

        if ($sortBy !== 'id') {
            $query->orderByDesc('id');
        }

        $paginator = $query->paginate($perPage)->appends($request->query());
        $items = CustomerResource::collection($paginator->getCollection())->resolve($request);

        return BaseResponse::success([
            'items'         => $items,
            'itemsLength'   => $paginator->total(),
            'status_counts' => $this->customerService->statusCounts(),
        ], 'Lấy danh sách khách hàng thành công', [
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới hồ sơ khách hàng.
     * =====================================================================
     *
     * INPUT: StoreCustomerRequest $request.
     * OUTPUT: JsonResponse 201 `BaseResponse::created` chứa `CustomerResource`.
     * SIDE EFFECT: ghi `customers`, `media_asset_usages` và taxonomy pivots.
     * =====================================================================
     */
    public function store(StoreCustomerRequest $request): JsonResponse
    {
        $customer = $this->customerService->create($request->validated());

        return BaseResponse::created(
            (new CustomerResource($customer))->resolve($request),
            'Tạo khách hàng mới thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xem chi tiết hồ sơ khách hàng kèm danh sách nhật ký chăm sóc.
     * =====================================================================
     *
     * INPUT: Request $request, Customer $customer.
     * OUTPUT: JsonResponse 200 chứa đầy đủ thông tin khách hàng và `customer_notes`.
     * SIDE EFFECT: chỉ đọc DB.
     * =====================================================================
     */
    public function show(Request $request, Customer $customer): JsonResponse
    {
        $customer->load([
            'assignedUser:id,name,email',
            'channelGroup:id,name,code,color',
            'avatarMedia',
            'categories',
            'tags',
            'customerNotes.user:id,name,email',
        ])->loadCount('customerNotes');

        return BaseResponse::success(
            (new CustomerResource($customer))->resolve($request),
            'Lấy chi tiết khách hàng thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật hồ sơ khách hàng.
     * =====================================================================
     *
     * INPUT: UpdateCustomerRequest $request, Customer $customer.
     * OUTPUT: JsonResponse 200 chứa `CustomerResource` sau cập nhật.
     * SIDE EFFECT: khóa dòng trong transaction, cập nhật `customers`, media và taxonomy.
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
     * CHỨC NĂNG: Xóa mềm hồ sơ khách hàng.
     * =====================================================================
     *
     * INPUT: Customer $customer.
     * OUTPUT: JsonResponse 204 No Content.
     * SIDE EFFECT: cập nhật `deleted_at` trên bảng `customers`.
     * =====================================================================
     */
    public function destroy(Customer $customer): JsonResponse
    {
        $this->customerService->delete($customer);

        return BaseResponse::noContent();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khôi phục hồ sơ khách hàng đã xóa mềm.
     * =====================================================================
     *
     * INPUT: Request $request, int $id.
     * OUTPUT: JsonResponse 200 chứa `CustomerResource` đã khôi phục, hoặc 404 nếu không tìm thấy.
     * SIDE EFFECT: đặt `deleted_at = null` cho bản ghi khách hàng.
     * =====================================================================
     */
    public function restore(Request $request, int $id): JsonResponse
    {
        $customer = Customer::onlyTrashed()->findOrFail($id);
        $restored = $this->customerService->restore($customer);

        return BaseResponse::success(
            (new CustomerResource($restored))->resolve($request),
            'Khôi phục khách hàng thành công',
        );
    }
}
