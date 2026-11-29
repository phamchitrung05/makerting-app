<?php

namespace Modules\VisualStyle\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\VisualStyle\Actions\GenerateImageFromDnaAction;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleShot;
use Modules\VisualStyle\Services\VisualStyleDnaDefinition;
use Stringable;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `visual_style.generate_image` sinh ảnh theo DNA & lưu Media.
 * =====================================================================
 *
 * Bọc `GenerateImageFromDnaAction::handle()` thành `StudioToolContract`
 * để AI Agent ở Tầng 3/4 sinh ảnh đồng bộ phong cách thương hiệu từ
 * `VisualStyle` và lưu thẳng vào thư viện `media_assets` (trả về ID ảnh,
 * URL preview và prompt thực tế đã dùng).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key()                : trả `'visual_style.generate_image'`.
 * - module()             : trả `'visualstyle'`.
 * - label()              : nhãn hiển thị trên AI Agent Studio UI.
 * - description()        : mô tả công dụng Tool cho Admin & LLM.
 * - requiredPermission() : yêu cầu quyền `'visual.generate'`.
 * - toSdkTool()          : dựng Tool chuẩn `Laravel\Ai\Contracts\Tool`.
 * - executeGenerate()    : chạy action sinh ảnh & lưu MediaAsset.
 * =====================================================================
 */
class GenerateImageFromDnaTool implements StudioToolContract
{
    public function __construct(
        protected ?GenerateImageFromDnaAction $action = null,
    ) {}

    /** INPUT: không. OUTPUT: string mã Tool duy nhất. */
    public function key(): string
    {
        return 'visual_style.generate_image';
    }

    /** INPUT: không. OUTPUT: string slug module sở hữu. */
    public function module(): string
    {
        return 'visualstyle';
    }

    /** INPUT: không. OUTPUT: string nhãn hiển thị trên Studio UI. */
    public function label(): string
    {
        return 'Sinh ảnh theo Visual Style DNA';
    }

    /** INPUT: không. OUTPUT: string mô tả chức năng cho Admin & LLM. */
    public function description(): string
    {
        return 'Sinh ảnh AI áp dụng đúng DNA phong cách từ hồ sơ Visual Style (kèm góc chụp shot nếu chọn) và lưu thẳng vào thư viện Media, trả về media_asset_id cùng preview_url.';
    }

    /** INPUT: không. OUTPUT: string quyền Spatie bắt buộc (`visual.generate`). */
    public function requiredPermission(): ?string
    {
        return 'visual.generate';
    }

    /**
     * CHỨC NĂNG: Dựng instance `Laravel\Ai\Contracts\Tool` gắn ngữ cảnh thực thi.
     * INPUT: AgentExecutionContextContract $context.
     * OUTPUT: Tool.
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected GenerateImageFromDnaTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->executeGenerate($request->all(), $this->context);
            }

            public function schema(JsonSchema $schema): array
            {
                $aspectRatios = VisualStyleDnaDefinition::aspectRatios();

                return [
                    'visual_style_id' => $schema->integer()
                        ->min(1)
                        ->required()
                        ->description('ID của Visual Style đã usable (active hoặc analyzed).'),
                    'subject' => $schema->string()
                        ->required()
                        ->description('Mô tả chủ thể và cảnh chính cần sinh ảnh (nên viết bằng tiếng Anh rõ ràng, súc tích).'),
                    'shot_code' => $schema->string()
                        ->description('Mã góc chụp (vd: hero, thumbnail, social_feed, story, b_roll).'),
                    'instructions' => $schema->string()
                        ->description('Chỉ dẫn bổ sung cho bố cục, ánh sáng, chất liệu hoặc sắc thái mong muốn.'),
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
     * CHỨC NĂNG: Gọi `GenerateImageFromDnaAction` và chuẩn hóa JSON trả về LLM.
     * =====================================================================
     * INPUT: array<string, mixed> $args, AgentExecutionContextContract $context.
     * OUTPUT: string JSON `{ ok, media_asset_id, preview_url, aspect_ratio, ... }`.
     * SIDE EFFECT: gọi AI sinh ảnh, tạo bản ghi `media_assets` và `AiProvenance`.
     * =====================================================================
     */
    public function executeGenerate(array $args, AgentExecutionContextContract $context): string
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

        $aspectRatio = trim((string) ($args['aspect_ratio'] ?? ''));
        if ($aspectRatio !== '' && ! VisualStyleDnaDefinition::isValidAspectRatio($aspectRatio)) {
            return $this->encodeJson([
                'ok' => false,
                'error' => 'validation_error',
                'message' => 'Tỷ lệ khung hình phải thuộc: ' . implode(', ', VisualStyleDnaDefinition::aspectRatios()) . '.',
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

        $shot = null;
        $shotCode = trim((string) ($args['shot_code'] ?? ''));
        if ($shotCode !== '') {
            $shot = VisualStyleShot::query()
                ->where('visual_style_id', $style->id)
                ->where('code', $shotCode)
                ->active()
                ->first();

            if ($shot === null) {
                return $this->encodeJson([
                    'ok' => false,
                    'error' => 'shot_not_found',
                    'message' => "Không tìm thấy góc chụp đang bật với code '{$shotCode}' trên Visual Style #{$styleId}.",
                ]);
            }
        }

        try {
            $action = $this->action ?? app(GenerateImageFromDnaAction::class);
            $out = $action->handle(
                style: $style,
                shot: $shot,
                userVars: [
                    'subject' => $subject,
                    'instructions' => trim((string) ($args['instructions'] ?? '')),
                    'aspect_ratio' => $aspectRatio,
                ],
                purpose: isset($args['purpose']) && trim((string) $args['purpose']) !== ''
                    ? trim((string) $args['purpose'])
                    : null,
                userId: $context->userId(),
            );

            $dto = $out['result'];

            return $this->encodeJson([
                'ok' => true,
                'visual_style_id' => $style->id,
                'shot_code' => $shot?->code,
                'media_asset_id' => $dto->mediaAssetId,
                'preview_url' => $dto->previewUrl,
                'aspect_ratio' => $dto->aspectRatio,
                'prompt_used' => $dto->promptUsed,
                'ai_run_id' => $dto->aiRunId,
                'model' => $out['model'] ?? null,
                'provider' => $out['provider'] ?? null,
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->encodeJson([
                'ok' => false,
                'error' => 'invalid_state',
                'message' => $e->getMessage(),
            ]);
        } catch (AiGatewayException $e) {
            return $this->encodeJson([
                'ok' => false,
                'error' => $e->errorCode(),
                'message' => $e->getMessage(),
            ]);
        } catch (Throwable $e) {
            return $this->encodeJson([
                'ok' => false,
                'error' => 'generation_failed',
                'message' => $e->getMessage(),
            ]);
        }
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
