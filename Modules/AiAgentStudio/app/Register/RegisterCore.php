<?php

namespace Modules\AiAgentStudio\Register;

use Illuminate\Contracts\Container\Container;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Registries\SlugRegistry;
use Modules\Identity\Registries\PermissionRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký tích hợp của AiAgentStudio vào Core & Identity.
 * =====================================================================
 *
 * Khai báo alias slug `'ai_agent'` vào `SlugRegistry` và nhóm quyền
 * `'aiagentstudio'` vào `PermissionRegistry` với kiểm tra an toàn `bound()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký slug alias và nhóm quyền module.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (ghi cấu hình vào SlugRegistry và PermissionRegistry).
 * =====================================================================
 */
class RegisterCore implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký Slug alias và nhóm quyền của AiAgentStudio.
     * =====================================================================
     * INPUT: Container $app. OUTPUT: void.
     * SIDE EFFECT: cập nhật SlugRegistry và PermissionRegistry trong bộ nhớ.
     */
    public function register(Container $app): void
    {
        if (class_exists(SlugRegistry::class) && $app->bound(SlugRegistry::class)) {
            $app->make(SlugRegistry::class)->register('ai_agent', AiAgent::class);
        }

        if (class_exists(PermissionRegistry::class) && $app->bound(PermissionRegistry::class)) {
            $app->make(PermissionRegistry::class)->registerModule('aiagentstudio', [
                'label' => 'AI Agent Studio',
                'permissions' => [
                    'agent.view' => 'Xem danh sách và nhật ký AI Agent',
                    'agent.create' => 'Tạo mới AI Agent',
                    'agent.manage' => 'Chỉnh sửa và xóa AI Agent',
                    'agent.execute' => 'Chạy và thử nghiệm AI Agent',
                ],
            ]);
        }
    }
}
