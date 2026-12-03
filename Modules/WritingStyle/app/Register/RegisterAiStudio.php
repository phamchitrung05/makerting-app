<?php

namespace Modules\WritingStyle\Register;

use Illuminate\Contracts\Container\Container;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\WritingStyle\Ai\Presets\WritingProfileAnalyzerPreset;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký Tools, Skills và Agent Presets của WritingStyle
 * vào module AiAgentStudio một cách an toàn (kiểm tra bound/class_exists).
 * =====================================================================
 *
 * - Phase 2: đăng ký `WritingProfileAnalyzerPreset` (`writing_style.dna_analyzer`).
 * - Phase 3: bổ sung Tools (`ListWritingProfilesTool`, `GetWritingProfileDnaTool`),
 *   Skill (`VietnameseVoiceCraftSkill`) và `WritingProfileWriterPreset`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (ghi vào các Registry của AiAgentStudio nếu đang bật).
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Cắm Presets (và Tools/Skills ở Phase 3) của WritingStyle vào AiAgentStudio.
     * INPUT: Container $app. OUTPUT: void. SIDE EFFECT: ghi AgentPresetRegistry.
     */
    public function register(Container $app): void
    {
        if (class_exists(AgentPresetRegistry::class) && $app->bound(AgentPresetRegistry::class)) {
            /** @var AgentPresetRegistry $presetRegistry */
            $presetRegistry = $app->make(AgentPresetRegistry::class);
            $presetRegistry->register(new WritingProfileAnalyzerPreset());
        }
    }
}
