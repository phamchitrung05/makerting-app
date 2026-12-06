<?php

namespace Modules\OmniInbox\Register;

use Illuminate\Contracts\Container\Container;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\OmniInbox\Ai\Skills\SalesConsultationSkill;
use Modules\OmniInbox\Ai\Tools\EscalateToStaffTool;
use Modules\OmniInbox\Ai\Tools\GetConversationContextTool;
use Modules\OmniInbox\Ai\Tools\SearchApprovedQaTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký Tools, Skill và Agent Preset của OmniInbox vào
 * AiAgentStudio một cách an toàn (`class_exists` / `$app->bound`).
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    public function register(Container $app): void
    {
        if ($app->bound(AgentToolRegistryContract::class)) {
            /** @var AgentToolRegistryContract $toolRegistry */
            $toolRegistry = $app->make(AgentToolRegistryContract::class);
            $toolRegistry->register(new GetConversationContextTool());
            $toolRegistry->register(new SearchApprovedQaTool());
            $toolRegistry->register(new EscalateToStaffTool());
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
    }
}
