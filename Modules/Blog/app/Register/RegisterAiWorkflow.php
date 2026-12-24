<?php

namespace Modules\Blog\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\WorkflowTriggerRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký Trigger biên tập bài viết của `Blog` vào
 * `WorkflowTriggerRegistryContract` (Tầng 0 Core) cho Task W10.
 * =====================================================================
 */
class RegisterAiWorkflow implements ModuleRegistrarContract
{
    public const TRIGGER_POST_DRAFT_REQUESTED = 'blog.post_draft_requested';

    public function register(Container $app): void
    {
        if (! $app->bound(WorkflowTriggerRegistryContract::class)) {
            return;
        }

        /** @var WorkflowTriggerRegistryContract $registry */
        $registry = $app->make(WorkflowTriggerRegistryContract::class);

        $registry->register(self::TRIGGER_POST_DRAFT_REQUESTED, [
            'label'       => 'Yêu cầu biên tập bài Blog SEO',
            'description' => 'Kích hoạt khi tạo yêu cầu viết bài Blog mới (kèm từ khóa mục tiêu, hồ sơ văn phong WritingStyle và bộ ảnh minh họa VisualStyle).',
            'module'      => 'blog',
        ]);
    }
}
