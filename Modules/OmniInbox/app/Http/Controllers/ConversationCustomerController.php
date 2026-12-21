<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Customer\Models\Customer;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Http\Resources\InboxConversationResource;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\ConversationGroupingService;
use Modules\OmniInbox\Services\InboxCustomerLinkService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller xử lý liên kết & đồng bộ khách hàng CRM
 * (`customers`) cho từng cuộc hội thoại OmniInbox.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - sync(Request $request, InboxConversation $conversation): chạy nút `Đồng bộ`.
 * - candidates(Request $request, InboxConversation $conversation): tìm kiếm / xem danh sách trùng SĐT.
 * - link(Request $request, InboxConversation $conversation): gắn thủ công 1 `customer_id`.
 * - createAndLink(Request $request, InboxConversation $conversation): tạo mới khách CRM và gắn.
 * - unlink(Request $request, InboxConversation $conversation): gỡ liên kết CRM khỏi liên hệ.
 * - pushFields(Request $request, InboxConversation $conversation): cập nhật `phone`/`address` từ chat sang CRM.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation` route model binding và JSON body/query từ Live Chat.
 * - OUTPUT: `JsonResponse` chuẩn `BaseResponse` kèm hội thoại đã refresh.
 * =====================================================================
 */
class ConversationCustomerController extends Controller
{
    public function __construct(
        protected readonly InboxCustomerLinkService $customerLinks,
        protected readonly ConversationGroupingService $grouping,
    ) {}

    /**
     * CHỨC NĂNG: Chạy đồng bộ CRM cho nút `Đồng bộ` trên khung thông tin khách hàng.
     */
    public function sync(Request $request, InboxConversation $conversation): JsonResponse
    {
        $result = $this->customerLinks->attemptSync($conversation);
        $fresh = $this->reloadConversation($conversation);

        if (in_array($result['status'], ['linked', 'already_linked'], true)) {
            ConversationUpdated::dispatch($fresh, null, 'staff_synced_customer');
        }

        $message = match ($result['status']) {
            'linked'         => 'Đã tự động đồng bộ với khách hàng CRM.',
            'already_linked' => $result['filled_fields'] !== []
                ? 'Đã bổ sung thông tin còn trống sang khách hàng CRM.'
                : 'Hội thoại đã liên kết khách hàng CRM.',
            'ambiguous'      => 'Phát hiện nhiều khách hàng trùng SĐT, vui lòng chọn đúng khách cần đồng bộ.',
            'not_found'      => 'Chưa tìm thấy khách hàng trùng SĐT trong CRM.',
            'missing_phone'  => 'Liên hệ chưa có số điện thoại hợp lệ để tự động khớp CRM.',
            default          => 'Đã kiểm tra đồng bộ khách hàng.',
        };

        return BaseResponse::success([
            'status'        => $result['status'],
            'filled_fields' => $result['filled_fields'],
            'diffs'         => $result['diffs'],
            'candidates'    => $result['candidates'],
            'customer'      => $result['customer'],
            'conversation'  => (new InboxConversationResource($fresh))->resolve($request),
        ], $message);
    }

    /**
     * CHỨC NĂNG: Tìm kiếm danh sách khách hàng CRM để chọn gắn thủ công.
     */
    public function candidates(Request $request, InboxConversation $conversation): JsonResponse
    {
        $search = $request->query('search', '');
        $limit = (int) $request->query('limit', 20);
        $normalizedPhone = $conversation->contact?->phone_normalized;

        $items = $this->customerLinks->findCandidates(
            search: is_string($search) ? $search : null,
            normalizedPhone: $normalizedPhone,
            limit: $limit,
        );

        return BaseResponse::success([
            'items' => $this->customerLinks->formatCustomerList($items, true),
        ], 'Lấy danh sách khách hàng CRM thành công');
    }

    /**
     * CHỨC NĂNG: Gắn thủ công một khách hàng CRM có sẵn vào liên hệ của hội thoại.
     */
    public function link(Request $request, InboxConversation $conversation): JsonResponse
    {
        $contact = $this->requireCustomerContact($conversation);

        $validated = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
        ]);

        /** @var Customer $customer */
        $customer = Customer::query()->findOrFail((int) $validated['customer_id']);
        $this->customerLinks->linkManually($contact, $customer);

        $fresh = $this->reloadConversation($conversation);
        ConversationUpdated::dispatch($fresh, null, 'staff_linked_customer');

        return BaseResponse::success([
            'conversation' => (new InboxConversationResource($fresh))->resolve($request),
        ], "Đã đồng bộ hội thoại với khách hàng {$customer->name}.");
    }

    /**
     * CHỨC NĂNG: Tạo khách hàng CRM mới từ thông tin box chat và gắn ngay vào liên hệ.
     */
    public function createAndLink(Request $request, InboxConversation $conversation): JsonResponse
    {
        $contact = $this->requireCustomerContact($conversation);

        $validated = $request->validate([
            'name'                  => ['required', 'string', 'max:255'],
            'brand_name'            => ['nullable', 'string', 'max:191'],
            'phone'                 => ['nullable', 'string', 'max:32'],
            'address'               => ['nullable', 'string', 'max:1000'],
            'note'                  => ['nullable', 'string', 'max:2000'],
            'allow_duplicate_phone' => ['nullable', 'boolean'],
        ]);

        $created = $this->customerLinks->createAndLink($contact, $validated);
        $fresh = $this->reloadConversation($conversation);
        ConversationUpdated::dispatch($fresh, null, 'staff_created_and_linked_customer');

        return BaseResponse::created([
            'customer'     => $this->customerLinks->formatCustomerSummary($created['customer'], true),
            'conversation' => (new InboxConversationResource($fresh))->resolve($request),
        ], "Đã tạo khách hàng CRM {$created['customer']->name} và liên kết với hội thoại.");
    }

    /**
     * CHỨC NĂNG: Gỡ liên kết khách hàng CRM khỏi liên hệ của hội thoại.
     */
    public function unlink(Request $request, InboxConversation $conversation): JsonResponse
    {
        $contact = $this->requireCustomerContact($conversation);
        $this->customerLinks->unlink($contact);

        $fresh = $this->reloadConversation($conversation);
        ConversationUpdated::dispatch($fresh, null, 'staff_unlinked_customer');

        return BaseResponse::success([
            'conversation' => (new InboxConversationResource($fresh))->resolve($request),
        ], 'Đã gỡ liên kết khách hàng CRM.');
    }

    /**
     * CHỨC NĂNG: Ghi đè có chủ đích các trường `phone`/`address` từ box chat sang khách hàng CRM đã gắn.
     */
    public function pushFields(Request $request, InboxConversation $conversation): JsonResponse
    {
        $contact = $this->requireCustomerContact($conversation);

        $validated = $request->validate([
            'fields'    => ['required', 'array', 'min:1'],
            'fields.*'  => ['string', 'in:phone,address'],
            'overwrite' => ['nullable', 'boolean'],
        ]);

        $result = $this->customerLinks->pushContactFields(
            contact: $contact,
            fields: $validated['fields'],
            overwrite: (bool) ($validated['overwrite'] ?? true),
        );

        $fresh = $this->reloadConversation($conversation);
        ConversationUpdated::dispatch($fresh, null, 'staff_synced_customer_fields');

        return BaseResponse::success([
            'updated_fields' => $result['updated_fields'],
            'customer'       => $this->customerLinks->formatCustomerSummary($result['customer'], true),
            'conversation'   => (new InboxConversationResource($fresh))->resolve($request),
        ], 'Đã cập nhật thông tin sang khách hàng CRM.');
    }

    /**
     * CHỨC NĂNG: Xác thực hội thoại hợp lệ (không phải phòng nội bộ) và trả về `InboxContact`.
     */
    protected function requireCustomerContact(InboxConversation $conversation): InboxContact
    {
        if ($this->customerLinks->isInternalConversation($conversation)) {
            throw ValidationException::withMessages([
                'conversation' => ['Không liên kết khách hàng CRM cho Phòng Train AI hoặc Phòng Điều hành.'],
            ]);
        }

        $contact = $conversation->contact;
        if (! $contact instanceof InboxContact) {
            throw ValidationException::withMessages([
                'contact' => ['Hội thoại chưa có thông tin liên hệ.'],
            ]);
        }

        $contact->loadMissing('customer');

        return $contact;
    }

    /**
     * CHỨC NĂNG: Tải lại hội thoại kèm `channel`, `contact.customer`, `tags` và metadata nhóm.
     */
    protected function reloadConversation(InboxConversation $conversation): InboxConversation
    {
        $fresh = $conversation->fresh(['channel', 'contact.customer', 'tags']) ?? $conversation;
        $fresh->contact?->setAttribute('include_customer_order_summary', true);
        $this->grouping->attachGroupMetadata($fresh);

        return $fresh;
    }
}
