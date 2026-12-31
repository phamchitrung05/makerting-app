<?php

namespace Modules\Order\Services\CustomerNotice;

use Illuminate\Support\Carbon;
use Modules\Core\Services\QuietHoursCalculator;
use Modules\Order\Enums\OrderNoticeMode;
use Modules\Order\Enums\OrderNoticeType;
use Modules\Order\Settings\OrderNoticeSettings;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Nơi duy nhất đọc cài đặt tin báo đơn hàng (`OrderNoticeConfig`).
 * =====================================================================
 *
 * Đọc nhóm settings `order_notices`; bảng chưa seed hoặc thiếu key thì dùng mặc
 * định trong `config/setting.php`. Không giữ cache riêng để worker chạy lâu vẫn
 * thấy cài đặt mới; KHÔNG bind class này thành singleton.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - mode() / delayMinutes() / template(): cài đặt tin báo khách.
 * - nextAllowedSendAt(): dời một mốc gửi ra khỏi khung giờ nghỉ.
 * - debtAlertEnabled() / debtAlertDays(): cài đặt báo nợ cho chủ shop.
 * - get(): đọc một key kèm giá trị dự phòng.
 * =====================================================================
 */
class OrderNoticeConfig
{
    /** Múi giờ của shop; ứng dụng chạy UTC. */
    public const TIMEZONE = 'Asia/Ho_Chi_Minh';

    /** CHỨC NĂNG: Tiêm bộ tính khung giờ nghỉ dùng chung. INPUT: QuietHoursCalculator. OUTPUT: instance. */
    public function __construct(
        private readonly QuietHoursCalculator $quietHours,
    ) {}

    /**
     * CHỨC NĂNG: Chế độ của một loại tin; công tắc tổng trong config tắt thì luôn là `off`.
     * INPUT: OrderNoticeType $type. OUTPUT: OrderNoticeMode.
     */
    public function mode(OrderNoticeType $type): OrderNoticeMode
    {
        if (! (bool) config('order.customer_notices.enabled', true)) {
            return OrderNoticeMode::Off;
        }

        return OrderNoticeMode::tryFrom((string) $this->get($type->value . '_mode')) ?? OrderNoticeMode::Manual;
    }

    /** CHỨC NĂNG: Số phút chờ trước khi soạn tin. INPUT: không. OUTPUT: int (>= 0). */
    public function delayMinutes(): int
    {
        return max(0, (int) $this->get('delay_minutes'));
    }

    /**
     * CHỨC NĂNG: Lấy mẫu tin; mẫu bị để trống thì dùng mẫu mặc định.
     * INPUT: string $key (vd `delivered_paid`). OUTPUT: string.
     */
    public function template(string $key): string
    {
        $value = $this->get('template_' . $key);
        if (is_string($value) && trim($value) !== '') {
            return $value;
        }

        return (string) (OrderNoticeSettings::defaults()['template_' . $key] ?? '');
    }

    /**
     * CHỨC NĂNG: Mốc gần nhất được phép tự gửi, tính từ `$candidate` (rơi vào giờ nghỉ thì dời tới hết giờ nghỉ).
     * INPUT: Carbon $candidate. OUTPUT: Carbon (cùng múi giờ với đầu vào).
     */
    public function nextAllowedSendAt(Carbon $candidate): Carbon
    {
        $end = (string) $this->get('quiet_hours_end');

        return $this->quietHours->adjust($candidate, [
            'enabled'      => (bool) $this->get('quiet_hours_enabled'),
            'start'        => (string) $this->get('quiet_hours_start'),
            'end'          => $end,
            'resume_after' => $end,
            'timezone'     => self::TIMEZONE,
        ]);
    }

    /** CHỨC NĂNG: Có báo nợ cho chủ shop hay không. INPUT: không. OUTPUT: bool. */
    public function debtAlertEnabled(): bool
    {
        return (bool) $this->get('debt_alert_enabled');
    }

    /** CHỨC NĂNG: Số ngày sau khi giao thì báo nợ. INPUT: không. OUTPUT: int (>= 1). */
    public function debtAlertDays(): int
    {
        return max(1, (int) $this->get('debt_alert_days'));
    }

    /**
     * CHỨC NĂNG: Đọc một key trong nhóm `order_notices`, lỗi hoặc thiếu thì lấy mặc định.
     * INPUT: string $key. OUTPUT: mixed.
     */
    private function get(string $key): mixed
    {
        try {
            $value = app(OrderNoticeSettings::class)->toArray()[$key] ?? null;
        } catch (Throwable) {
            $value = null;
        }

        return $value ?? (OrderNoticeSettings::defaults()[$key] ?? null);
    }
}
