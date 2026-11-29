<?php

namespace Modules\VisualStyle\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\VisualStyleSnapshotService;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `visual_style.get_dna` đọc chi tiết DNA của 1 Visual Style.
 * =====================================================================
 *
 * Cho phép AI Agent lấy trọn vẹn snapshot DNA 5 phân vùng (`composition`,
 * `camera`, `lighting`, `environment`, `color_mood`), `style_constraints`,
 * `subject_rules`, `negative_prompt` và danh sách góc chụp (`shots`) qua
 * `VisualStyleSnapshotService::snapshot()`, để Agent tự viết prompt ảnh
 * linh hoạt theo DNA thay vì phụ thuộc vào base prompt cứng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key()                : trả `'visual_style.get_dna'`.
 * - module()             : trả `'visualstyle'`.
 * - label()              : nhãn hiển thị trên AI Agent Studio UI.
 * - description()        : mô tả công dụng Tool cho Admin & LLM.
 * - requiredPermission() : yêu cầu quyền `'visual.style.view'`.
 * - toSdkTool()          : dựng Tool chuẩn `Laravel\Ai\Contracts\Tool`.
 * - executeGetDna()      : đọc snapshot DNA sạch trả cho LLM.
 * =====================================================================
 */
class GetVisualStyleDnaTool implements StudioToolContract
{
    public function __construct(
        protected ?VisualStyleSnapshotService $snapshots = null,
    ) {}

    /** INPUT: không. OUTPUT: string mã Tool duy nhất. */
    public function key(): string
    {
        return 'visual_style.get_dna';
    }

    /** INPUT: không. OUTPUT: string slug module sở hữu. */
    public function module(): string
    {
        return 'visualstyle';
    }

    /** INPUT: không. OUTPUT: string nhãn hiển thị trên Studio UI. */
    public function label(): string
    {
        return 'Đọc DNA Visual Style';
    }

    /** INPUT: không. OUTPUT: string mô tả chức năng cho Admin & LLM. */
    public function description(): string
    {
        return 'Đọc đầy đủ cấu trúc DNA 5 phân vùng, quy tắc bảo toàn/cấm (subject_rules), negative_prompt và danh sách shots của một Visual Style để hiểu rõ phong cách trước khi viết prompt hoặc sinh ảnh.';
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

        return new class($owner) implements Tool
        {
            public function __construct(
                protected GetVisualStyleDnaTool $owner,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->executeGetDna($request->all());
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'visual_style_id' => $schema->integer()
                        ->min(1)
                        ->required()
                        ->description('ID hồ sơ Visual Style cần đọc chi tiết DNA.'),
                ];
            }
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc snapshot DNA của 1 Visual Style và trả JSON cho LLM.
     * =====================================================================
     * INPUT: array<string, mixed> $args (`visual_style_id`).
     * OUTPUT: string JSON `{ ok, visual_style }`.
     * SIDE EFFECT: đọc `visual_styles` + `visual_style_shots` (read-only).
     * =====================================================================
     */
    public function executeGetDna(array $args): string
    {
        $styleId = (int) ($args['visual_style_id'] ?? 0);
        if ($styleId <= 0) {
            return $this->encodeJson([
                'ok' => false,
                'error' => 'validation_error',
                'message' => 'Thiếu visual_style_id hợp lệ.',
            ]);
        }

        $style = VisualStyle::query()->find($styleId);
        if ($style === null) {
            return $this->encodeJson([
                'ok' => false,
                'error' => 'not_found',
                'message' => "Không tìm thấy Visual Style #{$styleId}.",
            ]);
        }

        if (! $style->isUsable()) {
            return $this->encodeJson([
                'ok' => false,
                'error' => 'style_not_usable',
                'message' => "Visual Style #{$styleId} ({$style->name}) hiện chưa ở trạng thái khả dụng (status={$style->status}, is_enabled=" . ($style->is_enabled ? 'true' : 'false') . ').',
            ]);
        }

        $snapshotService = $this->snapshots ?? app(VisualStyleSnapshotService::class);
        $snapshot = $snapshotService->snapshot($style);

        return $this->encodeJson([
            'ok' => true,
            'visual_style' => [
                'visual_style_id' => $snapshot->id,
                'name' => $snapshot->name,
                'description' => $style->description,
                'status' => $snapshot->status,
                'schema_version' => $snapshot->schemaVersion,
                'reference_media_id' => $snapshot->referenceMediaId,
                'negative_prompt' => $snapshot->negativePrompt,
                'dna' => $snapshot->dnaJson,
                'shots' => $snapshot->shots,
            ],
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
