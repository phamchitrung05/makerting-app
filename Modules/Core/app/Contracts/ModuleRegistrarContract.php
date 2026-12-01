<?php

namespace Modules\Core\Contracts;

use Illuminate\Contracts\Container\Container;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng chuẩn cho các lớp đăng ký liên module đặt
 * trong thư mục `Modules/<Module>/app/Register/`.
 * =====================================================================
 *
 * Mỗi module nghiệp vụ tách phần đăng ký sang các module nền/khác
 * (TaskCenter, Media, Settings, Slug, Taxonomy, Seo, Permission,
 * AiAgentStudio...) thành các class nhỏ trong `app/Register/`, tất cả
 * đều implement hợp đồng này để `ServiceProvider::boot()` gọi đồng nhất.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): thực thi đăng ký an toàn vào các Registry.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Service Container ($app).
 * - OUTPUT: void (ghi cấu hình/adapter vào các Registry tương ứng nếu đã bound).
 * =====================================================================
 */
interface ModuleRegistrarContract
{
    /**
     * Thực thi đăng ký tài nguyên của module hiện tại vào Registry đích.
     * Khuyến nghị kiểm tra `$app->bound(...)` / `class_exists(...)` cho các
     * module tùy chọn để tắt một module không làm lỗi toàn ứng dụng.
     */
    public function register(Container $app): void;
}
