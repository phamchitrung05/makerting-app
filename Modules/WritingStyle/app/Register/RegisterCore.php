<?php

namespace Modules\WritingStyle\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Registries\SlugRegistry;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Taxonomy\Registries\TaxonomyRegistry;
use Modules\WritingStyle\Models\WritingProfile;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký tích hợp nền của WritingStyle vào Core,
 * Taxonomy và Identity (Slug, Category/Tag morph, Phân quyền).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký SlugRegistry, TaxonomyRegistry, PermissionRegistry.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (cập nhật các Registry nền nếu module đích đang bật).
 * =====================================================================
 */
class RegisterCore implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Đăng ký alias morph và nhóm quyền của module WritingStyle.
     * INPUT: Container $app. OUTPUT: void.
     * SIDE EFFECT: cập nhật SlugRegistry, TaxonomyRegistry, PermissionRegistry.
     */
    public function register(Container $app): void
    {
        if (class_exists(SlugRegistry::class) && $app->bound(SlugRegistry::class)) {
            $app->make(SlugRegistry::class)->register('writing_profile', WritingProfile::class);
        }

        if (class_exists(TaxonomyRegistry::class) && $app->bound(TaxonomyRegistry::class)) {
            $app->make(TaxonomyRegistry::class)->register('writing_profile', WritingProfile::class);
        }

        if (class_exists(PermissionRegistry::class) && $app->bound(PermissionRegistry::class)) {
            $app->make(PermissionRegistry::class)->registerModule('writingstyle', [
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
}
