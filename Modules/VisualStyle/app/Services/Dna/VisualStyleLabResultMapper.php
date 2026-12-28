<?php

namespace Modules\VisualStyle\Services\Dna;

use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\CoreAi\Models\AiRun;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Models\VisualStyle;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ dựng prompt & bóc tách kết quả Phòng thử DNA
 * (`VisualStyleLabResultMapper`), tách khỏi `VisualStyleLabService` để
 * giữ mỗi service gọn `< 450` dòng theo chuẩn kiến trúc.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - buildLabPrompt(): dựng chỉ dẫn 8 DNA chuẩn cho Agent `visual_style.art_director`.
 * - extractExecutionResult(): bóc tách ảnh `MediaAsset`, `compiled_prompt`, `revised_prompt`
 *   từ `AiAgentExecution::tool_trace_json` & `AiRun`.
 * =====================================================================
 */
class VisualStyleLabResultMapper
{
    /** CHỨC NĂNG: Dựng prompt hướng dẫn rõ ràng cho Agent `visual_style.art_director`. */
    public function buildLabPrompt(
        VisualStyle $style,
        string $subject,
        string $aspectRatio,
        string $instructions,
        string $shotCode,
        ?int $effectiveReferenceMediaId,
        string $folder,
    ): string {
        $lines = [
            "Nhiệm vụ: Chạy Phòng thử DNA cho hồ sơ Visual Style #{$style->id} ({$style->name}).",
            "1. Gọi `studio.query_data` với `entity` = \"visual_style\", `id` = {$style->id}, `fields` = [\"id\", \"name\", \"schema_version\", \"design_type\", \"reference_media_id\", \"negative_prompt\", \"dna\"], `includes` = [\"shots\"] để đọc đầy đủ 8 nhóm DNA, `style_constraints`, `subject_rules`, `negative_prompt` và danh sách `shots`.",
            "2. Biên soạn một `prompt` tiếng Anh tự nhiên diễn giải chuẩn xác DNA của hồ sơ này cho chủ thể: \"{$subject}\".",
        ];

        if ($shotCode !== '') {
            $lines[] = "   - Ưu tiên áp dụng góc chụp `shot_code` = \"{$shotCode}\" nếu có trong danh sách `shots` của hồ sơ.";
        }
        if ($instructions !== '') {
            $lines[] = "   - Chỉ dẫn bổ sung từ người thử nghiệm: \"{$instructions}\".";
        }

        $lines[] = '3. Bắt buộc gọi tool `media.generate_image` với các tham số sau:';
        $lines[] = '   - `prompt`: prompt tiếng Anh bạn vừa biên soạn từ DNA.';
        $lines[] = "   - `aspect_ratio`: \"{$aspectRatio}\".";
        $lines[] = "   - `visual_style_id`: {$style->id}.";
        $lines[] = "   - `folder`: \"{$folder}\".";

        if ($effectiveReferenceMediaId !== null) {
            $lines[] = "   - `reference_media_id`: {$effectiveReferenceMediaId} (giữ tham chiếu thị giác từ ảnh mẫu của hồ sơ).";
        } else {
            $lines[] = '   - KHÔNG truyền `reference_media_id`: chỉ tái hiện phong cách thuần túy qua văn bản DNA 8 nhóm và subject rules.';
        }

        $lines[] = '   - Truyền `negative_prompt` nếu hồ sơ có thiết lập hoặc cần loại trừ các yếu tố cấm trong `subject_rules.forbidden`.';
        $lines[] = '4. Sau khi `media.generate_image` trả về thành công, trả lời ngắn gọn bằng tiếng Việt kèm `media_asset_id`, `url` và tóm tắt cách bạn đã áp dụng DNA.';

        return implode("\n", $lines);
    }

    /**
     * CHỨC NĂNG: Bóc tách kết quả ảnh `MediaAsset` và prompt đã viết từ `AiAgentExecution`.
     *
     * @param  array<string, mixed>  $meta
     * @return array{generated: ?array<string, mixed>, aspect_ratio: ?string, warning: ?string}
     */
    public function extractExecutionResult(?AiAgentExecution $execution, array $meta): array
    {
        $rawTraces = is_array($execution?->tool_trace_json) ? $execution->tool_trace_json : [];
        $lastGenerateTrace = null;
        foreach ($rawTraces as $trace) {
            if (is_array($trace) && ($trace['tool_key'] ?? '') === 'media.generate_image') {
                $lastGenerateTrace = $trace;
            }
        }

        if ($lastGenerateTrace === null) {
            return [
                'generated'    => null,
                'aspect_ratio' => $meta['aspect_ratio'] ?? null,
                'warning'      => 'Agent chưa gọi công cụ media.generate_image. Hãy kiểm tra model văn bản của Agent đã bật khả năng "Gọi công cụ (tool_calling)" hay chưa.',
            ];
        }

        $generateStatus = (string) ($lastGenerateTrace['status'] ?? '');
        if ($generateStatus !== 'ok') {
            $traceErr = trim((string) ($lastGenerateTrace['error'] ?? ''));

            return [
                'generated'    => null,
                'aspect_ratio' => $lastGenerateTrace['arguments']['aspect_ratio'] ?? ($meta['aspect_ratio'] ?? null),
                'warning'      => $traceErr !== ''
                    ? "Công cụ media.generate_image báo lỗi: {$traceErr}"
                    : "Công cụ media.generate_image không thực thi thành công (trạng thái: {$generateStatus}).",
            ];
        }

        $args = is_array($lastGenerateTrace['arguments'] ?? null) ? $lastGenerateTrace['arguments'] : [];
        $previewRaw = (string) ($lastGenerateTrace['result_preview'] ?? '');
        $decodedPreview = json_decode($previewRaw, true);
        if (! is_array($decodedPreview)) {
            $decodedPreview = [];
        }

        $mediaAssetId = isset($decodedPreview['media_asset_id']) && is_numeric($decodedPreview['media_asset_id'])
            ? (int) $decodedPreview['media_asset_id']
            : null;
        if ($mediaAssetId === null && preg_match('/"media_asset_id"\s*:\s*(\d+)/', $previewRaw, $matches) === 1) {
            $mediaAssetId = (int) $matches[1];
        }

        $compiledPrompt = trim((string) ($args['prompt'] ?? ($decodedPreview['final_prompt'] ?? '')));
        $negativePrompt = trim((string) ($args['negative_prompt'] ?? ''));
        $aspectRatio = trim((string) ($args['aspect_ratio'] ?? ($decodedPreview['aspect_ratio'] ?? ($meta['aspect_ratio'] ?? ''))));
        $provider = $decodedPreview['provider'] ?? ($args['provider_key'] ?? ($meta['preferred_image_provider'] ?? null));
        $model = $decodedPreview['model'] ?? ($args['model_id'] ?? ($meta['preferred_image_model'] ?? null));

        $asset = $mediaAssetId !== null ? MediaAsset::query()->with('aiProvenances')->find($mediaAssetId) : null;
        if ($asset !== null) {
            return $this->mapFromMediaAsset($asset, $args, $meta, $compiledPrompt, $negativePrompt, $aspectRatio, $provider, $model);
        }

        if ($mediaAssetId !== null || ! empty($decodedPreview['url'])) {
            return [
                'generated' => [
                    'media_asset_id'     => $mediaAssetId,
                    'title'              => $decodedPreview['title'] ?? null,
                    'folder'             => $decodedPreview['folder'] ?? ($meta['preferred_image_folder'] ?? null),
                    'visibility'         => $decodedPreview['visibility'] ?? null,
                    'url'                => $decodedPreview['url'] ?? null,
                    'thumb_url'          => $decodedPreview['conversions']['thumb'] ?? ($decodedPreview['url'] ?? null),
                    'conversions'        => is_array($decodedPreview['conversions'] ?? null) ? $decodedPreview['conversions'] : [],
                    'width'              => $decodedPreview['width'] ?? null,
                    'height'             => $decodedPreview['height'] ?? null,
                    'mime'               => $decodedPreview['mime'] ?? null,
                    'aspect_ratio'       => $aspectRatio !== '' ? $aspectRatio : ($meta['aspect_ratio'] ?? null),
                    'compiled_prompt'    => $compiledPrompt !== '' ? $compiledPrompt : null,
                    'negative_prompt'    => $negativePrompt !== '' ? $negativePrompt : null,
                    'revised_prompt'     => null,
                    'shot_code'          => $args['shot_code'] ?? ($meta['shot_code'] ?? null),
                    'reference_media_id' => isset($args['reference_media_id']) ? (int) $args['reference_media_id'] : null,
                    'provider'           => $provider,
                    'model'              => $model,
                ],
                'aspect_ratio' => $aspectRatio !== '' ? $aspectRatio : ($meta['aspect_ratio'] ?? null),
                'warning'      => null,
            ];
        }

        return [
            'generated'    => null,
            'aspect_ratio' => $aspectRatio !== '' ? $aspectRatio : ($meta['aspect_ratio'] ?? null),
            'warning'      => 'Không trích xuất được media_asset_id từ kết quả sinh ảnh của Agent.',
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>  $meta
     * @return array{generated: array<string, mixed>, aspect_ratio: ?string, warning: null}
     */
    private function mapFromMediaAsset(
        MediaAsset $asset,
        array $args,
        array $meta,
        string $compiledPrompt,
        string $negativePrompt,
        string $aspectRatio,
        mixed $provider,
        mixed $model,
    ): array {
        $dto = MediaItemDto::fromModel($asset);
        $provenance = $asset->aiProvenances->sortByDesc('id')->first();
        $revisedPrompt = null;

        if ($provenance?->ai_run_id) {
            $aiRun = AiRun::query()->find($provenance->ai_run_id);
            $snapshot = is_array($aiRun?->connection_snapshot_json) ? $aiRun->connection_snapshot_json : [];
            $runInput = is_array($aiRun?->input_json) ? $aiRun->input_json : [];
            $runOutput = is_array($aiRun?->output_json) ? $aiRun->output_json : [];

            $provider = $snapshot['provider_key'] ?? $provider;
            $model = $snapshot['remote_model_id'] ?? $model;

            if (is_string($runInput['prompt'] ?? null) && trim($runInput['prompt']) !== '') {
                $compiledPrompt = trim($runInput['prompt']);
            }
            if (is_string($runInput['negative_prompt'] ?? null) && trim($runInput['negative_prompt']) !== '') {
                $negativePrompt = trim($runInput['negative_prompt']);
            }
            if (is_string($runOutput['revised_prompt'] ?? null) && trim($runOutput['revised_prompt']) !== '') {
                $revisedPrompt = trim($runOutput['revised_prompt']);
            }
        }

        return [
            'generated' => [
                'media_asset_id'     => $dto->id,
                'title'              => $dto->title,
                'folder'             => $dto->folder,
                'visibility'         => $dto->visibility,
                'url'                => $dto->url,
                'thumb_url'          => $dto->conversions['thumb'] ?? $dto->url,
                'conversions'        => $dto->conversions,
                'width'              => $dto->width,
                'height'             => $dto->height,
                'mime'               => $dto->mime,
                'aspect_ratio'       => $aspectRatio !== '' ? $aspectRatio : ($meta['aspect_ratio'] ?? null),
                'compiled_prompt'    => $compiledPrompt !== '' ? $compiledPrompt : null,
                'negative_prompt'    => $negativePrompt !== '' ? $negativePrompt : null,
                'revised_prompt'     => $revisedPrompt,
                'shot_code'          => $args['shot_code'] ?? ($meta['shot_code'] ?? null),
                'reference_media_id' => isset($args['reference_media_id']) ? (int) $args['reference_media_id'] : null,
                'provider'           => $provider,
                'model'              => $model,
            ],
            'aspect_ratio' => $aspectRatio !== '' ? $aspectRatio : ($meta['aspect_ratio'] ?? null),
            'warning'      => null,
        ];
    }
}
