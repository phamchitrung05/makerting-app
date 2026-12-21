<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Customer\Contracts\CustomerOrderSummaryContract;
use Modules\Customer\Models\Customer;
use Modules\Customer\Services\CustomerService;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service đồng bộ & liên kết `inbox_contacts` với bảng
 * khách hàng CRM `customers` (OmniInbox → Customer).
 * =====================================================================
 *
 * Quy tắc an toàn:
 * - Không liên kết cho phòng nội bộ (`is_training`, `is_executive_room`,
 *   kênh `is_executive_channel`).
 * - Bỏ qua SĐT rỗng, dưới 7 chữ số hoặc số placeholder dạng `000...` (hoặc toàn số `0`).
 * - Chỉ tự động gắn khi khớp duy nhất 1 `Customer` theo SĐT chuẩn hóa;
 *   nếu khớp từ 2 khách trở lên trả `ambiguous` để nhân viên chọn thủ công.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - isMatchablePhone(?string $phone): kiểm tra SĐT có hợp lệ để đối chiếu CRM không.
 * - isInternalConversation(?InboxConversation $conversation): kiểm tra phòng nội bộ AI.
 * - findByNormalizedPhone(string $normalizedPhone): tìm khách CRM khớp chính xác SĐT chuẩn hóa.
 * - findCandidates(?string $search, ?string $normalizedPhone, int $limit): tìm danh sách ứng viên.
 * - autoLinkIfUnique(InboxContact $contact, ?InboxConversation $conversation): tự gắn nếu khớp 1 khách.
 * - attemptSync(InboxConversation $conversation): xử lý nút `Đồng bộ` trên màn hình chat.
 * - linkManually(InboxContact $contact, Customer $customer): gắn thủ công 1 khách CRM.
 * - unlink(InboxContact $contact): gỡ liên kết CRM khỏi `inbox_contacts`.
 * - createAndLink(InboxContact $contact, array $payload): tạo mới khách CRM và gắn ngay.
 * - pushContactFields(InboxContact $contact, array $fields, bool $overwrite): đẩy `phone`/`address` sang CRM.
 * - formatCustomerSummary(Customer $customer, bool $withOrderMetrics): tuần tự hóa tóm tắt CRM.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation`, `InboxContact`, `Customer`, hoặc payload tạo khách/đồng bộ.
 * - OUTPUT: Mảng trạng thái liên kết + danh sách ứng viên hoặc model đã cập nhật.
 * =====================================================================
 */
class InboxCustomerLinkService
{
    public const SOURCE_AUTO_PHONE = 'auto_phone';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_CREATED_FROM_CHAT = 'created_from_chat';

    public function __construct(
        protected readonly CustomerService $customerService,
    ) {}

    /**
     * CHỨC NĂNG: Kiểm tra SĐT có đủ điều kiện để tự động so khớp CRM không
     * (loại bỏ rỗng, `< 7` số, toàn số `0` hoặc placeholder `000...`).
     * INPUT: ?string $phone. OUTPUT: bool.
     */
    public function isMatchablePhone(?string $phone): bool
    {
        $normalized = ContactPhoneNormalizerService::normalize($phone);
        if ($normalized === null) {
            return false;
        }

        if (str_starts_with($normalized, '000') || preg_match('/^0+$/', $normalized) === 1) {
            return false;
        }

        return true;
    }

    /**
     * CHỨC NĂNG: Kiểm tra hội thoại có phải Phòng Train AI hoặc Phòng Điều hành không.
     * INPUT: ?InboxConversation $conversation. OUTPUT: bool.
     */
    public function isInternalConversation(?InboxConversation $conversation): bool
    {
        if ($conversation === null) {
            return false;
        }

        $conversation->loadMissing('channel');

        return $conversation->isInternalAssistantRoom();
    }

    /**
     * CHỨC NĂNG: Tìm toàn bộ bản ghi `customers` có SĐT chuẩn hóa trùng khớp tuyệt đối.
     * INPUT: string $rawOrNormalizedPhone. OUTPUT: Collection<int, Customer>.
     *
     * @return Collection<int, Customer>
     */
    public function findByNormalizedPhone(string $rawOrNormalizedPhone): Collection
    {
        $target = ContactPhoneNormalizerService::normalize($rawOrNormalizedPhone);
        if ($target === null || ! $this->isMatchablePhone($target)) {
            return collect();
        }

        return Customer::query()
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->where('phone', 'not like', '000%')
            ->orderBy('id')
            ->get()
            ->filter(static function (Customer $customer) use ($target): bool {
                $candidateNormalized = ContactPhoneNormalizerService::normalize($customer->phone);

                return $candidateNormalized !== null && $candidateNormalized === $target;
            })
            ->values();
    }

    /**
     * CHỨC NĂNG: Tìm danh sách khách hàng CRM ứng viên (theo từ khóa hoặc SĐT liên hệ hiện tại).
     * INPUT: ?string $search, ?string $normalizedPhone, int $limit. OUTPUT: Collection<int, Customer>.
     *
     * @return Collection<int, Customer>
     */
    public function findCandidates(?string $search = null, ?string $normalizedPhone = null, int $limit = 20): Collection
    {
        $limit = max(1, min(50, $limit));
        $keyword = trim((string) $search);

        if ($keyword === '') {
            if ($normalizedPhone !== null && $this->isMatchablePhone($normalizedPhone)) {
                return $this->findByNormalizedPhone($normalizedPhone)->take($limit)->values();
            }

            return Customer::query()
                ->orderByDesc('last_order')
                ->orderByDesc('id')
                ->limit($limit)
                ->get();
        }

        $query = Customer::query()->search($keyword);
        $digitFragment = ContactPhoneNormalizerService::normalizeSearchFragment($keyword);

        $matches = $query->orderByDesc('is_active')->orderBy('name')->limit($limit)->get();

        if ($digitFragment !== null && $matches->count() < $limit) {
            $existingIds = $matches->pluck('id')->all();
            $phoneMatches = Customer::query()
                ->whereNotNull('phone')
                ->where('phone', '!=', '')
                ->when($existingIds !== [], static fn ($q) => $q->whereNotIn('id', $existingIds))
                ->orderBy('id')
                ->get()
                ->filter(static function (Customer $customer) use ($digitFragment): bool {
                    $digits = preg_replace('/\D+/', '', (string) $customer->phone) ?? '';
                    $normalized = ContactPhoneNormalizerService::normalize($customer->phone) ?? '';

                    return str_contains($digits, $digitFragment) || str_contains($normalized, $digitFragment);
                })
                ->take($limit - $matches->count());

            $matches = $matches->concat($phoneMatches)->values();
        }

        return $matches->values();
    }

    /**
     * CHỨC NĂNG: Tự động gắn `customer_id` khi liên hệ chưa liên kết và khớp duy nhất 1 `Customer`.
     * Không bao giờ ghi đè liên kết sẵn có và bỏ qua phòng nội bộ AI.
     *
     * @return array{status: string, customer: ?Customer, candidates: Collection<int, Customer>}
     */
    public function autoLinkIfUnique(InboxContact $contact, ?InboxConversation $conversation = null): array
    {
        if ($contact->customer_id !== null) {
            return [
                'status'     => 'already_linked',
                'customer'   => $contact->customer,
                'candidates' => collect(),
            ];
        }

        if ($this->isInternalConversation($conversation)) {
            return [
                'status'     => 'internal_skipped',
                'customer'   => null,
                'candidates' => collect(),
            ];
        }

        $normalized = $contact->phone_normalized ?? ContactPhoneNormalizerService::normalize($contact->phone);
        if (! $this->isMatchablePhone($normalized)) {
            return [
                'status'     => 'missing_phone',
                'customer'   => null,
                'candidates' => collect(),
            ];
        }

        $matches = $this->findByNormalizedPhone((string) $normalized);
        if ($matches->count() === 1) {
            /** @var Customer $customer */
            $customer = $matches->first();
            $this->attachCustomer($contact, $customer, self::SOURCE_AUTO_PHONE);

            return [
                'status'     => 'linked',
                'customer'   => $customer,
                'candidates' => $matches,
            ];
        }

        if ($matches->count() > 1) {
            return [
                'status'     => 'ambiguous',
                'customer'   => null,
                'candidates' => $matches,
            ];
        }

        return [
            'status'     => 'not_found',
            'customer'   => null,
            'candidates' => collect(),
        ];
    }

    /**
     * CHỨC NĂNG: Xử lý nút `Đồng bộ` trên khung chat:
     * - Nếu đã liên kết: tự bù các trường trống trên `Customer` và trả về danh sách trường khác nhau (nếu có).
     * - Nếu chưa liên kết: tự gắn nếu khớp 1 khách, trả `ambiguous` nếu trùng ≥2, `not_found`/`missing_phone` nếu chưa có.
     *
     * @return array<string, mixed>
     */
    public function attemptSync(InboxConversation $conversation): array
    {
        if ($this->isInternalConversation($conversation)) {
            throw ValidationException::withMessages([
                'conversation' => ['Không đồng bộ khách hàng CRM cho Phòng Train AI hoặc Phòng Điều hành.'],
            ]);
        }

        $contact = $conversation->contact;
        if (! $contact instanceof InboxContact) {
            throw ValidationException::withMessages([
                'contact' => ['Hội thoại chưa có thông tin liên hệ để đồng bộ.'],
            ]);
        }

        $contact->loadMissing('customer');

        if ($contact->customer instanceof Customer) {
            $syncResult = $this->fillBlankFieldsAndDetectDiffs($contact, $contact->customer);

            return [
                'status'        => 'already_linked',
                'filled_fields' => $syncResult['filled_fields'],
                'diffs'         => $syncResult['diffs'],
                'candidates'    => [],
                'customer'      => $this->formatCustomerSummary($contact->customer->fresh() ?? $contact->customer, true),
            ];
        }

        $normalized = $contact->phone_normalized ?? ContactPhoneNormalizerService::normalize($contact->phone);
        if (! $this->isMatchablePhone($normalized)) {
            return [
                'status'        => 'missing_phone',
                'filled_fields' => [],
                'diffs'         => [],
                'candidates'    => [],
                'customer'      => null,
            ];
        }

        $matches = $this->findByNormalizedPhone((string) $normalized);

        if ($matches->count() === 1) {
            /** @var Customer $customer */
            $customer = $matches->first();
            $this->attachCustomer($contact, $customer, self::SOURCE_AUTO_PHONE);
            $syncResult = $this->fillBlankFieldsAndDetectDiffs($contact, $customer);

            return [
                'status'        => 'linked',
                'filled_fields' => $syncResult['filled_fields'],
                'diffs'         => $syncResult['diffs'],
                'candidates'    => [],
                'customer'      => $this->formatCustomerSummary($customer->fresh() ?? $customer, true),
            ];
        }

        if ($matches->count() > 1) {
            return [
                'status'        => 'ambiguous',
                'filled_fields' => [],
                'diffs'         => [],
                'candidates'    => $this->formatCustomerList($matches, true),
                'customer'      => null,
            ];
        }

        return [
            'status'        => 'not_found',
            'filled_fields' => [],
            'diffs'         => [],
            'candidates'    => [],
            'customer'      => null,
        ];
    }

    /**
     * CHỨC NĂNG: Gắn thủ công một `Customer` vào `InboxContact` và tự bù trường trống trên CRM.
     */
    public function linkManually(InboxContact $contact, Customer $customer): InboxContact
    {
        return DB::transaction(function () use ($contact, $customer): InboxContact {
            $this->attachCustomer($contact, $customer, self::SOURCE_MANUAL);
            $this->fillBlankFieldsAndDetectDiffs($contact, $customer);

            return $contact->fresh('customer') ?? $contact;
        });
    }

    /**
     * CHỨC NĂNG: Gỡ liên kết CRM khỏi `InboxContact` (không xóa dữ liệu bên `customers`).
     */
    public function unlink(InboxContact $contact): InboxContact
    {
        $contact->forceFill([
            'customer_id'          => null,
            'customer_linked_at'   => null,
            'customer_link_source' => null,
        ])->save();

        return $contact->fresh() ?? $contact;
    }

    /**
     * CHỨC NĂNG: Tạo khách hàng CRM mới từ dữ liệu box chat rồi gắn `customer_id`.
     *
     * @param  array<string, mixed>  $payload
     * @return array{contact: InboxContact, customer: Customer}
     */
    public function createAndLink(InboxContact $contact, array $payload): array
    {
        $name = trim((string) ($payload['name'] ?? $contact->display_name ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages([
                'name' => ['Vui lòng nhập tên khách hàng.'],
            ]);
        }

        $rawPhone = array_key_exists('phone', $payload)
            ? (string) ($payload['phone'] ?? '')
            : (string) ($contact->phone ?? '');
        $normalizedPhone = ContactPhoneNormalizerService::normalize($rawPhone);
        $phoneToSave = $normalizedPhone ?? trim($rawPhone);

        if ($phoneToSave !== '' && $this->isMatchablePhone($phoneToSave) && empty($payload['allow_duplicate_phone'])) {
            $existing = $this->findByNormalizedPhone($phoneToSave);
            if ($existing->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'phone' => ['Số điện thoại này đã tồn tại trong danh sách khách hàng CRM. Vui lòng chọn gắn khách cũ thay vì tạo mới.'],
                ]);
            }
        }

        return DB::transaction(function () use ($contact, $payload, $name, $phoneToSave): array {
            $customer = $this->customerService->create([
                'name'       => $name,
                'brand_name' => $payload['brand_name'] ?? null,
                'phone'      => $phoneToSave,
                'address'    => $payload['address'] ?? $contact->address,
                'note'       => $payload['note'] ?? $contact->notes,
                'is_active'  => true,
            ]);

            $this->attachCustomer($contact, $customer, self::SOURCE_CREATED_FROM_CHAT);

            return [
                'contact'  => $contact->fresh('customer') ?? $contact,
                'customer' => $customer,
            ];
        });
    }

    /**
     * CHỨC NĂNG: Đồng bộ các trường `phone`, `address` từ `InboxContact` sang `Customer` đã liên kết.
     *
     * @param  list<string>  $fields
     * @return array{updated_fields: list<string>, customer: Customer}
     */
    public function pushContactFields(InboxContact $contact, array $fields = ['phone', 'address'], bool $overwrite = false): array
    {
        $customer = $contact->customer;
        if (! $customer instanceof Customer) {
            throw ValidationException::withMessages([
                'customer' => ['Hội thoại này chưa được liên kết với khách hàng CRM.'],
            ]);
        }

        $allowed = array_intersect($fields, ['phone', 'address']);
        $updates = [];

        if (in_array('phone', $allowed, true)) {
            $chatPhone = $contact->phone_normalized ?? ContactPhoneNormalizerService::normalize($contact->phone);
            $crmPhone = ContactPhoneNormalizerService::normalize($customer->phone);
            if ($chatPhone !== null && ($crmPhone === null || ($overwrite && $crmPhone !== $chatPhone))) {
                $updates['phone'] = $chatPhone;
            }
        }

        if (in_array('address', $allowed, true)) {
            $chatAddress = trim((string) ($contact->address ?? ''));
            $crmAddress = trim((string) ($customer->address ?? ''));
            if ($chatAddress !== '' && ($crmAddress === '' || ($overwrite && $crmAddress !== $chatAddress))) {
                $updates['address'] = $chatAddress;
            }
        }

        if ($updates !== []) {
            $customer = $this->customerService->update($customer, $updates);
        }

        return [
            'updated_fields' => array_keys($updates),
            'customer'       => $customer,
        ];
    }

    /**
     * CHỨC NĂNG: Tự điền các trường đang trống trên `Customer` và phát hiện các trường khác nhau giữa chat và CRM.
     *
     * @return array{filled_fields: list<string>, diffs: list<array{field: string, label: string, chat_value: string, crm_value: string}>}
     */
    public function fillBlankFieldsAndDetectDiffs(InboxContact $contact, Customer $customer): array
    {
        $updates = [];
        $diffs = [];

        $chatPhone = $contact->phone_normalized ?? ContactPhoneNormalizerService::normalize($contact->phone);
        $crmPhone = ContactPhoneNormalizerService::normalize($customer->phone);
        $crmPhoneRaw = trim((string) ($customer->phone ?? ''));
        $crmPhoneIsPlaceholder = $crmPhoneRaw === '' || ! $this->isMatchablePhone($crmPhoneRaw);

        if ($chatPhone !== null && $this->isMatchablePhone($chatPhone)) {
            if ($crmPhoneIsPlaceholder) {
                $updates['phone'] = $chatPhone;
            } elseif ($crmPhone !== $chatPhone) {
                $diffs[] = [
                    'field'      => 'phone',
                    'label'      => 'Số điện thoại',
                    'chat_value' => $chatPhone,
                    'crm_value'  => $crmPhoneRaw,
                ];
            }
        }

        $chatAddress = trim((string) ($contact->address ?? ''));
        $crmAddress = trim((string) ($customer->address ?? ''));
        if ($chatAddress !== '') {
            if ($crmAddress === '') {
                $updates['address'] = $chatAddress;
            } elseif (mb_strtolower($crmAddress) !== mb_strtolower($chatAddress)) {
                $diffs[] = [
                    'field'      => 'address',
                    'label'      => 'Địa chỉ',
                    'chat_value' => $chatAddress,
                    'crm_value'  => $crmAddress,
                ];
            }
        }

        if ($updates !== []) {
            $this->customerService->update($customer, $updates);
        }

        return [
            'filled_fields' => array_keys($updates),
            'diffs'         => $diffs,
        ];
    }

    /**
     * CHỨC NĂNG: Định dạng danh sách khách hàng CRM cho dialog chọn/gắn trên UI.
     *
     * @param  Collection<int, Customer>  $customers
     * @return list<array<string, mixed>>
     */
    public function formatCustomerList(Collection $customers, bool $withOrderMetrics = true): array
    {
        return $customers
            ->map(fn (Customer $customer): array => $this->formatCustomerSummary($customer, $withOrderMetrics))
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Tuần tự hóa tóm tắt 1 khách hàng CRM kèm chỉ số đơn hàng (nếu có `CustomerOrderSummaryContract`).
     *
     * @return array<string, mixed>
     */
    public function formatCustomerSummary(Customer $customer, bool $withOrderMetrics = false): array
    {
        $summary = [
            'id'           => (int) $customer->id,
            'name'         => (string) $customer->name,
            'brand_name'   => $customer->brand_name,
            'phone'        => (string) ($customer->phone ?? ''),
            'address'      => $customer->address,
            'note'         => $customer->note,
            'is_active'    => (bool) $customer->is_active,
            'last_order'   => $customer->last_order?->toIso8601String(),
            'orders_count' => null,
            'total_spent'  => null,
        ];

        if ($withOrderMetrics) {
            $orderSummary = $this->resolveOrderSummary();
            if ($orderSummary !== null) {
                $metrics = $orderSummary->summaryForCustomer((int) $customer->id);
                $summary['orders_count'] = (int) ($metrics['orders_count'] ?? 0);
                $summary['total_spent'] = (float) ($metrics['total_spent'] ?? 0);
            }
        }

        return $summary;
    }

    /**
     * CHỨC NĂNG: Gắn khóa ngoại `customer_id` và metadata nguồn gắn lên `InboxContact`.
     */
    protected function attachCustomer(InboxContact $contact, Customer $customer, string $source): void
    {
        $contact->forceFill([
            'customer_id'          => (int) $customer->id,
            'customer_linked_at'   => now(),
            'customer_link_source' => $source,
        ])->save();
    }

    /**
     * CHỨC NĂNG: Lấy contract thống kê đơn hàng nếu module `Order` đang được bind.
     */
    protected function resolveOrderSummary(): ?CustomerOrderSummaryContract
    {
        return app()->bound(CustomerOrderSummaryContract::class)
            ? app(CustomerOrderSummaryContract::class)
            : null;
    }
}
