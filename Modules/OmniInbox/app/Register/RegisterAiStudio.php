<?php

namespace Modules\OmniInbox\Register;

use Illuminate\Contracts\Container\Container;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\Core\Contracts\AgentDispatchRegistryContract;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;
use Modules\OmniInbox\Ai\Dispatch\SalesConsultantDispatchHandler;
use Modules\OmniInbox\Ai\Entities\InboxConversationQueryEntity;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\OmniInbox\Ai\Reports\OmniInboxReportMetricProvider;
use Modules\OmniInbox\Ai\Skills\SalesConsultationSkill;
use Modules\OmniInbox\Ai\Tools\ArchiveMessageMediaTool;
use Modules\OmniInbox\Ai\Tools\EscalateToStaffTool;
use Modules\OmniInbox\Ai\Tools\GetConversationContextTool;
use Modules\OmniInbox\Ai\Tools\ReplyQuoteTool;
use Modules\OmniInbox\Ai\Tools\SearchApprovedQaTool;
use Modules\OmniInbox\Ai\Tools\SearchInboxMessagesTool;
use Modules\OmniInbox\Ai\Tools\SendInboxMessageTool;
use Modules\OmniInbox\Ai\Tools\UpdateContactInfoTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký Tools, Skill và Agent Preset của OmniInbox vào
 * AiAgentStudio một cách an toàn (`class_exists` / `$app->bound`).
 * =====================================================================
 *
 * Bảo đảm OmniInbox giao tiếp với `Modules/AiAgentStudio` qua Registry
 * mà không gây lỗi phụ thuộc khi module AI chưa bật hoặc đang test cô lập.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký 3 Tools, 1 Skill và 1 Preset vào registries.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel `Container $app`.
 * - OUTPUT: void; side effect: đưa Tools, `SalesConsultationSkill`, `SalesConsultantPreset`
 *           vào `AgentToolRegistryContract`, `AgentSkillRegistryContract`, `AgentPresetRegistry`.
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký toàn bộ AI artifacts của OmniInbox vào AiAgentStudio.
     * =====================================================================
     *
     * INPUT:
     * - $app: Container ứng dụng Laravel.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Đăng ký `GetConversationContextTool`, `SearchApprovedQaTool`, `EscalateToStaffTool`,
     *   `SalesConsultationSkill` và `SalesConsultantPreset`.
     * =====================================================================
     */
    public function register(Container $app): void
    {
        if ($app->bound(AgentToolRegistryContract::class)) {
            /** @var AgentToolRegistryContract $toolRegistry */
            $toolRegistry = $app->make(AgentToolRegistryContract::class);
            $toolRegistry->register(new GetConversationContextTool());
            $toolRegistry->register(new SearchApprovedQaTool());
            $toolRegistry->register(new SearchInboxMessagesTool());
            $toolRegistry->register(new ArchiveMessageMediaTool());
            $toolRegistry->register(new SendInboxMessageTool());
            $toolRegistry->register(new EscalateToStaffTool());
            $toolRegistry->register(new UpdateContactInfoTool());
            $toolRegistry->register(new ReplyQuoteTool());
        }

        if ($app->bound(AgentSkillRegistryContract::class)) {
            /** @var AgentSkillRegistryContract $skillRegistry */
            $skillRegistry = $app->make(AgentSkillRegistryContract::class);
            $skillRegistry->register(new SalesConsultationSkill());
        }

        if (class_exists(AgentPresetRegistry::class) && $app->bound(AgentPresetRegistry::class)) {
            /** @var AgentPresetRegistry $presetRegistry */
            $presetRegistry = $app->make(AgentPresetRegistry::class);
            $presetRegistry->register(new SalesConsultantPreset());
        }

        if ($app->bound(QueryableEntityRegistryContract::class)) {
            /** @var QueryableEntityRegistryContract $entityRegistry */
            $entityRegistry = $app->make(QueryableEntityRegistryContract::class);
            $entityRegistry->register(new InboxConversationQueryEntity());
        }

        if ($app->bound(ReportMetricRegistryContract::class)) {
            $app->make(ReportMetricRegistryContract::class)
                ->register(new OmniInboxReportMetricProvider());
        }

        if ($app->bound(AgentDispatchRegistryContract::class)) {
            $app->make(AgentDispatchRegistryContract::class)
                ->register(new SalesConsultantDispatchHandler());
        }
    }
}
