<?php

namespace Modules\SocialPublisher\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\WorkflowTriggerRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký Trigger xuất bản đa kênh của `SocialPublisher`
 * vào `WorkflowTriggerRegistryContract` (Tầng 0 Core) cho Task W10.
 * =====================================================================
 */
class RegisterAiWorkflow implements ModuleRegistrarContract
{
    public const TRIGGER_CAMPAIGN_PUBLISH_READY = 'social.campaign_publish_ready';

    public function register(Container $app): void
    {
        if (! $app->bound(WorkflowTriggerRegistryContract::class)) {
            return;
        }

        /** @var WorkflowTriggerRegistryContract $registry */
        $registry = $app->make(WorkflowTriggerRegistryContract::class);

        $registry->register(self::TRIGGER_CAMPAIGN_PUBLISH_READY, [
            'label'       => 'Chiến dịch sẵn sàng đăng Đa kênh (Social)',
            'description' => 'Kích hoạt khi bài viết & hình ảnh đã qua Cổng duyệt để chuyển thể nội dung và xuất bản lên Facebook, YouTube, TikTok.',
            'module'      => 'social_publisher',
        ]);
    }
}
