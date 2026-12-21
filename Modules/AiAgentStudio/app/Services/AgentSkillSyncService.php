<?php

namespace Modules\AiAgentStudio\Services;

use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Services\Skills\SkillVersionService;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\HasSkillDependenciesContract;
use Modules\Core\Contracts\StudioSkillContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đồng bộ Skills từ Registry vào bảng `ai_agent_skills`.
 * =====================================================================
 *
 * Bảo vệ nội dung Admin đã chỉnh sửa trên UI:
 * - Nếu `code` chưa có trong `ai_agent_skills` → tạo mới (`is_system = true`).
 * - Nếu `code` đã tồn tại và `$overwriteCustomized = false` → giữ nguyên
 *   `name`, `description`, `instructions`, `files_json` Admin đã chỉnh, chỉ
 *   đảm bảo `is_system = true`.
 * - Nếu `$overwriteCustomized = true` → khôi phục nội dung mặc định từ
 *   Registry và tăng `version`.
 * =====================================================================
 */
class AgentSkillSyncService
{
    public function __construct(
        protected AgentSkillRegistryContract $registry,
        protected ?SkillVersionService $versionService = null,
    ) {}

    /**
     * CHỨC NĂNG: Đồng bộ toàn bộ Skill trong Registry vào DB `ai_agent_skills`.
     * INPUT: bool $overwriteCustomized (mặc định false).
     * OUTPUT: array{created: int, updated: int, skipped: int, total: int}.
     */
    public function syncAll(bool $overwriteCustomized = false): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($this->registry->all() as $skill) {
            $exists = AiAgentSkill::query()->where('code', $skill->code())->exists();
            $record = $this->syncOne($skill, $overwriteCustomized);

            if (! $exists) {
                $created++;
            } elseif ($record->wasChanged()) {
                $updated++;
            } else {
                $skipped++;
            }
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'total' => $created + $updated + $skipped,
        ];
    }

    /**
     * CHỨC NĂNG: Đồng bộ 1 `StudioSkillContract` vào `ai_agent_skills`.
     * INPUT: StudioSkillContract $skill, bool $overwriteCustomized.
     * OUTPUT: AiAgentSkill.
     */
    public function syncOne(StudioSkillContract $skill, bool $overwriteCustomized = false): AiAgentSkill
    {
        $code = trim($skill->code());
        $existing = AiAgentSkill::query()->where('code', $code)->first();

        $dependencies = $skill instanceof HasSkillDependenciesContract
            ? $skill->dependencies()->toArray()
            : null;

        $defaults = [
            'code' => $code,
            'name' => trim($skill->name()) ?: $code,
            'module_scope' => $this->normalizeScope($skill->module()),
            'description' => trim($skill->description()),
            'instructions' => trim($skill->instructions()),
            'files_json' => $skill->files() !== [] ? $skill->files() : null,
            'dependencies_json' => $dependencies,
            'is_system' => true,
            'is_active' => true,
        ];

        if ($existing === null) {
            $created = AiAgentSkill::create(array_merge($defaults, ['version' => 1]));
            $this->versionService?->snapshot($created, null, 'Đồng bộ lần đầu từ Registry');

            return $created;
        }

        if ($overwriteCustomized) {
            $this->versionService?->ensureSnapshotExists($existing, null, 'Bản lưu tự động trước khi khôi phục mặc định');
            $existing->fill($defaults);
            $existing->version = ((int) $existing->version) + 1;
            $existing->save();
            $this->versionService?->snapshot($existing, null, 'Khôi phục mặc định từ Registry');

            return $existing;
        }

        if (! $existing->is_system) {
            $existing->is_system = true;
            $existing->save();
        }

        return $existing;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa slug module sang `AiAgent::MODULE_SCOPES`.
     * INPUT: string $module. OUTPUT: string.
     */
    protected function normalizeScope(string $module): string
    {
        $normalized = match (strtolower(trim($module))) {
            'visualstyle', 'visual_style' => AiAgent::SCOPE_VISUAL_STYLE,
            'writingstyle', 'writing_style' => AiAgent::SCOPE_WRITING_STYLE,
            'youtubeintelligence', 'youtube' => AiAgent::SCOPE_YOUTUBE,
            'videostudio', 'video' => AiAgent::SCOPE_VIDEO,
            'socialpublisher', 'social' => AiAgent::SCOPE_SOCIAL,
            'omniinbox', 'omni_inbox' => AiAgent::SCOPE_OMNI_INBOX,
            'blog' => AiAgent::SCOPE_BLOG,
            default => AiAgent::SCOPE_GENERAL,
        };

        return in_array($normalized, AiAgent::MODULE_SCOPES, true)
            ? $normalized
            : AiAgent::SCOPE_GENERAL;
    }
}
