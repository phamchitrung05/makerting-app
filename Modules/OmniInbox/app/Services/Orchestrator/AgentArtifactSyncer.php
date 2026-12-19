<?php

namespace Modules\OmniInbox\Services\Orchestrator;

use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\OmniInbox\Ai\Skills\SalesConsultationSkill;
use Modules\OmniInbox\Ai\Tools\ReplyQuoteTool;
use Modules\OmniInbox\Ai\Tools\UpdateContactInfoTool;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\WritingStyle\Ai\Skills\VietnameseVoiceCraftSkill;
use Modules\WritingStyle\Models\WritingProfile;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ đồng bộ Preset/Skill OmniInbox vào `AiAgentStudio`
 * và phân giải `WritingProfile` / `VisualStyle` khả dụng (`AgentArtifactSyncer`).
 * =====================================================================
 */
class AgentArtifactSyncer
{
    public function __construct(
        protected readonly OmniInboxConfigService $config,
        protected readonly AgentPresetRegistry $presetRegistry,
        protected readonly AgentPresetSyncService $presetSync,
        protected readonly AgentSkillRegistryContract $skillRegistry,
        protected readonly AgentSkillSyncService $skillSync,
    ) {}

    /**
     * CHỨC NĂNG: Đảm bảo Skills và Preset của OmniInbox đã được đồng bộ vào `AiAgentStudio`.
     */
    public function ensureSynced(): void
    {
        foreach ([SalesConsultationSkill::CODE, VietnameseVoiceCraftSkill::CODE] as $skillCode) {
            $skill = $this->skillRegistry->get($skillCode);
            if ($skill !== null) {
                $this->skillSync->syncOne($skill, false);
            }
        }

        $preset = $this->presetRegistry->get(SalesConsultantPreset::CODE);
        if ($preset === null) {
            return;
        }

        $agent = $this->presetSync->syncOne($preset, false);
        $dirty = false;

        $requiredTools = array_filter([
            class_exists(UpdateContactInfoTool::class) ? UpdateContactInfoTool::KEY : null,
            class_exists(ReplyQuoteTool::class) ? ReplyQuoteTool::KEY : null,
        ]);
        if ($requiredTools !== []) {
            $tools = is_array($agent->enabled_tools_json) ? $agent->enabled_tools_json : [];
            foreach ($requiredTools as $toolKey) {
                if (! in_array($toolKey, $tools, true)) {
                    $tools[] = $toolKey;
                    $dirty = true;
                }
            }
            if ($dirty) {
                $agent->enabled_tools_json = array_values(array_unique($tools));
            }
        }

        // Giữ bản seed hệ thống trong Studio luôn khớp schema chuẩn (trong khi runtime
        // `ConversationAiOrchestrator` đã luôn ép `overrideOutputSchema` cho mọi Agent Tư vấn).
        $currentSchema = is_array($agent->output_schema_json) ? $agent->output_schema_json : [];
        $currentProps = is_array($currentSchema['properties'] ?? null) ? $currentSchema['properties'] : [];
        $canonicalSchema = SalesConsultantPreset::structuredOutputSchema();
        $requiredSchemaKeys = array_keys($canonicalSchema['properties']);
        $missingSchemaKey = array_diff($requiredSchemaKeys, array_keys($currentProps)) !== [];

        if ($missingSchemaKey) {
            $def = $preset->definition();
            $agent->output_schema_json = $canonicalSchema;
            if ((int) ($agent->max_tokens ?? 0) < 2048) {
                $agent->max_tokens = 2048;
            }
            if (! isset($currentProps['stage_updates'])
                && is_string($agent->system_prompt)
                && str_contains($agent->system_prompt, 'Chỉ trả về **đúng nội dung tin nhắn gửi tới khách hàng**')) {
                $agent->system_prompt = (string) ($def['system_prompt'] ?? $agent->system_prompt);
            }
            $dirty = true;
        }

        if ($dirty) {
            $agent->save();
        }
    }

    /**
     * CHỨC NĂNG: Tìm `WritingProfile` đang khả dụng (`isUsable()`) theo cấu hình kế thừa 3 tầng.
     */
    public function resolveWritingProfile(InboxChannel $channel, InboxConversation $conversation): ?WritingProfile
    {
        if (! class_exists(WritingProfile::class)) {
            return null;
        }

        $id = $this->config->defaultWritingProfileId($channel, $conversation);
        if ($id === null) {
            return null;
        }

        $profile = WritingProfile::query()->find($id);

        return ($profile !== null && $profile->isUsable()) ? $profile : null;
    }

    /**
     * CHỨC NĂNG: Tìm `VisualStyle` đang khả dụng (`isUsable()`) theo cấu hình kế thừa 3 tầng.
     */
    public function resolveVisualStyle(InboxChannel $channel, InboxConversation $conversation): ?VisualStyle
    {
        if (! class_exists(VisualStyle::class)) {
            return null;
        }

        $id = $this->config->defaultVisualStyleId($channel, $conversation);
        if ($id === null) {
            return null;
        }

        $style = VisualStyle::query()->find($id);

        return ($style !== null && $style->isUsable()) ? $style : null;
    }
}
