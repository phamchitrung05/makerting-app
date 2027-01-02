<?php

namespace Modules\VisualStyle\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Matching\VisualBriefSignalParser;
use Modules\VisualStyle\Services\Matching\VisualIngredientMatcherService;
use Modules\VisualStyle\Services\Matching\VisualToolInputService;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixGuard;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tìm chất liệu riêng từng ngăn bằng PHP, kiểm tra lại quyền ảnh.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - key(), module(), label(), description(): định danh và hướng dẫn tool.
 * - requiredPermission(), toolType(), impactLevel(): quyền và tác động.
 * - workflowExecutionKind(), workflowCategoryLabel(), workflowFieldsSchema(): schema Workflow.
 * - toSdkTool(): adapter SDK (__construct, description, handle, schema).
 * - execute(), search(): kiểm tra dữ liệu, gọi matcher không embedding và lọc kết quả.
 * - candidates(): nạp metadata theo lô, áp guard, rút gọn và sắp theo mật độ chữ.
 * - highlights(): lấy đặc trưng từng ngăn, gồm mã ruột, vỏ khung và zone_plan tối đa 200 ký tự.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Brief và bộ lọc → ứng viên an toàn; chỉ đọc DB.
 * =====================================================================
 */
class SearchVisualIngredientsTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'visual_style.search_ingredients';

    private const SECTIONS = [
        'typography' => 'typography', 'layout_frame' => 'composition',
        'background_texture' => 'environment', 'color_palette' => 'color_mood', 'decoration_motif' => 'decoration',
    ];

    /** CHỨC NĂNG: Định danh tool. INPUT: Không. OUTPUT: Khóa registry. */
    public function key(): string
    {
        return self::KEY;
    }

    /** CHỨC NĂNG: Xác định module. INPUT: Không. OUTPUT: Mã module. */
    public function module(): string
    {
        return 'visualstyle';
    }

    /** CHỨC NĂNG: Hiển thị tên tool. INPUT: Không. OUTPUT: Nhãn tiếng Việt. */
    public function label(): string
    {
        return 'Tìm chất liệu theo ngăn';
    }

    /** CHỨC NĂNG: Hướng dẫn Agent. INPUT: Không. OUTPUT: Mô tả ngắn. */
    public function description(): string
    {
        return 'Tìm riêng một hoặc nhiều ngăn chất liệu bằng từ khóa và màu, không gọi AI hay embedding. Hỗ trợ tránh màu và ưu tiên mật độ chữ bố cục. Trả dna_source_token để đưa vào visual_style.resolve_mix, quyền dùng ảnh và đặc trưng gọn.';
    }

    /** CHỨC NĂNG: Khai báo quyền. INPUT: Không. OUTPUT: Quyền xem. */
    public function requiredPermission(): ?string
    {
        return 'visual.style.view';
    }

    /** CHỨC NĂNG: Phân loại tool. INPUT: Không. OUTPUT: TYPE_SPECIFIC. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /** CHỨC NĂNG: Khai báo tác động. INPUT: Không. OUTPUT: IMPACT_READ. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_READ;
    }

    /** CHỨC NĂNG: Khai báo thực thi. INPUT: Không. OUTPUT: KIND_PHP. */
    public function workflowExecutionKind(): string
    {
        return WorkflowCallableToolContract::KIND_PHP;
    }

    /** CHỨC NĂNG: Gom nhóm Workflow. INPUT: Không. OUTPUT: Nhãn nhóm. */
    public function workflowCategoryLabel(): string
    {
        return 'Thiết kế & Visual Style';
    }

    /** CHỨC NĂNG: Khai báo đầu vào chung. INPUT: Không. OUTPUT: Schema SDK/Workflow. */
    public function workflowFieldsSchema(): array
    {
        return [
            ['key' => 'query_text', 'type' => 'textarea', 'label' => 'Mô tả chất liệu', 'required' => true,
                'description' => 'Ví dụ: chữ viết tay uốn lượn, bố cục tem nhiều chữ rõ ràng, giấy kraft mộc.'],
            ['key' => 'categories_json', 'type' => 'json', 'label' => 'Ngăn chất liệu',
                'description' => 'Mảng JSON hoặc chuỗi dấu phẩy: typography, layout_frame, background_texture, color_palette, decoration_motif. Bỏ trống để tìm cả 5.'],
            ['key' => 'avoid_colors_json', 'type' => 'json', 'label' => 'Màu cần tránh',
                'description' => 'Danh sách HEX hoặc tên màu tiếng Việt.'],
            ['key' => 'text_density', 'type' => 'select', 'label' => 'Mật độ chữ',
                'options' => [['value' => 'minimal', 'label' => 'Ít chữ'], ['value' => 'moderate', 'label' => 'Vừa phải'], ['value' => 'dense', 'label' => 'Nhiều chữ']],
                'description' => 'Ưu tiên bố cục khớp mật độ chữ; vẫn giữ ứng viên chưa gắn nhãn.'],
            ['key' => 'limit', 'type' => 'integer', 'label' => 'Số ứng viên mỗi ngăn', 'default' => 3,
                'min' => 1, 'max' => 5, 'description' => 'Tối đa 1–5 ứng viên mỗi ngăn.'],
        ];
    }

    /** CHỨC NĂNG: Bọc tool cho SDK. INPUT: Ngữ cảnh. OUTPUT: Adapter dùng cùng schema. */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        /**
         * CHỨC NĂNG FILE: Adapter SDK tìm chất liệu.
         * CÁC HÀM/METHOD TRONG FILE: __construct(), description(), handle(), schema().
         * INPUT/OUTPUT CỦA CLASS (tổng thể): Tool và request → schema, JSON.
         */
        return new class($this) implements Tool
        {
            /** CHỨC NĂNG: Giữ tool chủ. INPUT: Tool. OUTPUT: Adapter. */
            public function __construct(private SearchVisualIngredientsTool $owner) {}

            /** CHỨC NĂNG: Mô tả tool. INPUT: Không. OUTPUT: Chuỗi. */
            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            /** CHỨC NĂNG: Chạy nghiệp vụ. INPUT: Request SDK. OUTPUT: JSON. */
            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all());
            }

            /** CHỨC NĂNG: Khai báo giới hạn SDK. INPUT: Bộ schema. OUTPUT: Thuộc tính tool. */
            public function schema(JsonSchema $schema): array
            {
                $props = $this->owner->buildSdkSchemaFromWorkflowFields($schema);
                $props['limit']->min(1)->max(5);

                return $props;
            }
        };
    }

    /** CHỨC NĂNG: Trả lỗi nhập liệu an toàn. INPUT: Tham số. OUTPUT: JSON kết quả hoặc error. */
    public function execute(array $args): string
    {
        try {
            $result = $this->search($args);
        } catch (InvalidArgumentException $e) {
            $result = ['ok' => false, 'error' => $e->getMessage()];
        }

        return (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** CHỨC NĂNG: Tìm bằng matcher hiện có và tắt embedding trong phạm vi lời gọi. INPUT: Args. OUTPUT: Ứng viên; chỉ đọc DB. */
    private function search(array $args): array
    {
        $query = $args['query_text'] ?? null;
        if (! is_string($query) || trim($query) === '') {
            throw new InvalidArgumentException('query_text không được để trống.');
        }
        $query = trim($query);
        $categories = VisualToolInputService::strings($args['categories'] ?? $args['categories_json'] ?? null, 'categories');
        $categories = $categories ?: array_keys(self::SECTIONS);
        if (array_diff($categories, array_keys(self::SECTIONS))) {
            throw new InvalidArgumentException('Ngăn chất liệu không hợp lệ.');
        }
        $density = $args['text_density'] ?? null;
        $density = $density === '' ? null : $density;
        if ($density !== null && ! in_array($density, ['minimal', 'moderate', 'dense'], true)) {
            throw new InvalidArgumentException('text_density không hợp lệ.');
        }
        $value = $args['limit'] ?? 3;
        if (filter_var($value, FILTER_VALIDATE_INT) === false || is_bool($value)) {
            throw new InvalidArgumentException('limit phải là số nguyên.');
        }
        $limit = max(1, min(5, (int) $value));
        $brief = app(VisualBriefSignalParser::class)->parse($query);
        $avoid = VisualToolInputService::avoid($args['avoid_colors'] ?? $args['avoid_colors_json'] ?? null);
        $brief['color_intent']['avoid'] = array_merge($brief['color_intent']['avoid'] ?? [], $avoid);
        $fetchLimit = $density !== null && in_array('layout_frame', $categories, true) ? min(10, $limit * 3) : $limit;
        $config = config();
        $embedding = $config->get('visualstyle.embedding.enabled');
        try {
            $config->set('visualstyle.embedding.enabled', false);
            $matched = app(VisualIngredientMatcherService::class)->matchCandidatesBySection($query, $brief, $fetchLimit);
        } finally {
            $config->set('visualstyle.embedding.enabled', $embedding);
        }
        $byCategory = $this->candidates($matched, $categories, $density, $limit);

        return ['ok' => true, 'query_text' => $query, 'categories' => $categories, 'text_density' => $density,
            'total_candidates' => array_sum(array_map('count', $byCategory)), 'ingredients_by_category' => $byCategory];
    }

    /**
     * CHỨC NĂNG: Nạp một lô nguồn và eager-load phân tích, không query trong vòng lặp.
     * INPUT: Ứng viên theo DNA, ngăn, mật độ, giới hạn. OUTPUT: Map ngăn với ứng viên qua kiểm tra quyền.
     */
    private function candidates(array $matched, array $categories, ?string $density, int $limit): array
    {
        $ids = [];
        foreach ($categories as $category) {
            array_push($ids, ...array_column($matched[self::SECTIONS[$category]] ?? [], 'reference_id'));
        }
        $refs = $ids === [] ? collect() : VisualReference::query()->with('latestAnalysis')
            ->whereIn('id', array_unique($ids))->where('status', '!=', VisualReference::STATUS_REVOKED)
            ->where('usage_scope', VisualReferenceUsageScope::LibraryShared->value)->get()->keyBy('id');
        $guard = app(VisualStyleMixGuard::class);
        $result = array_fill_keys($categories, []);
        foreach ($categories as $category) {
            $section = self::SECTIONS[$category];
            foreach ($matched[$section] ?? [] as $item) {
                $ref = $refs->get($item['reference_id']);
                $permission = $guard->inspectReferencePermission($ref, $section);
                if (! $permission['allow_dna'] || $ref->ingredient_category !== $category
                    || ! $ref->latestAnalysis || $ref->latestAnalysis->is_stale || ! is_array($ref->latestAnalysis->raw_dna_json)) {
                    continue;
                }
                $highlights = $this->highlights($item, $ref, $category);
                if ($category === 'layout_frame' && $density !== null) {
                    $highlights['text_density_matched'] = ($highlights['text_density'] ?? null) === $density;
                }
                $result[$category][] = [
                    'ref_id' => (int) $ref->id, 'dna_source_token' => 'ref:'.$ref->id,
                    'ingredient_category' => $category, 'category_label' => VisualIngredientCategory::from($category)->label(),
                    'recommended_dna_section' => $section, 'title' => $item['title'] ?? '',
                    'summary' => $item['search_description'] ?? '', 'score' => $item['score'] ?? 0,
                    'matched_keywords' => $item['matched_keywords'] ?? [],
                    'allow_image_gen' => (bool) $permission['allow_image_gen'], 'highlights' => $highlights,
                ];
            }
            if ($category === 'layout_frame' && $density !== null) {
                usort($result[$category], static fn ($a, $b) => $b['highlights']['text_density_matched'] <=> $a['highlights']['text_density_matched']);
            }
            $result[$category] = array_slice($result[$category], 0, $limit);
        }

        return $result;
    }

    /**
     * CHỨC NĂNG: Chọn đặc trưng bố cục ruột, vỏ khung và companion; rút zone_plan còn 200 ký tự UTF-8.
     * INPUT: Ứng viên, nguồn, ngăn. OUTPUT: Đặc trưng gọn, không thêm khóa rỗng cho mẫu cũ.
     */
    private function highlights(array $item, VisualReference $ref, string $category): array
    {
        $keys = match ($category) {
            'layout_frame' => ['layout_mode', 'primary_pattern', 'secondary_pattern', 'focal_role', 'text_density', 'image_text_relation', 'hierarchy', 'zone_plan'],
            'background_texture' => ['recolorable', 'surface_texture', 'background_type'],
            'color_palette' => ['palette_hex', 'temperature', 'contrast'],
            'typography' => ['font_group', 'weight', 'readability', 'lettering_mood'],
            default => ['motif_groups', 'density', 'technique'],
        };
        $preview = is_array($item['section_preview'] ?? null) ? $item['section_preview'] : [];
        $result = array_intersect_key($preview, array_flip($keys));
        $dna = is_array($ref->latestAnalysis->ingredient_dna_json ?? null) ? $ref->latestAnalysis->ingredient_dna_json : [];
        $raw = is_array($ref->latestAnalysis->raw_dna_json ?? null) ? $ref->latestAnalysis->raw_dna_json : [];
        if ($category === 'layout_frame') {
            if (is_string($result['zone_plan'] ?? null)) {
                $result['zone_plan'] = mb_substr($result['zone_plan'], 0, 200, 'UTF-8');
            }
            foreach ([$raw['environment']['frame_style'] ?? null, $dna['fields']['frame_style'] ?? null] as $frameStyle) {
                if (is_string($frameStyle) && trim($frameStyle) !== '') {
                    $result['frame_style'] = $frameStyle;
                    break;
                }
            }
        } elseif ($category === 'background_texture') {
            $recolorable = $dna['fields']['recolorable'] ?? $dna['recolorable'] ?? $raw['environment']['recolorable'] ?? $raw['recolorable'] ?? null;
            if (is_bool($recolorable)) {
                $result['recolorable'] = $recolorable;
            }
            $surface = $result['surface_texture'] ?? $raw['camera']['surface_texture'] ?? $dna['fields']['surface_type'] ?? null;
            if (is_string($surface) && trim($surface) !== '') {
                $result['surface_texture'] = $surface;
            }
        } elseif ($category === 'decoration_motif') {
            $technique = $result['technique'] ?? $raw['illustration']['technique'] ?? $dna['fields']['technique'] ?? null;
            if (is_string($technique) && trim($technique) !== '') {
                $result['technique'] = $technique;
            }
        } elseif ($category === 'typography') {
            $readability = $result['readability'] ?? $dna['fields']['readability'] ?? null;
            if (is_string($readability) && trim($readability) !== '') {
                $result['readability'] = $readability;
            }
        }
        if (isset($result['palette_hex']) && is_array($result['palette_hex'])) {
            $result['palette_hex'] = array_slice($result['palette_hex'], 0, 5);
        }

        return $result;
    }
}
