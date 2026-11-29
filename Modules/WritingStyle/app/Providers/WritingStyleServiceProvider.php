<?php

namespace Modules\WritingStyle\Providers;

use Modules\Identity\Registries\PermissionRegistry;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động của module WritingStyle.
 * =====================================================================
 *
 * Khung module sạch sau khi reset toàn bộ mã nguồn cũ. Chịu trách nhiệm
 * nạp các provider con (`EventServiceProvider`, `RouteServiceProvider`)
 * và giữ khai báo nhóm quyền chuẩn của module trong `PermissionRegistry`.
 * Các binding Agent, Compiler, SlugRegistry và TaskRunAdapterRegistry
 * sẽ được đăng ký lại khi xây dựng kiến trúc mới.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): Gọi parent::register() khởi tạo container cho module.
 * - boot(): Nạp tài nguyên module và đăng ký nhóm quyền trong PermissionRegistry.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Cấu hình module và container ứng dụng.
 * - OUTPUT: Đăng ký provider con và quyền module vào ứng dụng.
 * =====================================================================
 */
class WritingStyleServiceProvider extends ModuleServiceProvider
{
    /**
     * Tên module PascalCase.
     */
    protected string $name = 'WritingStyle';

    /**
     * Tên alias chữ thường cho config/view (`writingstyle`).
     */
    protected string $nameLower = 'writingstyle';

    /**
     * Danh sách provider con của module.
     *
     * @var string[]
     */
    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký binding dịch vụ của module vào container
     * =====================================================================
     *
     * INPUT: Không có tham số.
     * OUTPUT: void.
     * SIDE EFFECT: Gọi parent::register().
     * =====================================================================
     */
    public function register(): void
    {
        parent::register();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi động module và giữ khai báo quyền trong PermissionRegistry
     * =====================================================================
     *
     * INPUT: Không có tham số.
     * OUTPUT: void.
     * SIDE EFFECT: Đăng ký nhóm quyền `writingstyle` vào PermissionRegistry.
     * =====================================================================
     */
    public function boot(): void
    {
        parent::boot();

        $this->app->make(PermissionRegistry::class)->registerModule('writingstyle', [
            'label' => 'DNA Văn phong',
            'permissions' => [
                'writing.profile.view'   => 'Xem văn phong',
                'writing.profile.create' => 'Tạo/sửa văn phong',
                'writing.profile.manage' => 'Xóa văn phong',
                'writing.evaluate'       => 'Giải mã & viết thử DNA',
            ],
        ]);
    }
}
