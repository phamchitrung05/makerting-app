<?php

namespace Modules\ContentPlanner\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\WorkflowTriggerRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký Trigger chiến dịch nội dung của `ContentPlanner`
 * vào `WorkflowTriggerRegistryContract` (Tầng 0 Core) cho Task W10.
 * =====================================================================
 */
class RegisterAiWorkflow implements ModuleRegistrarContract
{
    public const TRIGGER_CAMPAIGN_SCHEDULED = 'content.campaign_scheduled';

    public function register(Container $app): void
    {
        if (! $app->bound(WorkflowTriggerRegistryContract::class)) {
            return;
        }

        /** @var WorkflowTriggerRegistryContract $registry */
        $registry = $app->make(WorkflowTriggerRegistryContract::class);

        $registry->register(self::TRIGGER_CAMPAIGN_SCHEDULED, [
            'label'       => 'Lịch chiến dịch Nội dung (ContentPlanner)',
            'description' => 'Kích hoạt chuỗi Đa Agent theo lịch chiến dịch: Nghiên cứu chủ đề → Viết bài (WritingStyle) → Tạo ảnh (VisualStyle) → Cổng chờ duyệt → Đăng đa kênh.',
            'module'      => 'content_planner',
            'config_fields' => [
                ['key' => 'target_channels', 'label' => 'Kênh xuất bản mặc định', 'type' => 'text', 'default' => 'blog,facebook,zalo'],
            ],
        ]);
    }
}
