<?php

namespace Modules\WritingStyle\Register;

use Illuminate\Contracts\Container\Container;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\WritingStyle\Ai\Entities\WritingStyleQueryEntity;
use Modules\WritingStyle\Ai\Presets\WritingProfileAnalyzerPreset;
use Modules\WritingStyle\Ai\Presets\WritingProfileWriterPreset;
use Modules\WritingStyle\Ai\Skills\VietnameseVoiceCraftSkill;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký QueryableEntity, Skill và Agent Presets của
 * WritingStyle vào module AiAgentStudio một cách an toàn.
 * =====================================================================
 *
 * Danh mục đăng ký:
 * - Entity  : `writing_style` (tra cứu qua `studio.query_data`).
 * - Skill   : `writing_style.vietnamese_voice_craft`.
 * - Presets : `writing_style.dna_analyzer`, `writing_style.writer`.
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Cắm `WritingStyleQueryEntity`, Skill và Presets vào AiAgentStudio.
     */
    public function register(Container $app): void
    {
        if ($app->bound(QueryableEntityRegistryContract::class)) {
            $app->make(QueryableEntityRegistryContract::class)
                ->register(new WritingStyleQueryEntity());
        }

        if ($app->bound(AgentSkillRegistryContract::class)) {
            /** @var AgentSkillRegistryContract $skillRegistry */
            $skillRegistry = $app->make(AgentSkillRegistryContract::class);
            $skillRegistry->register(new VietnameseVoiceCraftSkill());
        }

        if (class_exists(AgentPresetRegistry::class) && $app->bound(AgentPresetRegistry::class)) {
            /** @var AgentPresetRegistry $presetRegistry */
            $presetRegistry = $app->make(AgentPresetRegistry::class);
            $presetRegistry->register(new WritingProfileAnalyzerPreset());
            $presetRegistry->register(new WritingProfileWriterPreset());
        }
    }
}
