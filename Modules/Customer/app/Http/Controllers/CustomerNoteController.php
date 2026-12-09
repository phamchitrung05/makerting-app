<?php

namespace Modules\Customer\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Customer\Enums\CustomerNoteType;
use Modules\Customer\Http\Requests\StoreCustomerNoteRequest;
use Modules\Customer\Http\Resources\CustomerNoteResource;
use Modules\Customer\Models\Customer;
use Modules\Customer\Models\CustomerNote;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản lý nhật ký chăm sóc khách hàng (`customer_notes`).
 * =====================================================================
 *
 * Cung cấp API liệt kê, thêm ghi chú chăm sóc (tự cập nhật `last_contacted_at`
 * cho khách hàng), ghim/bỏ ghim và xóa ghi chú thuộc một khách hàng cụ thể.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - index(Request $request, Customer $customer): danh sách ghi chú (ghim lên đầu).
 * - store(StoreCustomerNoteRequest $request, Customer $customer): tạo ghi chú mới (201).
 * - togglePin(Request $request, Customer $customer, CustomerNote $note): đảo trạng thái ghim.
 * - destroy(Customer $customer, CustomerNote $note): xóa ghi chú (204).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `Customer`, `CustomerNote` và `StoreCustomerNoteRequest`.
 * - OUTPUT: `JsonResponse` chuẩn `BaseResponse`.
 * =====================================================================
 */
class CustomerNoteController extends Controller
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy toàn bộ nhật ký chăm sóc của một khách hàng.
     * =====================================================================
     *
     * INPUT: Request $request, Customer $customer.
     * OUTPUT: JsonResponse 200 chứa danh sách `CustomerNoteResource`.
     * SIDE EFFECT: chỉ đọc DB kèm eager load `user`.
     * =====================================================================
     */
    public function index(Request $request, Customer $customer): JsonResponse
    {
        $notes = $customer->customerNotes()
            ->with('user:id,name,email')
            ->get();

        return BaseResponse::success(
            CustomerNoteResource::collection($notes)->resolve($request),
            'Lấy nhật ký chăm sóc khách hàng thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thêm ghi chú chăm sóc mới cho khách hàng và cập nhật mốc liên hệ.
     * =====================================================================
     *
     * INPUT: StoreCustomerNoteRequest $request, Customer $customer.
     * OUTPUT: JsonResponse 201 chứa `CustomerNoteResource`.
     * SIDE EFFECT: INSERT `customer_notes` và UPDATE `customers.last_contacted_at`
     *              trong cùng `DB::transaction()`.
     * =====================================================================
     */
    public function store(StoreCustomerNoteRequest $request, Customer $customer): JsonResponse
    {
        $data = $request->validated();
        $userId = $request->user()?->id;

        $note = DB::transaction(function () use ($customer, $data, $userId): CustomerNote {
            $note = $customer->customerNotes()->create([
                'user_id'   => $userId,
                'type'      => $data['type'] ?? CustomerNoteType::Note->value,
                'content'   => trim((string) $data['content']),
                'is_pinned' => (bool) ($data['is_pinned'] ?? false),
            ]);

            $customer->update(['last_contacted_at' => now()]);

            return $note->load('user:id,name,email');
        });

        return BaseResponse::created(
            (new CustomerNoteResource($note))->resolve($request),
            'Thêm nhật ký chăm sóc thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đảo trạng thái ghim (`is_pinned`) của một ghi chú chăm sóc.
     * =====================================================================
     *
     * INPUT: Request $request, Customer $customer, CustomerNote $note.
     * OUTPUT: JsonResponse 200 chứa `CustomerNoteResource` sau cập nhật, hoặc 404 nếu sai khách hàng.
     * SIDE EFFECT: UPDATE `customer_notes.is_pinned`.
     * =====================================================================
     */
    public function togglePin(Request $request, Customer $customer, CustomerNote $note): JsonResponse
    {
        if ((int) $note->customer_id !== (int) $customer->getKey()) {
            abort(404, 'Không tìm thấy ghi chú của khách hàng này.');
        }

        $note->update(['is_pinned' => ! $note->is_pinned]);
        $note->load('user:id,name,email');

        return BaseResponse::success(
            (new CustomerNoteResource($note))->resolve($request),
            $note->is_pinned ? 'Đã ghim ghi chú' : 'Đã bỏ ghim ghi chú',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa một ghi chú chăm sóc thuộc khách hàng.
     * =====================================================================
     *
     * INPUT: Customer $customer, CustomerNote $note.
     * OUTPUT: JsonResponse 204 No Content, hoặc 404 nếu ghi chú không thuộc khách hàng.
     * SIDE EFFECT: DELETE bản ghi trong `customer_notes`.
     * =====================================================================
     */
    public function destroy(Customer $customer, CustomerNote $note): JsonResponse
    {
        if ((int) $note->customer_id !== (int) $customer->getKey()) {
            abort(404, 'Không tìm thấy ghi chú của khách hàng này.');
        }

        $note->delete();

        return BaseResponse::noContent();
    }
}
