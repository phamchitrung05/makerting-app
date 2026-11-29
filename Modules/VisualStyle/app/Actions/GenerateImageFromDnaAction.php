<?php

namespace Modules\VisualStyle\Actions;

use Illuminate\Support\Str;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiImageRequest;
use Modules\CoreAi\Models\AiProvenance;
use Modules\CoreAi\Models\AiRun;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\DTOs\GenerationResultDto;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleShot;
use Modules\VisualStyle\Services\VisualPromptBuilder;
use Modules\VisualStyle\Services\VisualPromptPack;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Sinh ảnh AI từ DNA Visual Style và lưu vào Media Library.
 * =====================================================================
 *
 * Thực thi pipeline sinh ảnh đầy đủ (P2-03 Task 6):
 *   1. Gọi VisualPromptBuilder::build() ghép prompt 7 lớp (không ghi đè preview gốc).
 *   2. Đọc ảnh tham chiếu (nếu style có reference_media_id và cap bật) qua
 *      MediaUsageServiceContract::openReadStream để truyền kèm AiImageRequest.
 *   3. Gọi CoreAiGatewayContract::generateImage() sinh binary ảnh.
 *   4. Lưu binary ảnh vào `media_assets` bằng StoreGeneratedMediaAction::executeContent().
 *   5. Ghi AiProvenance trên MediaAsset trỏ về ai_run_id.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Tiêm builder, gateway AI, media usage & store generated action.
 * - handle(): Thực thi sinh ảnh → trả array gồm result (GenerationResultDto), layers, model, provider.
 * - loadReferenceAttachments(): Đọc stream ảnh tham chiếu thành attachment base64/url.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : VisualStyle, ?VisualStyleShot, userVars, ?purpose, ?userId.
 * - OUTPUT: array{result: GenerationResultDto, layers: array, model: ?string, provider: ?string}.
 * =====================================================================
 */
class GenerateImageFromDnaAction
{
    /**
     * CHỨC NĂNG: Khởi tạo action với các dependency liên module.
     * INPUT: VisualPromptBuilder, CoreAiGatewayContract, MediaUsageServiceContract, StoreGeneratedMediaAction.
     * OUTPUT: void.
     */
    public function __construct(
        protected readonly VisualPromptBuilder $promptBuilder,
        protected readonly CoreAiGatewayContract $ai,
        protected readonly MediaUsageServiceContract $media,
        protected readonly StoreGeneratedMediaAction $storeGeneratedMedia,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Biên dịch prompt 7 lớp, gọi AI sinh ảnh và lưu MediaAsset
     * =====================================================================
     *
     * INPUT:
     * - VisualStyle $style — hồ sơ DNA usable (analyzed/active + is_enabled).
     * - ?VisualStyleShot $shot — định dạng góc chụp tùy chọn.
     * - array $userVars — ['subject', 'instructions'?, 'aspect_ratio'?].
     * - ?string $purpose — specialty overlay tùy chọn.
     * - ?int $userId — id người khởi tạo.
     *
     * OUTPUT:
     * - array{result: GenerationResultDto, layers: array<string, string>, model: ?string, provider: ?string}
     *
     * SIDE EFFECT:
     * - Gọi CoreAiGateway (ghi ai_runs), lưu file + media_assets mới, ghi AiProvenance.
     *
     * EXCEPTION/TRANSACTION:
     * - InvalidArgumentException / RuntimeException / AiGatewayException truyền lên caller (job).
     * =====================================================================
     */
    public function handle(
        VisualStyle $style,
        ?VisualStyleShot $shot = null,
        array $userVars = [],
        ?string $purpose = null,
        ?int $userId = null,
    ): array {
        $style->loadMissing(['categories', 'tags', 'referenceMedia']);

        $compiled = $this->promptBuilder->build(
            style: $style,
            shot: $shot,
            userVars: $userVars,
            purpose: $purpose,
            persistPreview: false,
        );

        $referenceImages = [];
        if (VisualPromptPack::cap('reference_image') && $style->reference_media_id) {
            $referenceImages = $this->loadReferenceAttachments((int) $style->reference_media_id);
        }

        $aiRequest = new AiImageRequest(
            prompt: $compiled->prompt,
            negativePrompt: $compiled->negativePrompt,
            aspectRatio: $compiled->aspectRatio,
            referenceImages: $referenceImages,
            options: [
                'temperature' => VisualPromptPack::temperature('image', 0.7),
            ],
            module: 'visual-style',
            operation: 'generate-image',
        );

        $response = $this->ai->generateImage($aiRequest);
        $firstImage = $response->images[0] ?? null;
        $binary = is_array($firstImage) ? (string) ($firstImage['data'] ?? '') : '';

        if ($binary === '') {
            throw new \RuntimeException('Model sinh ảnh không trả về dữ liệu ảnh hợp lệ.');
        }

        $mime = is_array($firstImage) && ! empty($firstImage['mime'])
            ? (string) $firstImage['mime']
            : 'image/png';

        $aiRun = method_exists($this->ai, 'lastRun') ? $this->ai->lastRun() : null;
        $aiRunId = $aiRun?->id ? (string) $aiRun->id : null;

        $subjectShort = Str::limit(trim((string) ($userVars['subject'] ?? $style->name)), 80, '');
        $title = trim($style->name . ' — ' . $subjectShort);

        $asset = $this->storeGeneratedMedia->executeContent(
            $binary,
            new StoreGeneratedMediaDto(
                tmpPath: '',
                kind: MediaAsset::KIND_IMAGE,
                title: $title,
                folder: 'visual-styles/generated',
                visibility: MediaAsset::VISIBILITY_PUBLIC,
                createdBy: $userId,
                source: 'visual_style.generate',
                meta: array_filter([
                    'visual_style_id' => $style->id,
                    'shot_id'         => $shot?->id,
                    'shot_code'       => $shot?->code,
                    'subject'         => trim((string) ($userVars['subject'] ?? '')),
                    'aspect_ratio'    => $compiled->aspectRatio,
                    'prompt'          => $compiled->prompt,
                    'revised_prompt'  => $response->revisedPrompt,
                    'ai_run_id'       => $aiRunId,
                    'model'           => $response->remoteModelId,
                    'provider'        => $response->providerKey,
                ], static fn ($v) => $v !== null && $v !== ''),
                altText: $subjectShort,
                mime: $mime,
                description: $subjectShort,
                dedupe: false,
            ),
        );

        if ($aiRunId !== null) {
            try {
                $runModel = AiRun::find($aiRunId);
                if ($runModel !== null) {
                    AiProvenance::record(
                        $asset,
                        'generated_image',
                        $compiled->prompt,
                        $runModel,
                        $userId,
                    );
                }
            } catch (\Throwable) {
                // Provenance không chặn trả ảnh đã sinh.
            }
        }

        $dto = MediaItemDto::fromModel($asset->fresh());
        $previewUrl = $dto->conversions['featured'] ?? $dto->url ?? ($dto->conversions['thumb'] ?? null);

        return [
            'result' => new GenerationResultDto(
                mediaAssetId: $asset->id,
                previewUrl: $previewUrl,
                promptUsed: $response->revisedPrompt ?: $compiled->prompt,
                aspectRatio: $compiled->aspectRatio,
                aiRunId: $aiRunId,
            ),
            'layers'   => $compiled->layers,
            'model'    => $response->remoteModelId,
            'provider' => $response->providerKey,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc ảnh tham chiếu từ MediaUsageService thành attachment AI
     * =====================================================================
     *
     * INPUT: int $mediaAssetId.
     * OUTPUT: array<int, array<string, string>> — rỗng nếu không đọc được file.
     * SIDE EFFECT: Đọc stream file vật lý (mở & đóng stream an toàn).
     * =====================================================================
     */
    protected function loadReferenceAttachments(int $mediaAssetId): array
    {
        try {
            $maxBytes = (int) config('visualstyle.analysis.max_reference_bytes', 8 * 1024 * 1024);
            $stream = $this->media->openReadStream($mediaAssetId);
            $binary = '';

            try {
                $binary = (string) stream_get_contents($stream);
            } finally {
                fclose($stream);
            }

            if ($binary === '' || strlen($binary) > $maxBytes) {
                return [];
            }

            $asset = MediaAsset::query()->find($mediaAssetId);
            $mediaFile = $asset?->mediaFile();
            $mime = ($mediaFile && ! empty($mediaFile->mime_type)) ? $mediaFile->mime_type : 'image/png';
            $item = [
                'mime' => $mime,
                'data' => base64_encode($binary),
            ];

            if ($asset !== null) {
                $url = MediaItemDto::fromModel($asset)->url;
                if (is_string($url) && $url !== '') {
                    $item['url'] = $url;
                }
            }

            return [$item];
        } catch (\Throwable) {
            return [];
        }
    }
}
