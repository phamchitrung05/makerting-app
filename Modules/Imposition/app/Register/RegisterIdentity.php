<?php

namespace Modules\Imposition\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Imposition\Settings\ImpositionSettings;
use Modules\Settings\Registries\SettingsRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký nhóm Settings `imposition` và phân quyền Spatie
 * `imposition.*` / `settings.imposition.*` vào Registry tầng dưới.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đăng ký `ImpositionSettings` vào `SettingsRegistry` và bộ quyền vào `PermissionRegistry`.
 * =====================================================================
 */
class RegisterIdentity implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Đưa nhóm cài đặt & quyền `imposition.*` vào Registry khi `boot()`.
     * INPUT : Container $app. OUTPUT: void. SIDE EFFECT: ghi đăng ký vào in-memory registry.
     */
    public function register(Container $app): void
    {
        if (class_exists(SettingsRegistry::class) && $app->bound(SettingsRegistry::class)) {
            $app->make(SettingsRegistry::class)->register(ImpositionSettings::class);
        }

        if (class_exists(PermissionRegistry::class) && $app->bound(PermissionRegistry::class)) {
            $app->make(PermissionRegistry::class)->registerModule('imposition', [
                'label'       => 'Bình File In Ấn (Imposition)',
                'permissions' => [
                    'imposition.view'            => 'Xem danh sách phiên bình file, khổ giấy và báo giá bình bài',
                    'imposition.create'          => 'Tạo phiên bình file mới, tải ảnh tem và xem trước bố cục',
                    'imposition.export'          => 'Xuất và tải file sản xuất PDF đa Layer, PLT máy bế, SVG',
                    'imposition.manage_presets'  => 'Quản lý khổ giấy chuẩn và tải lên phôi PDF bon / PLT mẫu',
                    'settings.imposition.view'   => 'Xem cài đặt lưu trữ & dọn file bình bài',
                    'settings.imposition.manage' => 'Sửa cài đặt lưu trữ & dọn file bình bài',
                ],
            ]);
        }
    }
}
