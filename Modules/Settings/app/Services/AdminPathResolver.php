<?php

namespace Modules\Settings\Services;

use Illuminate\Support\Facades\Route;
use Modules\Settings\Settings\GeneralSettings;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản lý đường dẫn khu quản trị mà người dùng nhìn thấy.
 * =====================================================================
 * Bên trong hệ thống luôn dùng `/admin`. Chỉ địa chỉ bên ngoài thay đổi theo
 * cài đặt `site.admin_path`, nên route, tên route và cache route giữ nguyên.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - current(): đường dẫn đang dùng, lỗi đọc cài đặt thì về `admin`.
 * - external(): đổi link nội bộ `/admin/...` sang địa chỉ bên ngoài.
 * - isValidFormat() / isReserved(): kiểm tra tên trước khi lưu.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Cài đặt `site.admin_path` → tên đường dẫn, link bên ngoài.
 * =====================================================================
 */
class AdminPathResolver
{
    /** @var string Tiền tố cố định trong route, Vue Router và mọi link nội bộ. */
    public const INTERNAL = 'admin';

    /** @var string Chữ thường không dấu, số và gạch ngang; 3-40 ký tự, không bắt đầu/kết thúc bằng gạch. */
    private const FORMAT = '/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]\z/';

    /** @var list<string> Tên giữ cho máy chủ và các trang public sẽ dựng. */
    private const RESERVED = [
        'api', 'build', 'media', 'storage', 'sanctum', 'broadcasting', 'login', 'vendor', 'assets', 'images',
        'san-pham', 'dich-vu', 'blog', 'tin-tuc', 'lien-he', 'gioi-thieu', 'bao-gia', 'don-hang', 'gio-hang', 'tra-cuu',
    ];

    /**
     * CHỨC NĂNG: Lấy đường dẫn quản trị đang dùng.
     * INPUT : không. OUTPUT: string không có dấu `/`. SIDE EFFECT: đọc bảng settings.
     * EXCEPTION: không ném lỗi; chưa migrate hoặc giá trị hỏng thì trả `admin` để không mất lối vào.
     */
    public function current(): string
    {
        try {
            $path = (string) app(GeneralSettings::class)->admin_path;
        } catch (Throwable) {
            return self::INTERNAL;
        }

        return $this->isValidFormat($path) ? $path : self::INTERNAL;
    }

    /**
     * CHỨC NĂNG: Đổi link nội bộ sang địa chỉ người dùng mở được.
     * INPUT : string $path, ví dụ `/admin/omni-inbox/channels?x=1`.
     * OUTPUT: string, ví dụ `/quan-ly/omni-inbox/channels?x=1`; link ngoài `/admin` giữ nguyên.
     */
    public function external(string $path): string
    {
        return preg_replace('~^/'.self::INTERNAL.'(?=[/?#]|\z)~', '/'.$this->current(), $path) ?? $path;
    }

    /** CHỨC NĂNG: Kiểm tra cách viết tên đường dẫn. INPUT: string. OUTPUT: bool. */
    public function isValidFormat(string $path): bool
    {
        return preg_match(self::FORMAT, $path) === 1;
    }

    /**
     * CHỨC NĂNG: Kiểm tra tên đã có trang, thư mục hoặc dịch vụ khác dùng chưa.
     * INPUT : string $path đã đúng cách viết. OUTPUT: bool. SIDE EFFECT: đọc danh sách route và thư mục public.
     */
    public function isReserved(string $path): bool
    {
        if ($path === self::INTERNAL) {
            return false;
        }
        if (in_array($path, self::RESERVED, true) || str_starts_with($path, 'phpmyadmin') || file_exists(public_path($path))) {
            return true;
        }
        foreach (Route::getRoutes() as $route) {
            if (explode('/', ltrim($route->uri(), '/'))[0] === $path) {
                return true;
            }
        }

        return false;
    }
}
