<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\ConversationCustomerResolverContract;
use Modules\Core\Contracts\CustomerFuzzyMatcherContract;
use Modules\Core\Exceptions\PossibleDuplicateCustomerException;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cài đặt `ConversationCustomerResolverContract` cho
 * module `OmniInbox` bằng cách tái sử dụng `InboxCustomerLinkService`.
 * =====================================================================
 *
 * Thứ tự ưu tiên an toàn:
 * 1. Bỏ qua hội thoại không tồn tại hoặc phòng nội bộ (`is_training`, `is_executive_room`).
 * 2. Nếu `inbox_contact.customer_id` đã được gắn sẵn -> trả về ngay.
 * 3. Thử tự gắn theo SĐT duy nhất bằng `autoLinkIfUnique()`.
 * 4. Nếu chưa có và có `fallbackPhone` khớp duy nhất 1 khách CRM -> gắn luôn.
 * 5. Nếu vẫn chưa có khách CRM (và không bị trùng SĐT mơ hồ) -> tạo mới via `createAndLink()`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `conversationId` + fallback name/phone/address.
 * - OUTPUT: `?int` (`customers.id`) hoặc `null`.
 * =====================================================================
 */
class InboxConversationCustomerResolver implements ConversationCustomerResolverContract
{
    public function __construct(
        protected readonly InboxCustomerLinkService $linkService,
        protected readonly ?CustomerFuzzyMatcherContract $customerMatcher = null,
    ) {}

    /**
     * CHỨC NĂNG: Tìm, tự liên kết hoặc tạo mới khách CRM gắn với contact của hội thoại.
     * Chặn tạo khách trùng bằng khớp mờ tiếng Việt (`CustomerFuzzyMatcherContract`) khi contact chưa có SĐT.
     * INPUT: int $conversationId, ?string $fallbackName, ?string $fallbackPhone, ?string $fallbackAddress, bool $confirmCreateNew.
     * OUTPUT: ?int.
     */
    public function resolveOrCreateCustomerIdForConversation(
        int $conversationId,
        ?string $fallbackName = null,
        ?string $fallbackPhone = null,
        ?string $fallbackAddress = null,
        bool $confirmCreateNew = false,
    ): ?int {
        if ($conversationId <= 0) {
            return null;
        }

        $conversation = InboxConversation::query()
            ->with(['channel', 'contact'])
            ->find($conversationId);

        if ($conversation === null || $this->linkService->isInternalConversation($conversation)) {
            return null;
        }

        $contact = $conversation->contact;
        if (! $contact instanceof InboxContact) {
            return null;
        }

        // 1. Đã liên kết CRM sẵn -> dùng luôn.
        if (! empty($contact->customer_id)) {
            return (int) $contact->customer_id;
        }

        // 2. Thử tự động gắn theo SĐT của contact nếu duy nhất.
        $linked = $this->linkService->autoLinkIfUnique($contact, $conversation);
        if ($linked !== null && ! empty($linked->customer_id)) {
            return (int) $linked->customer_id;
        }

        // 3. Nếu contact chưa có SĐT khớp nhưng lời gọi có fallbackPhone -> kiểm tra khớp duy nhất.
        $cleanFallbackPhone = trim((string) ($fallbackPhone ?? ''));
        $effectivePhone = trim((string) ($contact->phone ?: $cleanFallbackPhone));
        if ($effectivePhone !== '' && $this->linkService->isMatchablePhone($effectivePhone)) {
            $matches = $this->linkService->findByNormalizedPhone($effectivePhone);
            if ($matches->count() === 1) {
                $attached = $this->linkService->linkManually($contact, $matches->first());

                return $attached->customer_id ? (int) $attached->customer_id : null;
            }
            if ($matches->count() > 1) {
                // Tránh tự tạo/gắn nhầm khi nhiều khách hàng dùng chung SĐT.
                return null;
            }
        }

        // 4. Tạo mới khách CRM và liên kết ngay vào contact.
        $effectiveName = trim((string) ($contact->display_name ?: ($fallbackName ?? '')));
        if ($effectiveName === '') {
            return null;
        }

        $effectiveAddress = trim((string) ($contact->address ?: ($fallbackAddress ?? '')));

        // 3.5. Chốt chặn chống tạo khách trùng bằng khớp mờ tên/SĐT tiếng Việt (vd Zalo "ĐĂNG THANH" chưa có SĐT vs CRM #276 "ĐĂNG THANH").
        if (! $confirmCreateNew) {
            $matcher = $this->customerMatcher ?? (
                interface_exists(CustomerFuzzyMatcherContract::class) && app()->bound(CustomerFuzzyMatcherContract::class)
                    ? app(CustomerFuzzyMatcherContract::class)
                    : null
            );
            if ($matcher !== null) {
                $candidates = $matcher->findPossibleDuplicates(
                    name: $effectiveName,
                    phone: $effectivePhone !== '' ? $effectivePhone : null,
                    limit: 5,
                    minScore: 0.75,
                );
                if ($candidates !== []) {
                    throw new PossibleDuplicateCustomerException(
                        requestedName: $effectiveName,
                        requestedPhone: $effectivePhone !== '' ? $effectivePhone : null,
                        candidates: $candidates,
                    );
                }
            }
        }

        try {
            $created = $this->linkService->createAndLink($contact, [
                'name'    => $effectiveName,
                'phone'   => $effectivePhone !== '' ? $effectivePhone : null,
                'address' => $effectiveAddress !== '' ? $effectiveAddress : null,
            ]);

            return (int) $created['customer']->id;
        } catch (ValidationException) {
            return null;
        }
    }
}
