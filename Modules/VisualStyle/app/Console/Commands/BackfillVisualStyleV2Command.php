<?php

namespace Modules\VisualStyle\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Enums\VisualStyleVersionStatus;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleReference;
use Modules\VisualStyle\Models\VisualStyleVersion;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lệnh Artisan backfill dữ liệu Visual Style cũ (v1)
 * sang cấu trúc bảng V2 (`visual_references`, `visual_style_references`,
 * `visual_style_versions`).
 * =====================================================================
 *
 * Bảo đảm tính idempotent tuyệt đối:
 * - Chạy lại bao nhiêu lần cũng KHÔNG tạo trùng bản ghi.
 * - Giữ nguyên ID, `schema_version`, `dna_json` (5 nhóm + `subject_rules`)
 *   và `reference_media_id` của mọi Style cũ.
 * =====================================================================
 */
class BackfillVisualStyleV2Command extends Command
{
    protected $signature = 'visual-style:backfill-v2';

    protected $description = 'Chuyển dữ liệu Visual Style cũ (v1) sang visual_references, visual_style_references và visual_style_versions (idempotent).';

    /** CHỨC NĂNG: Nâng Style cũ lên cấu trúc DNA V2. */
    public function handle(): int
    {
        if (
            ! Schema::hasTable('visual_styles')
            || ! Schema::hasTable('visual_references')
            || ! Schema::hasTable('visual_style_references')
            || ! Schema::hasTable('visual_style_versions')
        ) {
            $this->error('Các bảng Visual Style V2 chưa được migrate. Hãy chạy php artisan migrate trước.');

            return self::FAILURE;
        }

        $refsCreated = 0;
        $linksCreated = 0;
        $versionsCreated = 0;
        $stylesProcessed = 0;

        VisualStyle::query()->orderBy('id')->chunkById(100, function ($styles) use (
            &$refsCreated,
            &$linksCreated,
            &$versionsCreated,
            &$stylesProcessed,
        ): void {
            foreach ($styles as $style) {
                $stylesProcessed++;

                DB::transaction(function () use (
                    $style,
                    &$refsCreated,
                    &$linksCreated,
                    &$versionsCreated,
                ): void {
                    $sourceRefIds = [];

                    if ($style->reference_media_id !== null) {
                        $ref = VisualReference::query()->firstOrCreate(
                            [
                                'media_asset_id' => (int) $style->reference_media_id,
                                'source_type'    => VisualReferenceSource::Legacy->value,
                            ],
                            [
                                'usage_scope'         => VisualReferenceUsageScope::LibraryShared->value,
                                'allow_image_gen_ref' => true,
                                'revision'            => 1,
                                'status'              => VisualReference::STATUS_READY,
                                'source_note'         => "Tự chuyển từ VisualStyle #{$style->id}",
                                'created_by'          => $style->created_by,
                            ],
                        );

                        if ($ref->wasRecentlyCreated) {
                            $refsCreated++;
                        }

                        $link = VisualStyleReference::query()->firstOrCreate(
                            [
                                'visual_style_id'     => (int) $style->id,
                                'visual_reference_id' => (int) $ref->id,
                            ],
                            [
                                'role'                => VisualReferenceRole::Overall->value,
                                'allowed_traits_json' => ['composition', 'camera', 'lighting', 'environment', 'color_mood'],
                                'is_negative_example' => false,
                                'review_state'        => VisualStyleReference::REVIEW_APPROVED,
                                'sort_order'          => 0,
                                'added_by'            => $style->created_by,
                            ],
                        );

                        if ($link->wasRecentlyCreated) {
                            $linksCreated++;
                        }

                        $sourceRefIds[] = (int) $ref->id;
                    }

                    $existingVersionNum = max(1, (int) ($style->active_version_number ?: $style->version ?: 1));
                    $dna = is_array($style->dna_json) ? $style->dna_json : null;
                    $subjectRules = is_array($dna['subject_rules'] ?? null) ? $dna['subject_rules'] : null;
                    $versionStatus = in_array($style->status, [VisualStyleStatus::Active->value, VisualStyleStatus::Analyzed->value], true)
                        ? VisualStyleVersionStatus::Published->value
                        : ($style->status === VisualStyleStatus::Archived->value
                            ? VisualStyleVersionStatus::Archived->value
                            : VisualStyleVersionStatus::Draft->value);

                    $ver = VisualStyleVersion::query()->firstOrCreate(
                        [
                            'visual_style_id' => (int) $style->id,
                            'version_number'  => $existingVersionNum,
                        ],
                        [
                            'schema_version'            => (string) ($style->schema_version ?: '1.0'),
                            'design_type'               => (string) ($style->design_type ?: VisualDesignType::ProductPhoto->value),
                            'dna_json'                  => $dna,
                            'subject_rules_json'        => $subjectRules,
                            'field_locks_json'          => is_array($style->field_locks_json) ? $style->field_locks_json : null,
                            'source_reference_ids_json' => $sourceRefIds,
                            'negative_prompt'           => $style->negative_prompt,
                            'status'                    => $versionStatus,
                            'change_note'               => 'Bản chụp khởi tạo từ dữ liệu Visual Style v1 hiện có',
                            'published_by'              => $versionStatus === VisualStyleVersionStatus::Published->value ? ($style->updated_by ?? $style->created_by) : null,
                            'published_at'              => $versionStatus === VisualStyleVersionStatus::Published->value ? ($style->analyzed_at ?? $style->updated_at ?? now()) : null,
                            'created_by'                => $style->created_by,
                        ],
                    );

                    if ($ver->wasRecentlyCreated) {
                        $versionsCreated++;
                    }
                });
            }
        });

        $this->info(sprintf(
            'Hoàn tất backfill Visual Style V2: %d style | +%d reference | +%d liên kết | +%d version.',
            $stylesProcessed,
            $refsCreated,
            $linksCreated,
            $versionsCreated,
        ));

        return self::SUCCESS;
    }
}
