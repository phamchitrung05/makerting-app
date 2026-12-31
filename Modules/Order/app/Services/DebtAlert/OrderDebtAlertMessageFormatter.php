<?php

namespace Modules\Order\Services\DebtAlert;

use Modules\Order\DTOs\DueDebtOrderDto;
use Modules\Order\Services\CustomerNotice\OrderNoticeConfig;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Soạn nội dung tin báo nợ gửi chủ shop (`OrderDebtAlertMessageFormatter`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - format(): dựng toàn bộ tin từ danh sách đơn.
 * - sanitizeCustomerName(): làm sạch tên khách (xóa xuống dòng, mặc định "Khách lẻ").
 * - formatMoney(): định dạng số tiền dạng `208.000đ`.
 * =====================================================================
 */
class OrderDebtAlertMessageFormatter
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Soạn nội dung tin nhắn báo nợ tổng hợp cho chủ shop.
     * =====================================================================
     * INPUT : list<DueDebtOrderDto> $items, int $days, int $overflowCount.
     * OUTPUT: string nội dung tin tiếng Việt sẵn sàng gửi vào phòng Điều hành.
     * SIDE EFFECT: Không có.
     * =====================================================================
     *
     * @param  list<DueDebtOrderDto>  $items
     */
    public function format(array $items, int $days, int $overflowCount): string
    {
        $lines = [
            sprintf('Có %d đơn đã giao từ %d ngày trở lên mà khách chưa trả đủ:', count($items), $days),
        ];

        $totalRemaining = 0.0;

        foreach ($items as $index => $item) {
            $order = $item->order;
            $orderCode = trim((string) $order->order_code) !== '' ? (string) $order->order_code : ('#' . $order->id);
            $customerName = $this->sanitizeCustomerName($order->customer?->name);
            $deliveredLabel = $item->deliveredAt
                ->copy()
                ->timezone(OrderNoticeConfig::TIMEZONE)
                ->format('d/m');

            $totalRemaining += $item->remainingAmount;

            $lines[] = sprintf(
                '%d. %s – %s – giao %s – còn thiếu %s',
                $index + 1,
                $orderCode,
                $customerName,
                $deliveredLabel,
                $this->formatMoney($item->remainingAmount),
            );
        }

        $lines[] = sprintf('Tổng còn thiếu: %s', $this->formatMoney($totalRemaining));

        if ($overflowCount > 0) {
            $lines[] = sprintf('Còn %d đơn nữa, mai em báo tiếp.', $overflowCount);
        }

        return implode("\n", $lines);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Làm sạch tên khách hàng (xóa ký tự xuống dòng, rỗng thì trả "Khách lẻ").
     * =====================================================================
     * INPUT : ?string $name.
     * OUTPUT: string.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function sanitizeCustomerName(?string $name): string
    {
        $clean = trim((string) preg_replace('/\s*[\r\n]+\s*/', ' ', (string) $name));

        return $clean !== '' ? $clean : 'Khách lẻ';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Định dạng số tiền VND dạng phân tách hàng nghìn bằng dấu chấm kèm `đ`.
     * =====================================================================
     * INPUT : float $amount.
     * OUTPUT: string (vd `208.000đ`).
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function formatMoney(float $amount): string
    {
        return number_format((float) round($amount), 0, ',', '.') . 'đ';
    }
}
