<?php

namespace Modules\Customer\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký event-listener của module Customer.
 * =====================================================================
 *
 * Quản lý ánh xạ Domain Event -> Listener của module Customer và kích hoạt
 * cơ chế auto-discover listener.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - configureEmailVerification(): giữ hook chuẩn của Laravel EventServiceProvider.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : mảng `$listen` ánh xạ event sang listener.
 * - OUTPUT: đăng ký listener vào Laravel Event Dispatcher khi boot.
 * =====================================================================
 */
class EventServiceProvider extends ServiceProvider
{
    /**
     * Bản đồ event handler của module Customer.
     *
     * @var array<string, array<int, string>>
     */
    protected $listen = [];

    /**
     * Cho phép Laravel tự phát hiện listener trong module.
     *
     * @var bool
     */
    protected static $shouldDiscoverEvents = true;

    /**
     * =====================================================================
     * CHỨC NĂNG: Hook cấu hình xác thực email (không sử dụng trong Customer).
     * =====================================================================
     *
     * INPUT: không. OUTPUT: void. SIDE EFFECT: không.
     * =====================================================================
     */
    protected function configureEmailVerification(): void {}
}
