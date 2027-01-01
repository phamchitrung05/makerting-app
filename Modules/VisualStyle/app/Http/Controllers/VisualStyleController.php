<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Media\Support\MediaMetadataHelper;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Http\Requests\StoreVisualStyleRequest;
use Modules\VisualStyle\Http\Requests\UpdateVisualStyleRequest;
use Modules\VisualStyle\Http\Resources\VisualStyleResource;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\VisualPromptPack;
use Modules\VisualStyle\Services\VisualStyleCrudService;
use Modules\VisualStyle\Services\VisualStyleDnaDefinition;
use Modules\VisualStyle\Services\VisualStyleLabService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller mỏng điều phối CRUD hồ sơ Visual Style & cấp
 * cấu hình options 8 DNA (`< 160` dòng — ủy quyền nghiệp vụ cho
 * `VisualStyleCrudService`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options(): trả danh mục màu, nhãn vai trò, cấu hình 8 DNA, presets loại thiết kế, tỷ lệ ảnh & models.
 * - index(): phân trang danh sách Visual Style & KPI `status_counts`.
 * - store(): tạo mới Visual Style qua `VisualStyleCrudService::create()`.
 * - show(): trả chi tiết 1 Visual Style.
 * - update(): cập nhật Visual Style qua `VisualStyleCrudService::update()`.
 * - destroy(): xóa Visual Style qua `VisualStyleCrudService::delete()`.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Yêu cầu lấy cấu hình hoặc thao tác hồ sơ.
 * - OUTPUT: Phản hồi JSON chứa cấu hình hoặc dữ liệu hồ sơ.
 * =====================================================================
 */
class VisualStyleController extends Controller
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly VisualStyleCrudService $crudService,
    ) {}

    /** CHỨC NĂNG: Cấp cấu hình thiết kế. INPUT: Không. OUTPUT: JSON gồm DNA, màu, vai trò và model. */
    public function options()
    {
        $statuses = array_map(
            static fn (VisualStyleStatus $status) => ['value' => $status->value, 'label' => $status->label()],
            VisualStyleStatus::cases(),
        );
        $designTypes = array_map(
            static fn (VisualDesignType $type) => ['value' => $type->value, 'label' => $type->label(), 'is_flat_2d' => $type->isFlat2d()],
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
            'ingredient_categories'    => VisualIngredientCategory::options(),
            'brief_colors'             => collect(config('visualstyle.brief_colors'))
                ->map(fn (array $entry, string $name) => ['name' => $name, 'hex' => $entry['hex']])->values(),
            'color_role_labels'        => config('visualstyle.ingredient_dna.color_palette.fields.color_roles.role_labels'),
            'reference_roles'          => VisualReferenceRole::options(),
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

    /** CHỨC NĂNG: Danh sách phân trang hồ sơ Visual Style kèm bộ lọc & thống kê KPI. */
    public function index(Request $request)
    {
        $result = $this->crudService->listPaginated($request->query());
        $paginator = $result['paginator'];
        $paginator->through(static fn (VisualStyle $style) => (new VisualStyleResource($style))->resolve($request));

        return BaseResponse::success([
            'items'         => $paginator->items(),
            'itemsLength'   => $paginator->total(),
            'status_counts' => $result['status_counts'],
        ], 'Lấy danh sách Visual Style thành công', [
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }

    /** CHỨC NĂNG: Tạo mới hồ sơ Visual Style (201 Created). */
    public function store(StoreVisualStyleRequest $request)
    {
        $style = $this->crudService->create($request->validated(), $request->user()?->id);

        return BaseResponse::created(
            (new VisualStyleResource($style))->resolve($request),
            'Tạo hồ sơ Visual Style thành công',
        );
    }

    /** CHỨC NĂNG: Xem chi tiết 1 hồ sơ Visual Style. */
    public function show(Request $request, VisualStyle $visual_style)
    {
        $visual_style->load(['referenceMedia', 'categories', 'tags', 'shots']);

        return BaseResponse::success(
            (new VisualStyleResource($visual_style))->resolve($request),
            'Lấy chi tiết Visual Style thành công',
        );
    }

    /** CHỨC NĂNG: Cập nhật hồ sơ Visual Style, tăng version & đồng bộ quan hệ. */
    public function update(UpdateVisualStyleRequest $request, VisualStyle $visual_style)
    {
        $style = $this->crudService->update($visual_style, $request->validated(), $request->user()?->id);

        return BaseResponse::success(
            (new VisualStyleResource($style))->resolve($request),
            'Cập nhật hồ sơ Visual Style thành công',
        );
    }

    /** CHỨC NĂNG: Xóa hồ sơ Visual Style & gỡ media usages (204 No Content). */
    public function destroy(VisualStyle $visual_style)
    {
        $this->crudService->delete($visual_style);

        return BaseResponse::noContent();
    }
}
