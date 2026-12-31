<?php

namespace Modules\Order\Console;

use Illuminate\Console\Command;
use Modules\Order\Services\DebtAlert\OrderDebtAlertService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lệnh Artisan gửi tin báo tổng hợp các đơn nợ quá hạn
 * sau giao hàng vào phòng Điều hành của chủ shop.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(): gọi `OrderDebtAlertService::sendDailyAlert()`, in kết quả tiếng Việt và trả `SUCCESS`.
 * =====================================================================
 */
class SendOrderDebtAlertCommand extends Command
{
    protected $signature = 'order:send-debt-alert';

    protected $description = 'Gửi tin báo tổng hợp các đơn đã giao quá hạn chưa thanh toán đủ vào phòng Điều hành.';

    /**
     * =====================================================================
     * CHỨC NĂNG: Chạy tổng hợp báo nợ hằng ngày và in tóm tắt kết quả bằng tiếng Việt.
     * =====================================================================
     * INPUT : OrderDebtAlertService $debtAlertService.
     * OUTPUT: int (`Command::SUCCESS` khi không phát sinh lỗi bất ngờ).
     * SIDE EFFECT: Có thể gửi tin vào phòng Điều hành và ghi bảng `order_debt_alerts`.
     * =====================================================================
     */
    public function handle(OrderDebtAlertService $debtAlertService): int
    {
        $result = $debtAlertService->sendDailyAlert();

        if ($result['sent']) {
            $message = $result['remaining'] > 0
                ? sprintf(
                    'Đã gửi báo nợ cho %d đơn (còn %d đơn để hôm sau báo tiếp).',
                    $result['count'],
                    $result['remaining'],
                )
                : sprintf('Đã gửi báo nợ cho %d đơn.', $result['count']);

            $this->info($message);

            return self::SUCCESS;
        }

        $notice = match ($result['reason']) {
            'disabled'           => 'Cảnh báo nợ đang tắt trong cài đặt, không gửi tin.',
            'nothing_due'        => 'Không có đơn nợ quá hạn nào cần báo.',
            'owner_room_missing' => 'Chưa có phòng Điều hành để gửi tin báo nợ.',
            default              => sprintf('Không gửi được tin báo nợ (lý do: %s).', (string) ($result['reason'] ?? 'không rõ')),
        };

        $this->info($notice);

        return self::SUCCESS;
    }
}
