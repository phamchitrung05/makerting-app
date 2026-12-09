<?php

namespace Modules\Media\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Media\Settings\MediaStorageSettings;
use Modules\Settings\Registries\SettingsRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký nhóm Settings và phân quyền của module Media.
 * =====================================================================
 * Tập trung toàn bộ đăng ký với SettingsRegistry và PermissionRegistry
 * tại một nơi; khi Media mở rộng thêm các Settings group mới (vd cấu hình
 * upload, nén ảnh, watermark...), chỉ cần bổ sung vào $settingsClasses.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): Đăng ký Settings classes và quyền module 'media'.
 * =====================================================================
 */
class RegisterCore implements ModuleRegistrarContract
{
    /**
     * Danh sách Settings class thuộc module Media cần đăng ký vào SettingsRegistry.
     *
     * @var array<int, class-string>
     */
    private const SETTINGS_CLASSES = [
        MediaStorageSettings::class,
    ];

    /**
     * CHỨC NĂNG: Đăng ký các nhóm Settings và bộ quyền của module Media vào Registry nền.
     * INPUT: Container $app. OUTPUT: void.
     * SIDE EFFECT: Cập nhật SettingsRegistry và PermissionRegistry.
     */
    public function register(Container $app): void
    {
        if (class_exists(SettingsRegistry::class) && $app->bound(SettingsRegistry::class)) {
            /** @var SettingsRegistry $settingsRegistry */
            $settingsRegistry = $app->make(SettingsRegistry::class);

            foreach (self::SETTINGS_CLASSES as $settingsClass) {
                $settingsRegistry->register($settingsClass);
            }
        }

        if (class_exists(PermissionRegistry::class) && $app->bound(PermissionRegistry::class)) {
            /** @var PermissionRegistry $permissions */
            $permissions = $app->make(PermissionRegistry::class);
            $permissions->registerModule('media', [
                'label' => 'Quản lý Media',
                'permissions' => [
                    'media.view'              => 'Xem thư viện media',
                    'media.manage'            => 'Tải lên/sửa/xóa media',
                    'settings.storage.view'   => 'Xem cài đặt lưu trữ & Google Drive',
                    'settings.storage.manage' => 'Cấu hình lưu trữ & Google Drive',
                ],
            ]);
        }
    }
}
