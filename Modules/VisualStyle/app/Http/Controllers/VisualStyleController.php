<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Media\Support\MediaMetadataHelper;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Http\Requests\StoreVisualStyleRequest;
use Modules\VisualStyle\Http\Requests\UpdateVisualStyleRequest;
use Modules\VisualStyle\Http\Resources\VisualStyleResource;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleShot;
use Modules\VisualStyle\Services\VisualPromptPack;
use Modules\VisualStyle\Services\VisualStyleDnaDefinition;
use Modules\VisualStyle\Services\VisualStyleLabService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller CRUD hồ sơ Visual Style & cấp options DNA.
 * =====================================================================
 *
 * Cung cấp các endpoint trong nhóm `/v1/admin/visual-style/styles`:
 * - GET    /styles/options : Trả dna_fields (5 nhóm + enum + nhãn),
 *                            aspect_ratios, shot_presets, statuses, empty_dna.
 * - GET    /styles         : Danh sách phân trang kèm bộ lọc cho VDataTable/Grid.
 * - POST   /styles         : Tạo mới hồ sơ Visual Style (chế độ thủ công).
 * - GET    /styles/{id}    : Chi tiết hồ sơ (dùng cho cả FE poll giải mã & Edit).
 * - PUT    /styles/{id}    : Cập nhật hồ sơ (chốt lưu sau giải mã hoặc sửa).
 * - DELETE /styles/{id}    : Xóa cứng hồ sơ, giải phóng slug & detach media.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options(): Xuất cấu hình schema DNA và presets góc chụp cho UI.
 * - index(): Lọc và phân trang danh sách Visual Style.
 * - store(): Tạo mới Visual Style + sync slug, taxonomy, media slot, shots.
 * - show(): Trả chi tiết 1 Visual Style.
 * - update(): Lock & cập nhật Visual Style + tăng version + sync quan hệ.
 * - destroy(): Xóa Visual Style, gỡ media usages và giải phóng slug.
 * - syncTaxonomy(): Đồng bộ category/tag/new_tags khi request có truyền.
 * - syncShots(): Đồng bộ danh sách góc chụp con theo mã `code`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Request / FormRequest đã validate + VisualStyle route binding.
 * - OUTPUT: BaseResponse chuẩn (200/201/204).
 * =====================================================================
 */
class VisualStyleController extends Controller
{

    /**
     * =====================================================================
     * CHỨC NĂNG: Cấp schema 5 phân vùng DNA, tỷ lệ khung hình, presets góc chụp
     * =====================================================================
     *
     * INPUT:
     * - không có tham số.
     *
     * OUTPUT:
     * - \Illuminate\Http\JsonResponse: 200 BaseResponse::success
     *
     * SIDE EFFECT:
     * - Đọc cấu hình VisualPromptPack / config visualstyle.
     *
     * EXCEPTION/TRANSACTION:
     * - Không mở transaction.
     * =====================================================================
     */
    public function options()
    {
        $statuses = array_map(
            static fn (VisualStyleStatus $status) => [
                'value' => $status->value,
                'label' => $status->label(),
            ],
            VisualStyleStatus::cases(),
        );

        $designTypes = array_map(
            static fn (VisualDesignType $type) => [
                'value'      => $type->value,
                'label'      => $type->label(),
                'is_flat_2d' => $type->isFlat2d(),
            ],
            VisualDesignType::cases(),
        );

        $imageModelsData = app(VisualStyleLabService::class)->usableImageModels();

        return BaseResponse::success([
            'prompt_version'           => VisualPromptPack::version(),
            'v2_schema_version'        => (string) config('visualstyle.v2_schema_version', '2.0'),
            'dna_sections'             => VisualStyleDnaDefinition::sections(),
            'dna_fields'               => VisualPromptPack::dict('dna_fields'),
            'dna_sections_v2'          => VisualStyleDnaDefinition::sectionsV2(),
            'dna_fields_v2'            => VisualStyleDnaDefinition::fieldCatalogV2(),
            'design_types'             => $designTypes,
            'design_type_presets'      => VisualStyleDnaDefinition::designTypePresets(),
            'subject_rule_roles'       => VisualStyleDnaDefinition::subjectRuleRoles(),
            'subject_rule_suggestions' => VisualPromptPack::dict('subject_rule_suggestions'),
            'aspect_ratios'            => VisualStyleDnaDefinition::aspectRatios(),
            'image_aspect_ratios'      => MediaMetadataHelper::aspectRatioOptions(),
            'image_models'             => $imageModelsData['models'],
            'default_image_model_id'   => $imageModelsData['default_model_id'],
            'shot_presets'             => VisualPromptPack::shotPresets(),
            'statuses'                 => $statuses,
            'empty_dna'                => VisualStyleDnaDefinition::emptyDna(),
            'empty_dna_v2'             => VisualStyleDnaDefinition::emptyDnaV2(),
        ], 'Lấy cấu hình Visual Style thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Danh sách phân trang hồ sơ Visual Style kèm bộ lọc & thống kê KPI
     * =====================================================================
     *
     * INPUT:
     * - Request $request (search, status, aspect_ratio, lighting_tone, sort, is_enabled, per_page).
     *
     * OUTPUT:
     * - \Illuminate\Http\JsonResponse: 200 BaseResponse::success
     *   gồm `items`, `itemsLength`, `status_counts` và `meta.pagination`.
     *
     * SIDE EFFECT:
     * - Đọc DB kèm eager load referenceMedia, categories, tags, shots.
     *
     * EXCEPTION/TRANSACTION:
     * - Không mở transaction.
     * =====================================================================
     */
    public function index(Request $request)
    {
        $perPage = min(max((int) $request->query('per_page', 12), 1), 100);
        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));
        $aspectRatio = trim((string) $request->query('aspect_ratio', ''));
        $lightingTone = trim((string) $request->query('lighting_tone', ''));
        $sort = trim((string) $request->query('sort', 'newest'));

        $rawCounts = VisualStyle::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $countOf = static fn (string $key): int => (int) ($rawCounts[$key] ?? 0);
        $draftCount = $countOf(VisualStyleStatus::Draft->value);
        $analyzingCount = $countOf(VisualStyleStatus::Analyzing->value);
        $failedCount = $countOf(VisualStyleStatus::Failed->value);
        $activeCount = $countOf(VisualStyleStatus::Active->value);
        $analyzedCount = $countOf(VisualStyleStatus::Analyzed->value);
        $archivedCount = $countOf(VisualStyleStatus::Archived->value);

        $statusCounts = [
            'all'       => $activeCount + $analyzedCount + $draftCount + $analyzingCount + $failedCount + $archivedCount,
            'active'    => $activeCount,
            'analyzed'  => $analyzedCount,
            'draft'     => $draftCount,
            'analyzing' => $analyzingCount,
            'failed'    => $failedCount,
            'pending'   => $draftCount + $analyzingCount + $failedCount,
            'archived'  => $archivedCount,
        ];

        $query = VisualStyle::query()
            ->with(['referenceMedia', 'categories', 'tags', 'shots'])
            ->withCount('shots')
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhereHas('tags', fn ($tq) => $tq->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('categories', fn ($cq) => $cq->where('name', 'like', "%{$search}%"));
                });
            })
            ->when($status !== '' && $status !== 'all', function ($q) use ($status) {
                if ($status === 'pending') {
                    $q->whereIn('status', [
                        VisualStyleStatus::Draft->value,
                        VisualStyleStatus::Analyzing->value,
                        VisualStyleStatus::Failed->value,
                    ]);

                    return;
                }

                $q->where('status', $status);
            })
            ->when($aspectRatio !== '', function ($q) use ($aspectRatio) {
                $q->whereHas('shots', fn ($sq) => $sq->where('suggested_aspect_ratio', $aspectRatio));
            })
            ->when($lightingTone !== '', function ($q) use ($lightingTone) {
                $q->where('dna_json->lighting->tone', $lightingTone);
            })
            ->when(
                $request->has('is_enabled') && $request->query('is_enabled') !== '',
                fn ($q) => $q->where('is_enabled', filter_var($request->query('is_enabled'), FILTER_VALIDATE_BOOLEAN)),
            );

        match ($sort) {
            'name'       => $query->orderBy('name')->latest('id'),
            'confidence' => $query->orderByDesc('dna_json->confidence')->latest('id'),
            default      => $query->latest('id'),
        };

        $paginator = $query->paginate($perPage);

        $paginator->through(
            static fn (VisualStyle $style) => (new VisualStyleResource($style))->resolve($request),
        );

        return BaseResponse::success([
            'items'         => $paginator->items(),
            'itemsLength'   => $paginator->total(),
            'status_counts' => $statusCounts,
        ], 'Lấy danh sách Visual Style thành công', [
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới hồ sơ Visual Style (chế độ thủ công hoặc đầy đủ DNA)
     * =====================================================================
     *
     * INPUT:
     * - StoreVisualStyleRequest $request
     *
     * OUTPUT:
     * - \Illuminate\Http\JsonResponse: 201 BaseResponse::created
     *
     * SIDE EFFECT:
     * - Ghi visual_styles, slugs, taxonomy pivots, media_asset_usages, visual_style_shots.
     *
     * EXCEPTION/TRANSACTION:
     * - Toàn bộ ghi DB nằm trong DB::transaction.
     * =====================================================================
     */
    public function store(StoreVisualStyleRequest $request)
    {
        $data = $request->validated();
        $userId = $request->user()?->id;

        $style = DB::transaction(function () use ($data, $userId): VisualStyle {
            $dna = isset($data['dna_json']) && is_array($data['dna_json'])
                ? VisualStyleDnaDefinition::normalizeDna($data['dna_json'])
                : VisualStyleDnaDefinition::emptyDna();

            $analysisMeta = null;
            $analyzedAt = null;
            if (! empty($data['analysis_task_run_id'])) {
                $taskRun = SystemTaskRun::query()
                    ->whereKey($data['analysis_task_run_id'])
                    ->where('module', 'visualstyle')
                    ->where('task_type', 'visual_style.analyze')
                    ->where('status', SystemTaskRun::STATUS_COMPLETED)
                    ->first();

                if ($taskRun !== null) {
                    $meta = is_array($taskRun->meta_json) ? $taskRun->meta_json : [];
                    $analysisMeta = is_array($meta['analysis_meta_json'] ?? null) ? $meta['analysis_meta_json'] : null;
                    $analyzedAt = $taskRun->completed_at ?? now();
                }
            }

            $style = VisualStyle::query()->create([
                'name'               => trim($data['name']),
                'description'        => $data['description'] ?? null,
                'reference_media_id' => $data['reference_media_id'] ?? null,
                'dna_json'           => $dna,
                'schema_version'     => '1.0',
                'negative_prompt'    => $data['negative_prompt'] ?? null,
                'analysis_meta_json' => $analysisMeta,
                'status'             => $data['status'] ?? VisualStyleStatus::Draft->value,
                'version'            => 1,
                'is_enabled'         => array_key_exists('is_enabled', $data) ? (bool) $data['is_enabled'] : true,
                'analyzed_at'        => $analyzedAt,
                'created_by'         => $userId,
                'updated_by'         => $userId,
            ]);

            if (! empty($analysisMeta['ai_run_id']) && $style->dna_json !== null) {
                try {
                    $aiRun = \Modules\CoreAi\Models\AiRun::find($analysisMeta['ai_run_id']);
                    if ($aiRun !== null) {
                        \Modules\CoreAi\Models\AiProvenance::record(
                            $style,
                            'dna_json',
                            json_encode($dna),
                            $aiRun,
                            $userId,
                        );
                    }
                } catch (\Throwable) {
                    // Provenance không chặn lưu hồ sơ.
                }
            }

            if (! empty($data['slug'])) {
                $style->syncSlugNow($data['slug']);
            }

            $this->syncTaxonomy($style, $data);

            if (! empty($data['reference_media_id'])) {
                $style->syncMedia([(int) $data['reference_media_id']], 'reference');
            }

            if (array_key_exists('shots', $data) && is_array($data['shots'])) {
                $this->syncShots($style, $data['shots']);
            }

            return $style->fresh(['referenceMedia', 'categories', 'tags', 'shots']);
        });

        return BaseResponse::created(
            (new VisualStyleResource($style))->resolve($request),
            'Tạo hồ sơ Visual Style thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xem chi tiết 1 hồ sơ Visual Style (phục vụ poll giải mã & Edit)
     * =====================================================================
     *
     * INPUT:
     * - Request $request
     * - VisualStyle $visual_style
     *
     * OUTPUT:
     * - \Illuminate\Http\JsonResponse: 200 BaseResponse::success
     *
     * SIDE EFFECT:
     * - Eager load quan hệ referenceMedia, categories, tags, shots.
     *
     * EXCEPTION/TRANSACTION:
     * - Không mở transaction.
     * =====================================================================
     */
    public function show(Request $request, VisualStyle $visual_style)
    {
        $visual_style->load(['referenceMedia', 'categories', 'tags', 'shots']);

        return BaseResponse::success(
            (new VisualStyleResource($visual_style))->resolve($request),
            'Lấy chi tiết Visual Style thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật hồ sơ Visual Style, tăng version và đồng bộ quan hệ
     * =====================================================================
     *
     * Chi tiết triển khai:
     * - Khóa hàng `lockForUpdate()` trong DB::transaction.
     * - Chỉ đồng bộ slug khi client gửi trường `slug` khác slug hiện tại
     *   (đổi `name` không tự đổi slug).
     * - Đồng bộ taxonomy, media slot `reference` và danh sách `shots` nếu truyền.
     *
     * INPUT:
     * - UpdateVisualStyleRequest $request
     * - VisualStyle $visual_style
     *
     * OUTPUT:
     * - \Illuminate\Http\JsonResponse: 200 BaseResponse::success
     *
     * SIDE EFFECT:
     * - Cập nhật visual_styles và các bảng quan hệ.
     *
     * EXCEPTION/TRANSACTION:
     * - Chạy trọn gói trong DB::transaction.
     * =====================================================================
     */
    public function update(UpdateVisualStyleRequest $request, VisualStyle $visual_style)
    {
        $data = $request->validated();
        $userId = $request->user()?->id;

        $style = DB::transaction(function () use ($visual_style, $data, $userId): VisualStyle {
            /** @var VisualStyle $locked */
            $locked = VisualStyle::query()->whereKey($visual_style->id)->lockForUpdate()->firstOrFail();

            $updates = [
                'updated_by' => $userId,
                'version'    => ((int) $locked->version) + 1,
            ];

            if (array_key_exists('name', $data)) {
                $updates['name'] = trim($data['name']);
            }
            if (array_key_exists('description', $data)) {
                $updates['description'] = $data['description'];
            }
            if (array_key_exists('reference_media_id', $data)) {
                $updates['reference_media_id'] = $data['reference_media_id'];
            }
            if (array_key_exists('dna_json', $data)) {
                $updates['dna_json'] = is_array($data['dna_json'])
                    ? VisualStyleDnaDefinition::normalizeDna($data['dna_json'])
                    : null;
            }
            if (array_key_exists('negative_prompt', $data)) {
                $updates['negative_prompt'] = $data['negative_prompt'];
            }
            if (array_key_exists('status', $data) && $data['status'] !== null) {
                $updates['status'] = $data['status'];
            }
            if (array_key_exists('is_enabled', $data) && $data['is_enabled'] !== null) {
                $updates['is_enabled'] = (bool) $data['is_enabled'];
            }

            $locked->fill($updates);
            $locked->save();

            if (array_key_exists('slug', $data) && ! empty($data['slug']) && $data['slug'] !== $locked->slug_text) {
                $locked->syncSlugNow($data['slug']);
            }

            $this->syncTaxonomy($locked, $data);

            if (array_key_exists('reference_media_id', $data)) {
                if (! empty($data['reference_media_id'])) {
                    $locked->syncMedia([(int) $data['reference_media_id']], 'reference');
                } else {
                    $locked->detachAllMedia('reference');
                }
            }

            if (array_key_exists('shots', $data) && is_array($data['shots'])) {
                $this->syncShots($locked, $data['shots']);
            }

            return $locked->fresh(['referenceMedia', 'categories', 'tags', 'shots']);
        });

        return BaseResponse::success(
            (new VisualStyleResource($style))->resolve($request),
            'Cập nhật hồ sơ Visual Style thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa hồ sơ Visual Style, gỡ media usages và giải phóng slug
     * =====================================================================
     *
     * INPUT:
     * - VisualStyle $visual_style
     *
     * OUTPUT:
     * - \Illuminate\Http\JsonResponse: 204 No Content
     *
     * SIDE EFFECT:
     * - Gỡ usages media slot `reference`, xóa cứng visual_style (cascade shots
     *   và xóa slug qua hook `booted()` của model).
     *
     * EXCEPTION/TRANSACTION:
     * - Chạy trong DB::transaction.
     * =====================================================================
     */
    public function destroy(VisualStyle $visual_style)
    {
        DB::transaction(function () use ($visual_style): void {
            $visual_style->detachAllMedia('reference');
            $visual_style->delete();
        });

        return BaseResponse::noContent();
    }

    /**
     * CHỨC NĂNG: Đồng bộ categories/tags/new_tags khi request có truyền trường tương ứng.
     * INPUT: VisualStyle $style, array $data. OUTPUT: void.
     */
    protected function syncTaxonomy(VisualStyle $style, array $data): void
    {
        $payload = [];

        if (array_key_exists('category_ids', $data)) {
            $payload['categories'] = $data['category_ids'] ?? [];
        }
        if (array_key_exists('new_categories', $data)) {
            $payload['new_categories'] = $data['new_categories'] ?? [];
        }
        if (array_key_exists('tag_ids', $data)) {
            $payload['tags'] = $data['tag_ids'] ?? [];
        }
        if (array_key_exists('new_tags', $data)) {
            $payload['new_tags'] = $data['new_tags'] ?? [];
        }

        if ($payload !== []) {
            $style->syncTaxonomyWithNew($payload);
        }
    }

    /**
     * CHỨC NĂNG: Đồng bộ danh sách góc chụp (upsert theo code, gỡ code không còn trong list).
     * INPUT: VisualStyle $style, array $shots. OUTPUT: void.
     */
    protected function syncShots(VisualStyle $style, array $shots): void
    {
        $keptCodes = [];

        foreach ($shots as $index => $item) {
            $code = strtolower(trim((string) ($item['code'] ?? '')));
            if ($code === '') {
                continue;
            }

            $keptCodes[] = $code;

            VisualStyleShot::query()->updateOrCreate(
                [
                    'visual_style_id' => $style->id,
                    'code'            => $code,
                ],
                [
                    'name'                      => trim((string) $item['name']),
                    'description'               => $item['description'] ?? null,
                    'composition_override_json' => $item['composition_override_json'] ?? null,
                    'camera_override_json'      => $item['camera_override_json'] ?? null,
                    'prompt_suffix'             => $item['prompt_suffix'] ?? null,
                    'suggested_aspect_ratio'    => $item['suggested_aspect_ratio'] ?? '16:9',
                    'sort_order'                => isset($item['sort_order']) ? (int) $item['sort_order'] : ($index * 10),
                    'is_active'                 => array_key_exists('is_active', $item) ? (bool) $item['is_active'] : true,
                ],
            );
        }

        $style->shots()->whereNotIn('code', $keptCodes)->delete();
    }
}
