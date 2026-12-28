<?php

namespace Modules\VisualStyle\Register;

use Illuminate\Contracts\Container\Container;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\VisualStyle\Ai\Entities\VisualStyleQueryEntity;
use Modules\VisualStyle\Ai\Presets\VisualStyleArtDirectorPreset;
use Modules\VisualStyle\Ai\Presets\VisualStyleDnaAnalyzerPreset;
use Modules\VisualStyle\Ai\Presets\VisualStyleDnaV2AnalyzerPreset;
use Modules\VisualStyle\Ai\Skills\LandscapePhotographySkill;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký QueryableEntity, Skills và Agent Presets của
 * VisualStyle vào module AiAgentStudio một cách an toàn.
 * =====================================================================
 *
 * Kiểm tra đầy đủ `$app->bound(...)` và `class_exists(...)` để khi tắt
 * `AiAgentStudio` thì `VisualStyle` vẫn khởi động độc lập không bị lỗi.
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Cắm `VisualStyleQueryEntity`, Skills và Presets vào AiAgentStudio.
     */
    public function register(Container $app): void
    {
        if ($app->bound(QueryableEntityRegistryContract::class)) {
            $app->make(QueryableEntityRegistryContract::class)
                ->register(new VisualStyleQueryEntity());
        }

        if ($app->bound(AgentSkillRegistryContract::class)) {
            $skillRegistry = $app->make(AgentSkillRegistryContract::class);
            $skillRegistry->register(new LandscapePhotographySkill());
        }

        if (class_exists(AgentPresetRegistry::class) && $app->bound(AgentPresetRegistry::class)) {
            $presetRegistry = $app->make(AgentPresetRegistry::class);
            $presetRegistry->register(new VisualStyleDnaAnalyzerPreset());
            $presetRegistry->register(new VisualStyleDnaV2AnalyzerPreset());
            $presetRegistry->register(new VisualStyleArtDirectorPreset());
        }
    }
}
