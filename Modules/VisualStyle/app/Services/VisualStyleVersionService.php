<?php

namespace Modules\VisualStyle\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Enums\VisualStyleVersionStatus;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleReference;
use Modules\VisualStyle\Models\VisualStyleVersion;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản lý Phiên bản bất biến của Visual Style V2
 * (`VisualStyleVersionService`): duyệt phát hành bản nháp, lịch sử
 * phiên bản và khôi phục (Rollback) có nhật ký kiểm toán đầy đủ.
 * =====================================================================
 */
class VisualStyleVersionService
{
    /**
     * CHỨC NĂNG: Duyệt phát hành bản nháp (`draft_dna_json`) thành phiên bản
     * bất biến mới (`v2`, `v3`...) và cập nhật `visual_styles.dna_json`.
     *
     * @param  array<string, mixed>|null  $dnaOverride
     */
    public function publishDraft(
        VisualStyle $style,
        ?string $changeNote = null,
        ?int $userId = null,
        ?array $dnaOverride = null,
    ): VisualStyleVersion {
        $candidateDna = $dnaOverride
            ?? (is_array($style->draft_dna_json) && $style->draft_dna_json !== [] ? $style->draft_dna_json : null)
            ?? (is_array($style->dna_json) ? $style->dna_json : null);

        if (! is_array($candidateDna) || $candidateDna === []) {
            throw new InvalidArgumentException('Chưa có dữ liệu DNA nháp hoặc hiện tại để phát hành.');
        }

        $designType = (string) ($style->design_type ?: VisualDesignType::ProductPhoto->value);
        $canonical = VisualStyleDnaAdapter::toCanonicalV2($candidateDna, '2.0', $designType);

        $errors = VisualStyleDnaDefinition::validateDnaV2($canonical);
        if ($errors !== []) {
            throw new InvalidArgumentException('DNA không hợp lệ: ' . implode(' | ', $errors));
        }

        return DB::transaction(static function () use ($style, $canonical, $designType, $changeNote, $userId): VisualStyleVersion {
            $lockedStyle = VisualStyle::query()->whereKey($style->id)->lockForUpdate()->firstOrFail();

            $sourceRefIds = VisualStyleReference::query()
                ->where('visual_style_id', $lockedStyle->id)
                ->where('review_state', VisualStyleReference::REVIEW_APPROVED)
                ->where('is_negative_example', false)
                ->pluck('visual_reference_id')
                ->map(static fn ($id): int => (int) $id)
                ->values()
                ->all();

            $maxVer = (int) (VisualStyleVersion::query()
                ->where('visual_style_id', $lockedStyle->id)
                ->max('version_number') ?? 0);
            $nextVer = max($maxVer, (int) ($lockedStyle->active_version_number ?: 0)) + 1;

            $version = VisualStyleVersion::query()->create([
                'visual_style_id'           => (int) $lockedStyle->id,
                'version_number'            => $nextVer,
                'schema_version'            => '2.0',
                'design_type'               => $designType,
                'dna_json'                  => $canonical,
                'subject_rules_json'        => is_array($canonical['subject_rules'] ?? null) ? $canonical['subject_rules'] : null,
                'field_locks_json'          => is_array($lockedStyle->field_locks_json) ? $lockedStyle->field_locks_json : null,
                'source_reference_ids_json' => $sourceRefIds,
                'negative_prompt'           => $lockedStyle->negative_prompt,
                'status'                    => VisualStyleVersionStatus::Published->value,
                'change_note'               => trim((string) ($changeNote ?? '')) ?: "Phát hành phiên bản v{$nextVer}",
                'published_by'              => $userId,
                'published_at'              => now(),
                'created_by'                => $userId,
            ]);

            $nextStatus = in_array($lockedStyle->status, [VisualStyleStatus::Draft->value, VisualStyleStatus::Analyzed->value], true)
                ? VisualStyleStatus::Active->value
                : $lockedStyle->status;

            $lockedStyle->forceFill([
                'dna_json'              => $canonical,
                'draft_dna_json'        => null,
                'schema_version'        => '2.0',
                'active_version_number' => $nextVer,
                'version'               => $nextVer,
                'status'                => $nextStatus,
                'updated_by'            => $userId,
            ])->save();

            return $version;
        });
    }

    /**
     * CHỨC NĂNG: Khôi phục nhanh Style về một phiên bản cũ (`$targetVersionNumber`).
     * - Ghi bản chụp audit mới (`version_number = max + 1`) để giữ nguyên lịch sử.
     * - Giữ nguyên `draft_dna_json` đang so dở (nếu có) để nhân viên không mất nháp.
     */
    public function rollbackToVersion(
        VisualStyle $style,
        int $targetVersionNumber,
        ?int $userId = null,
        ?string $note = null,
    ): VisualStyleVersion {
        $target = VisualStyleVersion::query()
            ->where('visual_style_id', $style->id)
            ->where('version_number', $targetVersionNumber)
            ->first();

        if ($target === null) {
            throw new InvalidArgumentException("Không tìm thấy phiên bản v{$targetVersionNumber} của Visual Style #{$style->id}.");
        }

        return DB::transaction(static function () use ($style, $target, $targetVersionNumber, $userId, $note): VisualStyleVersion {
            $lockedStyle = VisualStyle::query()->whereKey($style->id)->lockForUpdate()->firstOrFail();

            $maxVer = (int) (VisualStyleVersion::query()
                ->where('visual_style_id', $lockedStyle->id)
                ->max('version_number') ?? 0);
            $nextVer = max($maxVer, (int) ($lockedStyle->active_version_number ?: 0)) + 1;

            $restored = VisualStyleVersion::query()->create([
                'visual_style_id'           => (int) $lockedStyle->id,
                'version_number'            => $nextVer,
                'schema_version'            => (string) $target->schema_version,
                'design_type'               => (string) $target->design_type,
                'dna_json'                  => $target->dna_json,
                'subject_rules_json'        => $target->subject_rules_json,
                'field_locks_json'          => $target->field_locks_json,
                'source_reference_ids_json' => $target->source_reference_ids_json,
                'negative_prompt'           => $target->negative_prompt,
                'status'                    => VisualStyleVersionStatus::Published->value,
                'change_note'               => trim((string) ($note ?? '')) ?: "Khôi phục về phiên bản v{$targetVersionNumber}",
                'published_by'              => $userId,
                'published_at'              => now(),
                'created_by'                => $userId,
            ]);

            $lockedStyle->forceFill([
                'dna_json'              => $target->dna_json,
                'schema_version'        => (string) $target->schema_version,
                'design_type'           => (string) $target->design_type,
                'field_locks_json'      => $target->field_locks_json,
                'negative_prompt'       => $target->negative_prompt,
                'active_version_number' => $nextVer,
                'version'               => $nextVer,
                'updated_by'            => $userId,
            ])->save();

            return $restored;
        });
    }

    /** @return Collection<int, VisualStyleVersion> */
    public function listVersions(VisualStyle $style): Collection
    {
        return VisualStyleVersion::query()
            ->where('visual_style_id', $style->id)
            ->orderByDesc('version_number')
            ->get();
    }
}
