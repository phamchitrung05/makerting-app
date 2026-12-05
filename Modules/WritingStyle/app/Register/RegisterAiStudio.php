<?php

namespace Modules\WritingStyle\Register;

use Illuminate\Contracts\Container\Container;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\WritingStyle\Ai\Presets\WritingProfileAnalyzerPreset;
use Modules\WritingStyle\Ai\Presets\WritingProfileWriterPreset;
use Modules\WritingStyle\Ai\Skills\VietnameseVoiceCraftSkill;
use Modules\WritingStyle\Ai\Tools\GetWritingProfileDnaTool;
use Modules\WritingStyle\Ai\Tools\ListWritingProfilesTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký Tools, Skills và Agent Presets của WritingStyle
 * vào module AiAgentStudio một cách an toàn (kiểm tra bound/class_exists).
 * =====================================================================
 *
 * Bảo đảm khi tắt `AiAgentStudio` thì `WritingStyle` vẫn khởi động độc lập
 * không bị lỗi.
 *
 * Danh mục đăng ký:
 * - Tools   : `writing_style.list_profiles`, `writing_style.get_dna`.
 * - Skill   : `writing_style.vietnamese_voice_craft`.
 * - Presets : `writing_style.dna_analyzer`, `writing_style.writer`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký Tools, Skill và Presets vào 3 Registry.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (cập nhật AgentToolRegistry, AgentSkillRegistry, AgentPresetRegistry).
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Cắm Tools, Skill và Presets của WritingStyle vào AiAgentStudio.
     * INPUT: Container $app. OUTPUT: void.
     * SIDE EFFECT: ghi vào 3 Registry của AiAgentStudio nếu module đang bật.
     */
    public function register(Container $app): void
    {
        if ($app->bound(AgentToolRegistryContract::class)) {
            /** @var AgentToolRegistryContract $toolRegistry */
            $toolRegistry = $app->make(AgentToolRegistryContract::class);
            $toolRegistry->register(new ListWritingProfilesTool());
            $toolRegistry->register(new GetWritingProfileDnaTool());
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
