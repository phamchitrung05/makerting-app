<?php

namespace Modules\Product\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký event-listener của module Product.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - configureEmailVerification(): hook chuẩn của Laravel EventServiceProvider.
 * =====================================================================
 */
class EventServiceProvider extends ServiceProvider
{
    /** @var array<string, array<int, string>> */
    protected $listen = [];

    protected static $shouldDiscoverEvents = true;

    /**
     * CHỨC NĂNG: Hook cấu hình xác thực email (không sử dụng trong Product).
     * INPUT: không. OUTPUT: void. SIDE EFFECT: không.
     */
    protected function configureEmailVerification(): void {}
}
