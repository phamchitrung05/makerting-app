<?php

namespace Modules\VisualStyle\Register;

use Illuminate\Contracts\Container\Container;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\VisualStyle\Ai\Entities\VisualStyleQueryEntity;
use Modules\VisualStyle\Ai\Presets\VisualIngredientAnalyzerPreset;
use Modules\VisualStyle\Ai\Presets\VisualStyleArtDirectorPreset;
use Modules\VisualStyle\Ai\Presets\VisualStyleDnaAnalyzerPreset;
use Modules\VisualStyle\Ai\Skills\LandscapePhotographySkill;
use Modules\VisualStyle\Ai\Skills\PrintAnd2dDesignSkill;
use Modules\VisualStyle\Ai\Tools\ProposeVisualExplorationPackTool;
use Modules\VisualStyle\Ai\Tools\ResolveVisualStyleMixTool;
use Modules\VisualStyle\Ai\Tools\SearchVisualStyleTool;
use Modules\VisualStyle\Ai\Tools\SelectVisualTasteVariantTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký QueryableEntity, Tools (`visual_style.search`,
 * `visual_style.resolve_mix`, `visual_style.propose_exploration_pack`,
 * `visual_style.select_taste_variant`), Skills và Agent Presets của VisualStyle
 * vào module AiAgentStudio một cách an toàn.
 * =====================================================================
 *
 * Kiểm tra đầy đủ `$app->bound(...)` và `class_exists(...)` để khi tắt
 * `AiAgentStudio` thì `VisualStyle` vẫn khởi động độc lập không bị lỗi.
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Cắm `VisualStyleQueryEntity`, Tools V2, Skills và Presets vào AiAgentStudio.
     */
    public function register(Container $app): void
    {
        if ($app->bound(QueryableEntityRegistryContract::class)) {
            $app->make(QueryableEntityRegistryContract::class)
                ->register(new VisualStyleQueryEntity());
        }

        if ($app->bound(AgentToolRegistryContract::class)) {
            $toolRegistry = $app->make(AgentToolRegistryContract::class);
            $toolRegistry->register(new SearchVisualStyleTool());
            $toolRegistry->register(new ResolveVisualStyleMixTool());
            $toolRegistry->register(new ProposeVisualExplorationPackTool());
            $toolRegistry->register(new SelectVisualTasteVariantTool());
        }

        if ($app->bound(AgentSkillRegistryContract::class)) {
            $skillRegistry = $app->make(AgentSkillRegistryContract::class);
            $skillRegistry->register(new LandscapePhotographySkill());
            $skillRegistry->register(new PrintAnd2dDesignSkill());
        }

        if (class_exists(AgentPresetRegistry::class) && $app->bound(AgentPresetRegistry::class)) {
            $presetRegistry = $app->make(AgentPresetRegistry::class);
            $presetRegistry->register(new VisualStyleDnaAnalyzerPreset());
            $presetRegistry->register(new VisualIngredientAnalyzerPreset());
            $presetRegistry->register(new VisualStyleArtDirectorPreset());
        }
    }
}
