<?php

namespace Modules\OmniInbox\Console;

use Illuminate\Console\Command;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Services\InboxCustomerLinkService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Artisan command `omni-inbox:link-customers` để đối soát
 * và tự động liên kết hàng loạt `inbox_contacts` cũ với bảng `customers`.
 * =====================================================================
 *
 * Chỉ gắn khi `phone_normalized` hợp lệ (bỏ qua `000...`, `< 7` số) và khớp
 * duy nhất 1 `Customer`. Bỏ qua các liên hệ chỉ thuộc phòng Train / Điều hành.
 * Hỗ trợ `--dry-run` để xem trước báo cáo mà không ghi DB.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(InboxCustomerLinkService $linkService): duyệt contact & in báo cáo.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Option `--dry-run`.
 * - OUTPUT: Báo cáo số contact đã khớp / trùng nhiều / chưa tìm thấy / bỏ qua.
 * =====================================================================
 */
class LinkCustomersCommand extends Command
{
    protected $signature = 'omni-inbox:link-customers {--dry-run : Xem trước kết quả đối soát, không ghi DB}';

    protected $description = 'Tự động liên kết các inbox_contacts chưa gắn CRM với bảng customers khi khớp duy nhất 1 SĐT';

    public function handle(InboxCustomerLinkService $linkService): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $stats = [
            'already_linked'   => 0,
            'linked'           => 0,
            'ambiguous'        => 0,
            'not_found'        => 0,
            'missing_phone'    => 0,
            'internal_skipped' => 0,
        ];

        $ambiguousRows = [];

        InboxContact::query()
            ->with(['conversations.channel'])
            ->orderBy('id')
            ->chunkById(100, function ($contacts) use ($linkService, $dryRun, &$stats, &$ambiguousRows): void {
                /** @var InboxContact $contact */
                foreach ($contacts as $contact) {
                    if ($contact->customer_id !== null) {
                        $stats['already_linked']++;

                        continue;
                    }

                    $conversations = $contact->conversations;
                    if ($conversations->isNotEmpty() && $conversations->every(static fn ($c): bool => $c->isInternalAssistantRoom())) {
                        $stats['internal_skipped']++;

                        continue;
                    }

                    $normalized = $contact->phone_normalized;
                    if (! $linkService->isMatchablePhone($normalized)) {
                        $stats['missing_phone']++;

                        continue;
                    }

                    $matches = $linkService->findByNormalizedPhone((string) $normalized);
                    if ($matches->count() === 1) {
                        if (! $dryRun) {
                            $linkService->autoLinkIfUnique($contact);
                        }
                        $stats['linked']++;

                        continue;
                    }

                    if ($matches->count() > 1) {
                        $stats['ambiguous']++;
                        $ambiguousRows[] = [
                            'contact_id' => $contact->id,
                            'name'       => (string) ($contact->display_name ?? ''),
                            'phone'      => (string) $normalized,
                            'matched'    => $matches->pluck('id')->implode(', '),
                        ];

                        continue;
                    }

                    $stats['not_found']++;
                }
            });

        $this->info($dryRun ? '[DRY-RUN] Báo cáo đối soát inbox_contacts ↔ customers:' : 'Kết quả liên kết inbox_contacts ↔ customers:');
        $this->table(
            ['Trạng thái', 'Số lượng'],
            [
                ['Đã liên kết trước đó', $stats['already_linked']],
                [$dryRun ? 'Sẽ tự động gắn (khớp 1)' : 'Đã tự động gắn (khớp 1)', $stats['linked']],
                ['Trùng ≥2 khách (cần chọn tay)', $stats['ambiguous']],
                ['Chưa có trong customers', $stats['not_found']],
                ['Chưa có SĐT / số 000...', $stats['missing_phone']],
                ['Bỏ qua (Phòng Train / Điều hành)', $stats['internal_skipped']],
            ],
        );

        if ($ambiguousRows !== []) {
            $this->warn('Danh sách contact trùng nhiều khách CRM:');
            $this->table(['Contact ID', 'Tên hiển thị', 'SĐT', 'Customer IDs trùng'], $ambiguousRows);
        }

        return self::SUCCESS;
    }
}
