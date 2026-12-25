<?php

namespace Modules\Imposition\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Identity\Registries\PermissionRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký nhóm phân quyền Spatie `imposition.*` vào
 * `PermissionRegistry` của module `Identity`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đăng ký 4 quyền `view`, `create`, `export`, `manage_presets`.
 * =====================================================================
 */
class RegisterIdentity implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Đưa nhóm quyền `imposition.*` vào `PermissionRegistry` khi `boot()`.
     * INPUT : Container $app. OUTPUT: void. SIDE EFFECT: ghi đăng ký vào in-memory registry.
     */
    public function register(Container $app): void
    {
        if (class_exists(PermissionRegistry::class) && $app->bound(PermissionRegistry::class)) {
            $app->make(PermissionRegistry::class)->registerModule('imposition', [
                'label'       => 'Bình File In Ấn (Imposition)',
                'permissions' => [
                    'imposition.view'           => 'Xem danh sách phiên bình file, khổ giấy và báo giá bình bài',
                    'imposition.create'         => 'Tạo phiên bình file mới, tải ảnh tem và xem trước bố cục',
                    'imposition.export'         => 'Xuất và tải file sản xuất PDF đa Layer, PLT máy bế, SVG',
                    'imposition.manage_presets' => 'Quản lý khổ giấy chuẩn và tải lên phôi PDF bon / PLT mẫu',
                ],
            ]);
        }
    }
}
