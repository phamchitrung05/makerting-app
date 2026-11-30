<?php

namespace Modules\VisualStyle\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\VisualStyle\Models\VisualStyle;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `visual_style.list_active` liệt kê các Visual Style khả dụng.
 * =====================================================================
 *
 * Thuộc `Modules/VisualStyle` (Tầng 4), cài đặt `StudioToolContract` (Tầng 0)
 * để AI Agent ở `AiAgentStudio` tra cứu nhanh các phong cách hình ảnh đang
 * bật (`is_enabled = true`, mặc định `status = active`), kèm danh sách góc
 * chụp (`shots`) và tóm tắt các thông số DNA cốt lõi.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key()                : trả `'visual_style.list_active'`.
 * - module()             : trả `'visualstyle'`.
 * - label()              : nhãn hiển thị trên AI Agent Studio UI.
 * - description()        : mô tả công dụng Tool cho Admin & LLM.
 * - requiredPermission() : yêu cầu quyền `'visual.style.view'`.
 * - toSdkTool()          : dựng Tool chuẩn `Laravel\Ai\Contracts\Tool`.
 * - executeList()        : truy vấn danh sách `VisualStyle` và trả JSON sạch.
 * =====================================================================
 */
class ListVisualStylesTool implements StudioToolContract
{
    private const DEFAULT_LIMIT = 10;

    private const MAX_LIMIT = 20;

    /** INPUT: không. OUTPUT: string mã Tool duy nhất. */
    public function key(): string
    {
        return 'visual_style.list_active';
    }

    /** INPUT: không. OUTPUT: string slug module sở hữu. */
    public function module(): string
    {
        return 'visualstyle';
    }

    /** INPUT: không. OUTPUT: string nhãn hiển thị trên Studio UI. */
    public function label(): string
    {
        return 'Liệt kê Visual Style';
    }

    /** INPUT: không. OUTPUT: string mô tả chức năng cho Admin & LLM. */
    public function description(): string
    {
        return 'Tìm kiếm và liệt kê các hồ sơ Visual Style (phong cách hình ảnh DNA) đang bật cùng các góc chụp (shots) hỗ trợ.';
    }

    /** INPUT: không. OUTPUT: string quyền Spatie bắt buộc (`visual.style.view`). */
    public function requiredPermission(): ?string
    {
        return 'visual.style.view';
    }

    /**
     * CHỨC NĂNG: Dựng instance `Laravel\Ai\Contracts\Tool` gắn ngữ cảnh thực thi.
     * INPUT: AgentExecutionContextContract $context.
     * OUTPUT: Tool.
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;
        $maxLimit = self::MAX_LIMIT;

        return new class($owner, $maxLimit) implements Tool
        {
            public function __construct(
                protected ListVisualStylesTool $owner,
                protected int $maxLimit,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->executeList($request->all());
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'keyword' => $schema->string()
                        ->description('Từ khóa tìm theo tên hoặc mô tả Visual Style (để trống nếu muốn lấy tất cả).'),
                    'include_analyzed' => $schema->boolean()
                        ->description('Bật true để bao gồm cả style ở trạng thái analyzed ngoài active (mặc định false chỉ lấy active).'),
                    'limit' => $schema->integer()
                        ->min(1)
                        ->max($this->maxLimit)
                        ->description('Số lượng style tối đa cần trả về (mặc định 10, tối đa 20).'),
                ];
            }
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Truy vấn danh sách Visual Style khả dụng và tóm tắt DNA.
     * =====================================================================
     * INPUT: array<string, mixed> $args.
     * OUTPUT: string JSON `{ ok, count, items }`.
     * SIDE EFFECT: đọc bảng `visual_styles` + `visual_style_shots` (read-only).
     * =====================================================================
     */
    public function executeList(array $args): string
    {
        $keyword = trim((string) ($args['keyword'] ?? ''));
        $includeAnalyzed = (bool) ($args['include_analyzed'] ?? false);
        $limit = max(1, min(self::MAX_LIMIT, (int) ($args['limit'] ?? self::DEFAULT_LIMIT)));

        $query = VisualStyle::query()
            ->with(['shots' => fn ($q) => $q->active()])
            ->where('is_enabled', true);

        if ($includeAnalyzed) {
            $query->whereIn('status', ['active', 'analyzed']);
        } else {
            $query->where('status', 'active');
        }

        if ($keyword !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $keyword) . '%';
            $query->where(function (Builder $sub) use ($like): void {
                $sub->where('name', 'like', $like)
                    ->orWhere('description', 'like', $like);
            });
        }

        $items = $query
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(function (VisualStyle $style): array {
                $dna = is_array($style->dna_json) ? $style->dna_json : [];

                return [
                    'visual_style_id' => $style->id,
                    'name' => $style->name,
                    'description' => $style->description,
                    'status' => $style->status,
                    'has_reference_media' => $style->reference_media_id !== null,
                    'summary' => [
                        'shot_medium' => $dna['camera']['shot_medium'] ?? null,
                        'photography_style' => $dna['camera']['photography_style'] ?? null,
                        'lighting_tone' => $dna['lighting']['tone'] ?? null,
                        'color_grade' => $dna['color_mood']['grade'] ?? null,
                        'color_aesthetic' => $dna['color_mood']['color_aesthetic'] ?? null,
                        'color_temperature' => $dna['color_mood']['temperature'] ?? null,
                        'palette_hex' => $dna['color_mood']['palette_hex'] ?? [],
                    ],
                    'shots' => $style->shots->map(static fn ($shot): array => [
                        'id' => $shot->id,
                        'code' => $shot->code,
                        'name' => $shot->name,
                        'suggested_aspect_ratio' => $shot->suggested_aspect_ratio,
                    ])->values()->all(),
                ];
            })
            ->values()
            ->all();

        return $this->encodeJson([
            'ok' => true,
            'count' => count($items),
            'items' => $items,
        ]);
    }

    /**
     * CHỨC NĂNG: Mã hóa payload JSON UTF-8 an toàn cho LLM.
     * INPUT: array<string, mixed> $payload. OUTPUT: string JSON.
     */
    protected function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
