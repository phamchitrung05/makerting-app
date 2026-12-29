<?php

namespace Modules\VisualStyle\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Registries\SlugRegistry;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Settings\Registries\SettingsRegistry;
use Modules\Taxonomy\Registries\TaxonomyRegistry;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Settings\PinterestSettings;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký tích hợp nền của VisualStyle vào Core, Taxonomy
 * và Identity (Slug, Category/Tag morph, Phân quyền).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký SlugRegistry, TaxonomyRegistry, PermissionRegistry.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (ghi cấu hình vào các Registry nền tương ứng).
 * =====================================================================
 */
class RegisterCore implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký alias morph và nhóm quyền của module VisualStyle.
     * =====================================================================
     * INPUT: Container $app. OUTPUT: void.
     * SIDE EFFECT: cập nhật SlugRegistry, TaxonomyRegistry, PermissionRegistry.
     */
    public function register(Container $app): void
    {
        if (class_exists(SettingsRegistry::class) && $app->bound(SettingsRegistry::class)) {
            $app->make(SettingsRegistry::class)->register(PinterestSettings::class);
        }

        if (class_exists(SlugRegistry::class) && $app->bound(SlugRegistry::class)) {
            $app->make(SlugRegistry::class)->register('visual_style', VisualStyle::class);
        }

        if (class_exists(TaxonomyRegistry::class) && $app->bound(TaxonomyRegistry::class)) {
            $app->make(TaxonomyRegistry::class)->register('visual_style', VisualStyle::class);
        }

        if (class_exists(PermissionRegistry::class) && $app->bound(PermissionRegistry::class)) {
            $app->make(PermissionRegistry::class)->registerModule('visualstyle', [
                'label' => 'DNA Ảnh',
                'permissions' => [
                    'visual.style.view'         => 'Xem DNA ảnh',
                    'visual.style.create'       => 'Tạo/sửa DNA ảnh',
                    'visual.style.manage'       => 'Xóa DNA ảnh',
                    'settings.pinterest.view'   => 'Xem cài đặt kết nối Pinterest',
                    'settings.pinterest.manage' => 'Cấu hình kết nối Pinterest API v5',
                ],
            ]);
        }
    }
}
