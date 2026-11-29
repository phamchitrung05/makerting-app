<?php

namespace Modules\VisualStyle\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleShot;
use Modules\VisualStyle\Services\VisualPromptBuilder;
use Modules\VisualStyle\Services\VisualStyleDnaDefinition;
use Stringable;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `visual_style.preview_prompt` ghép thử cấu trúc prompt.
 * =====================================================================
 *
 * Bọc `VisualPromptBuilder::build(..., persistPreview: false)` thành Tool
 * cho AI Agent kiểm tra nhanh cấu trúc 7 lớp, `aspect_ratio` hiệu lực và
 * `negative_prompt` trước khi điều chỉnh hoặc sinh ảnh thật (không tốn token AI
 * sinh ảnh và không ghi đè DB).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key()                : trả `'visual_style.preview_prompt'`.
 * - module()             : trả `'visualstyle'`.
 * - label()              : nhãn hiển thị trên AI Agent Studio UI.
 * - description()        : mô tả công dụng Tool cho Admin & LLM.
 * - requiredPermission() : yêu cầu quyền `'visual.style.view'`.
 * - toSdkTool()          : dựng Tool chuẩn `Laravel\Ai\Contracts\Tool`.
 * - executePreview()     : chạy builder thuần PHP và trả JSON cho LLM.
 * =====================================================================
 */
class PreviewDnaPromptTool implements StudioToolContract
{
    public function __construct(
        protected ?VisualPromptBuilder $promptBuilder = null,
    ) {}

    /** INPUT: không. OUTPUT: string mã Tool duy nhất. */
    public function key(): string
    {
        return 'visual_style.preview_prompt';
    }

    /** INPUT: không. OUTPUT: string slug module sở hữu. */
    public function module(): string
    {
        return 'visualstyle';
    }

    /** INPUT: không. OUTPUT: string nhãn hiển thị trên Studio UI. */
    public function label(): string
    {
        return 'Xem trước Prompt DNA';
    }

    /** INPUT: không. OUTPUT: string mô tả chức năng cho Admin & LLM. */
    public function description(): string
    {
        return 'Biên dịch nhanh prompt tham chiếu từ DNA của Visual Style và góc chụp (shot) mà không gọi model sinh ảnh.';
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
                protected PreviewDnaPromptTool $owner,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->executePreview($request->all());
            }

            public function schema(JsonSchema $schema): array
            {
                $aspectRatios = VisualStyleDnaDefinition::aspectRatios();

                return [
                    'visual_style_id' => $schema->integer()
                        ->min(1)
                        ->required()
                        ->description('ID của Visual Style đã usable.'),
                    'subject' => $schema->string()
                        ->required()
                        ->description('Mô tả chủ thể và bối cảnh chính cần tạo ảnh.'),
                    'shot_code' => $schema->string()
                        ->description('Mã góc chụp (vd: hero, thumbnail, social_feed, story, b_roll).'),
                    'instructions' => $schema->string()
                        ->description('Chỉ dẫn bổ sung cho bố cục, ánh sáng hoặc chi tiết mong muốn.'),
                    'aspect_ratio' => $schema->string()
                        ->enum($aspectRatios)
                        ->description('Tỷ lệ khung hình mong muốn (' . implode(', ', $aspectRatios) . ').'),
                    'purpose' => $schema->string()
                        ->description('Mục đích sử dụng tùy chọn (vd: thumbnail, hero, b_roll, portrait).'),
                ];
            }
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chạy `VisualPromptBuilder` ở chế độ không lưu preview DB.
     * =====================================================================
     * INPUT: array<string, mixed> $args.
     * OUTPUT: string JSON `{ ok, prompt, negative_prompt, aspect_ratio, layers }`.
     * =====================================================================
     */
    public function executePreview(array $args): string
    {
        $styleId = (int) ($args['visual_style_id'] ?? 0);
        $subject = trim((string) ($args['subject'] ?? ''));

        if ($styleId <= 0 || $subject === '') {
            return $this->encodeJson([
                'ok' => false,
                'error' => 'validation_error',
                'message' => 'Cần truyền visual_style_id hợp lệ và subject không rỗng.',
            ]);
        }

        $style = VisualStyle::query()->with(['categories', 'tags'])->find($styleId);
        if ($style === null) {
            return $this->encodeJson([
                'ok' => false,
                'error' => 'not_found',
                'message' => "Không tìm thấy Visual Style #{$styleId}.",
            ]);
        }

        $shot = $this->resolveShot($style, isset($args['shot_code']) ? (string) $args['shot_code'] : null);
        if (isset($args['shot_code']) && trim((string) $args['shot_code']) !== '' && $shot === null) {
            return $this->encodeJson([
                'ok' => false,
                'error' => 'shot_not_found',
                'message' => "Không tìm thấy góc chụp đang bật với code '" . trim((string) $args['shot_code']) . "' trên Visual Style #{$styleId}.",
            ]);
        }

        try {
            $builder = $this->promptBuilder ?? app(VisualPromptBuilder::class);
            $compiled = $builder->build(
                style: $style,
                shot: $shot,
                userVars: [
                    'subject' => $subject,
                    'instructions' => trim((string) ($args['instructions'] ?? '')),
                    'aspect_ratio' => trim((string) ($args['aspect_ratio'] ?? '')),
                ],
                purpose: isset($args['purpose']) && trim((string) $args['purpose']) !== ''
                    ? trim((string) $args['purpose'])
                    : null,
                persistPreview: false,
            );

            return $this->encodeJson([
                'ok' => true,
                'visual_style_id' => $style->id,
                'shot_code' => $shot?->code,
                'prompt' => $compiled->prompt,
                'negative_prompt' => $compiled->negativePrompt,
                'aspect_ratio' => $compiled->aspectRatio,
                'has_reference_image' => $compiled->referenceImages !== [],
                'layers' => $compiled->layers,
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->encodeJson([
                'ok' => false,
                'error' => 'invalid_state',
                'message' => $e->getMessage(),
            ]);
        } catch (Throwable $e) {
            return $this->encodeJson([
                'ok' => false,
                'error' => 'preview_failed',
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * CHỨC NĂNG: Tìm shot đang bật theo mã `code` trên style.
     * INPUT: VisualStyle $style, ?string $shotCode. OUTPUT: ?VisualStyleShot.
     */
    protected function resolveShot(VisualStyle $style, ?string $shotCode): ?VisualStyleShot
    {
        $code = trim((string) $shotCode);
        if ($code === '') {
            return null;
        }

        return VisualStyleShot::query()
            ->where('visual_style_id', $style->id)
            ->where('code', $code)
            ->active()
            ->first();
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
