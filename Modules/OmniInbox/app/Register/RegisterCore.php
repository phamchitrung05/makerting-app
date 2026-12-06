<?php

namespace Modules\OmniInbox\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Settings\OmniInboxSettings;
use Modules\Settings\Registries\SettingsRegistry;
use Modules\Taxonomy\Registries\TaxonomyRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký tích hợp nền của OmniInbox vào Taxonomy,
 * SettingsRegistry và PermissionRegistry.
 * =====================================================================
 *
 * Được `OmniInboxServiceProvider::boot()` gọi để đăng ký scope taxonomy
 * `omni_inbox`, class cài đặt `OmniInboxSettings` và bộ quyền module.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký vào `TaxonomyRegistry`, `SettingsRegistry`, `PermissionRegistry`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel `Container $app`.
 * - OUTPUT: void; side effect: đăng ký taxonomy scope, settings schema và permissions.
 * =====================================================================
 */
class RegisterCore implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký tích hợp module OmniInbox với Core/Identity/Settings/Taxonomy.
     * =====================================================================
     *
     * INPUT:
     * - $app: Container ứng dụng Laravel.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Đăng ký `omni_inbox` => `InboxConversation`, `OmniInboxSettings`, và 4 permissions.
     * =====================================================================
     */
    public function register(Container $app): void
    {
        if (class_exists(TaxonomyRegistry::class) && $app->bound(TaxonomyRegistry::class)) {
            $app->make(TaxonomyRegistry::class)->register('omni_inbox', InboxConversation::class);
        }

        if (class_exists(SettingsRegistry::class) && $app->bound(SettingsRegistry::class)) {
            $app->make(SettingsRegistry::class)->register(OmniInboxSettings::class);
        }

        if (class_exists(PermissionRegistry::class) && $app->bound(PermissionRegistry::class)) {
            $app->make(PermissionRegistry::class)->registerModule('omni_inbox', [
                'label'       => 'Hộp thư đa kênh (OmniInbox)',
                'permissions' => [
                    'omni_inbox.view'             => 'Xem danh sách kênh và hội thoại OmniInbox',
                    'omni_inbox.manage'           => 'Quản lý kênh, trả lời tin nhắn và dùng AI nháp',
                    'settings.omni_inbox.view'    => 'Xem cài đặt mặc định OmniInbox',
                    'settings.omni_inbox.manage'  => 'Chỉnh sửa cài đặt mặc định OmniInbox',
                ],
            ]);
        }
    }
}
