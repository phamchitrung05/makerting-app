<?php

namespace Modules\AiAgentStudio\Services\Skills;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Models\AiAgentSkillVersion;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản lý snapshot phiên bản & khôi phục (rollback)
 * an toàn cho `AiAgentSkill` (`SK15`, `SK16`).
 * =====================================================================
 *
 * Nguyên tắc an toàn:
 * - Rollback chỉ khôi phục nội dung `name`, `module_scope`, `description`,
 *   `instructions`, `files_json`, `dependencies_json` của Skill.
 * - TUYỆT ĐỐI không thay đổi `enabled_tools_json` / `enabled_skills_json`
 *   của bất kỳ Agent nào.
 * - Tự chụp snapshot bản hiện tại trước khi rollback/overwrite để có thể
 *   quay lui ngược lại bất kỳ lúc nào.
 * =====================================================================
 */
class SkillVersionService
{
    /**
     * CHỨC NĂNG: Chụp snapshot bất biến cho phiên bản hiện tại của Skill (idempotent theo `skill_id + version`).
     */
    public function snapshot(
        AiAgentSkill $skill,
        ?int $userId = null,
        ?string $note = null,
    ): AiAgentSkillVersion {
        $payload = [
            'name'              => (string) $skill->name,
            'module_scope'      => (string) ($skill->module_scope ?: 'general'),
            'description'       => (string) $skill->description,
            'instructions'      => (string) $skill->instructions,
            'files_json'        => is_array($skill->files_json) ? $skill->files_json : null,
            'dependencies_json' => is_array($skill->dependencies_json) ? $skill->dependencies_json : null,
        ];

        $checksum = $this->computeChecksum($payload);
        $version = max(1, (int) $skill->version);

        return AiAgentSkillVersion::query()->updateOrCreate(
            [
                'skill_id' => $skill->id,
                'version'  => $version,
            ],
            array_merge($payload, [
                'checksum'     => $checksum,
                'change_note'  => $note,
                'created_by'   => $userId ?? $skill->updated_by ?? $skill->created_by,
                'published_at' => now(),
            ]),
        );
    }

    /**
     * CHỨC NĂNG: Đảm bảo Skill hiện tại đã có ít nhất snapshot cho version đang lưu.
     */
    public function ensureSnapshotExists(AiAgentSkill $skill, ?int $userId = null, ?string $note = null): void
    {
        $exists = AiAgentSkillVersion::query()
            ->where('skill_id', $skill->id)
            ->where('version', max(1, (int) $skill->version))
            ->exists();

        if (! $exists) {
            $this->snapshot($skill, $userId, $note ?? 'Snapshot tự động trước khi thay đổi');
        }
    }

    /**
     * CHỨC NĂNG: Trả danh sách lịch sử phiên bản của 1 Skill (mới nhất trước).
     *
     * @return Collection<int, AiAgentSkillVersion>
     */
    public function listForSkill(AiAgentSkill $skill, int $limit = 50): Collection
    {
        return AiAgentSkillVersion::query()
            ->where('skill_id', $skill->id)
            ->orderByDesc('version')
            ->limit(max(1, min(100, $limit)))
            ->get();
    }

    /**
     * CHỨC NĂNG: Khôi phục Skill về `$targetVersion`, tăng `version` mới và lưu snapshot rollback.
     * KHÔNG động vào `ai_agents.enabled_tools_json` (`SK15`).
     *
     * @throws ModelNotFoundException
     */
    public function rollback(AiAgentSkill $skill, int $targetVersion, ?int $userId = null): AiAgentSkill
    {
        return DB::transaction(function () use ($skill, $targetVersion, $userId): AiAgentSkill {
            $target = AiAgentSkillVersion::query()
                ->where('skill_id', $skill->id)
                ->where('version', $targetVersion)
                ->first();

            if ($target === null) {
                throw (new ModelNotFoundException())->setModel(AiAgentSkillVersion::class, [$targetVersion]);
            }

            $this->ensureSnapshotExists($skill, $userId, 'Bản lưu tự động trước rollback');

            $skill->fill([
                'name'              => $target->name,
                'module_scope'      => $target->module_scope,
                'description'       => $target->description,
                'instructions'      => $target->instructions,
                'files_json'        => $target->files_json,
                'dependencies_json' => $target->dependencies_json,
            ]);
            $skill->version = ((int) $skill->version) + 1;
            $skill->updated_by = $userId;
            $skill->save();

            $this->snapshot($skill, $userId, "Khôi phục từ phiên bản v{$targetVersion}");

            return $skill->fresh();
        });
    }

    /**
     * CHỨC NĂNG: Backfill snapshot khởi đầu cho các Skill chưa có lịch sử.
     */
    public function ensureInitialSnapshots(): int
    {
        $created = 0;
        foreach (AiAgentSkill::query()->get() as $skill) {
            $hasAny = AiAgentSkillVersion::query()->where('skill_id', $skill->id)->exists();
            if (! $hasAny) {
                $this->snapshot($skill, null, 'Snapshot khởi đầu khi bật lịch sử phiên bản');
                $created++;
            }
        }

        return $created;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function computeChecksum(array $payload): string
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash('sha256', is_string($encoded) ? $encoded : serialize($payload));
    }
}
