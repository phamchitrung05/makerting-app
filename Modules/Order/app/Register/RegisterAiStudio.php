<?php

namespace Modules\Order\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;
use Modules\Order\Ai\Entities\OrderItemQueryEntity;
use Modules\Order\Ai\Entities\OrderManagementQueryEntity;
use Modules\Order\Ai\Entities\OrderQueryEntity;
use Modules\Order\Ai\Reports\OrderReportMetricProvider;
use Modules\Order\Ai\Skills\OrderChatDraftAndQuoteSkill;
use Modules\Order\Ai\Tools\ListDueDebtsTool;
use Modules\Order\Ai\Tools\RenderOrderQuoteImageTool;
use Modules\Order\Ai\Tools\SendOrderDebtAlertTool;
use Modules\Order\Ai\Tools\UpsertChatDraftOrderTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký nguồn dữ liệu, chỉ số báo cáo, công cụ và kỹ năng
 * của module `order` vào AiAgentStudio.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đăng ký các entity truy vấn, metric báo cáo, tool và skill vào registry của Core.
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký toàn bộ phần mở rộng AI của module `Order` khi hệ thống boot.
     * =====================================================================
     * INPUT : Container $app.
     * OUTPUT: void.
     * SIDE EFFECT: Ghi đăng ký vào các registry tương ứng nếu đã bind trong container.
     * =====================================================================
     */
    public function register(Container $app): void
    {
        if ($app->bound(QueryableEntityRegistryContract::class)) {
            $registry = $app->make(QueryableEntityRegistryContract::class);
            $registry->register(new OrderQueryEntity());
            $registry->register(new OrderManagementQueryEntity());
            $registry->register(new OrderItemQueryEntity());
        }

        if ($app->bound(ReportMetricRegistryContract::class)) {
            $app->make(ReportMetricRegistryContract::class)
                ->register(new OrderReportMetricProvider());
        }

        if ($app->bound(AgentToolRegistryContract::class)) {
            $toolRegistry = $app->make(AgentToolRegistryContract::class);
            $toolRegistry->register(new RenderOrderQuoteImageTool());
            $toolRegistry->register(new UpsertChatDraftOrderTool());
            $toolRegistry->register(new SendOrderDebtAlertTool());
            $toolRegistry->register(new ListDueDebtsTool());
        }

        if ($app->bound(AgentSkillRegistryContract::class)) {
            $app->make(AgentSkillRegistryContract::class)
                ->register(new OrderChatDraftAndQuoteSkill());
        }
    }
}
