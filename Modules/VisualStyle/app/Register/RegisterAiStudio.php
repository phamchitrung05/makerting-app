<?php

namespace Modules\VisualStyle\Register;

use Illuminate\Contracts\Container\Container;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\VisualStyle\Ai\Presets\VisualStyleArtDirectorPreset;
use Modules\VisualStyle\Ai\Presets\VisualStyleDnaAnalyzerPreset;
use Modules\VisualStyle\Ai\Skills\LandscapePhotographySkill;
use Modules\VisualStyle\Ai\Tools\GetVisualStyleDnaTool;
use Modules\VisualStyle\Ai\Tools\ListVisualStylesTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký Tools, Skills và Agent Presets của VisualStyle
 * vào module AiAgentStudio một cách an toàn.
 * =====================================================================
 *
 * Kiểm tra đầy đủ `$app->bound(...)` và `class_exists(...)` để khi tắt
 * `AiAgentStudio` thì `VisualStyle` vẫn khởi động độc lập không bị lỗi.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký Tools, Skills và Presets cho AI Agent.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (cập nhật AgentToolRegistry, AgentSkillRegistry, AgentPresetRegistry).
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Cắm Tools, Skills và Presets của VisualStyle vào AiAgentStudio.
     * =====================================================================
     * INPUT: Container $app. OUTPUT: void.
     * SIDE EFFECT: ghi vào 3 Registry của AiAgentStudio nếu module đang bật.
     */
    public function register(Container $app): void
    {
        if ($app->bound(AgentToolRegistryContract::class)) {
            $toolRegistry = $app->make(AgentToolRegistryContract::class);
            $toolRegistry->register(new ListVisualStylesTool());
            $toolRegistry->register(new GetVisualStyleDnaTool());
        }

        if ($app->bound(AgentSkillRegistryContract::class)) {
            $skillRegistry = $app->make(AgentSkillRegistryContract::class);
            $skillRegistry->register(new LandscapePhotographySkill());
        }

        if (class_exists(AgentPresetRegistry::class) && $app->bound(AgentPresetRegistry::class)) {
            $presetRegistry = $app->make(AgentPresetRegistry::class);
            $presetRegistry->register(new VisualStyleDnaAnalyzerPreset());
            $presetRegistry->register(new VisualStyleArtDirectorPreset());
        }
    }
}
