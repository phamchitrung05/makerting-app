<?php

namespace Modules\Media\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiImageRequest;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Models\AiProvenance;
use Modules\CoreAi\Models\AiRun;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Services\AiImagePreviewStore;
use Modules\Media\Support\MediaMetadataHelper;
use Stringable;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `media.generate_image` cho AI Agent sinh ảnh trực tiếp.
 * =====================================================================
 *
 * Thuộc `Modules/Media` (Tầng 2), cài đặt `StudioToolContract` (Tầng 0)
 * để Agent ở Tầng 3/4 gọi tạo ảnh nhanh (không áp DNA `VisualStyle`) và
 * lưu thẳng vào thư viện `media_assets`:
 * 1. Kiểm tra tham số (`prompt`, `aspect_ratio`, `visibility`, `reference_media_id`).
 * 2. Đọc ảnh tham chiếu từ `MediaUsageServiceContract` nếu có `reference_media_id`
 *    (cô lập đúng `channelGroupId` của ngữ cảnh chạy).
 * 3. Gọi `CoreAiGatewayContract::generateImage()` (Tầng 1) để sinh ảnh + ghi `AiRun`.
 * 4. Lưu binary thẳng vào thư viện bằng `StoreGeneratedMediaAction::executeContent()`
 *    kèm `AiProvenance::record()`, trả `{ media_asset_id, url, width, height }`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key()                : trả `'media.generate_image'`.
 * - module()             : trả `'media'`.
 * - label()              : nhãn hiển thị trên AI Agent Studio UI.
 * - description()        : mô tả công dụng Tool cho Admin & LLM.
 * - requiredPermission() : yêu cầu quyền `'media.manage'`.
 * - toSdkTool()          : dựng Tool chuẩn `Laravel\Ai\Contracts\Tool`.
 * - executeGenerate()    : thực thi sinh ảnh + lưu vào `media_assets`.
 * =====================================================================
 */
class GenerateDirectAiImageTool implements StudioToolContract, HasToolMetadataContract
{
    private const MAX_REFERENCE_BYTES = 8 * 1024 * 1024;

    public function __construct(
        protected ?CoreAiGatewayContract $gateway = null,
        protected ?StoreGeneratedMediaAction $storeGeneratedMedia = null,
        protected ?MediaUsageServiceContract $mediaUsage = null,
        protected ?AiImagePreviewStore $previewStore = null,
    ) {}

    /** INPUT: không. OUTPUT: string mã Tool duy nhất. */
    public function key(): string
    {
        return 'media.generate_image';
    }

    /** INPUT: không. OUTPUT: string slug module sở hữu. */
    public function module(): string
    {
        return 'media';
    }

    /** INPUT: không. OUTPUT: string nhãn tiếng Việt hiển thị trên Studio UI. */
    public function label(): string
    {
        return 'Sinh ảnh AI trực tiếp';
    }

    /** INPUT: không. OUTPUT: string mô tả chức năng cho Admin & LLM. */
    public function description(): string
    {
        return 'Sinh mới 1 ảnh AI từ prompt và lưu thẳng vào thư viện Media (không dùng Visual Style DNA), hỗ trợ chọn tỉ lệ khung hình và ảnh tham chiếu có sẵn từ studio.query_data (entity="media").';
    }

    /** INPUT: không. OUTPUT: string quyền Spatie bắt buộc (`media.manage`). */
    public function requiredPermission(): ?string
    {
        return 'media.manage';
    }

    /** CHỨC NĂNG: Phân loại tool tích hợp ngoài (`integration`). INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_INTEGRATION;
    }

    /** CHỨC NĂNG: Mức tác động gọi dịch vụ ngoài (`external`). INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_EXTERNAL;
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
                protected GenerateDirectAiImageTool $owner,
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
                $aspectRatios = MediaMetadataHelper::aspectRatioValues();
                $defaultRatio = MediaMetadataHelper::defaultAspectRatio();

                return [
                    'prompt' => $schema->string()
                        ->required()
                        ->description('Mô tả chi tiết hình ảnh cần tạo (chủ thể, bố cục, phong cách, ánh sáng, màu sắc).'),
                    'negative_prompt' => $schema->string()
                        ->description('Các chi tiết cần tránh xuất hiện trong ảnh bằng tiếng Anh (tùy chọn, vd: lấy từ negative_prompt của Visual Style).'),
                    'visual_style_id' => $schema->integer()
                        ->min(1)
                        ->description('ID Visual Style được áp dụng (tùy chọn, dùng gắn metadata truy vết).'),
                    'shot_code' => $schema->string()
                        ->description('Mã góc chụp shot của Visual Style (tùy chọn, dùng gắn metadata truy vết).'),
                    'title' => $schema->string()
                        ->description('Tiêu đề ngắn gọn để lưu vào thư viện Media (mặc định rút gọn từ prompt).'),
                    'aspect_ratio' => $schema->string()
                        ->enum($aspectRatios)
                        ->description('Tỉ lệ khung hình: ' . implode(', ', $aspectRatios) . " (mặc định {$defaultRatio})."),
                    'folder' => $schema->string()
                        ->description('Thư mục lưu trong Media (vd: blog, social, products; mặc định ai-generated).'),
                    'visibility' => $schema->string()
                        ->enum(MediaAsset::VISIBILITIES)
                        ->description('Mức hiển thị: public (mặc định, trả URL trực tiếp) hoặc private.'),
                    'alt_text' => $schema->string()
                        ->description('Alt text mô tả ảnh phục vụ SEO và khả năng tiếp cận.'),
                    'description' => $schema->string()
                        ->description('Mô tả ngắn lưu kèm metadata ảnh.'),
                    'tags' => $schema->array()
                        ->items($schema->string())
                        ->description('Danh sách thẻ từ khóa gắn cho ảnh.'),
                    'reference_media_id' => $schema->integer()
                        ->min(1)
                        ->description('ID ảnh mẫu có sẵn trong Media (tìm qua studio.query_data với entity="media") để AI tham chiếu khi vẽ.'),
                    'provider_key' => $schema->string()
                        ->description('Mã provider tạo ảnh tùy chọn (vd: APIKEY-IMAGE, xpiki, openai; để trống để tự chọn).'),
                    'model_id' => $schema->string()
                        ->description('Mã model tạo ảnh tùy chọn (vd: gpt-image-2, flux-schnell-image; để trống để tự chọn).'),
                ];
            }
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Sinh ảnh qua CoreAi và lưu thẳng thành `MediaAsset`.
     * =====================================================================
     * INPUT: array<string, mixed> $args, AgentExecutionContextContract $context.
     * OUTPUT: string JSON `{ ok, media_asset_id, url, width, height, ... }`.
     * EXCEPTION: InvalidArgumentException | AiGatewayException khi tham số/provider lỗi.
     * =====================================================================
     */
    public function executeGenerate(array $args, AgentExecutionContextContract $context): string
    {
        $prompt = trim((string) ($args['prompt'] ?? ''));
        if ($prompt === '') {
            throw new InvalidArgumentException('Tham số prompt không được để trống khi gọi media.generate_image.');
        }

        $allowedRatios = MediaMetadataHelper::aspectRatioValues();
        $defaultRatio = MediaMetadataHelper::defaultAspectRatio();
        $aspectRatio = trim((string) ($args['aspect_ratio'] ?? $defaultRatio));
        if ($aspectRatio === '') {
            $aspectRatio = $defaultRatio;
        }
        if (! in_array($aspectRatio, $allowedRatios, true)) {
            throw new InvalidArgumentException('Tỉ lệ aspect_ratio không hợp lệ. Chỉ chấp nhận: ' . implode(', ', $allowedRatios));
        }

        $visibility = trim((string) ($args['visibility'] ?? MediaAsset::VISIBILITY_PUBLIC));
        if ($visibility === '') {
            $visibility = MediaAsset::VISIBILITY_PUBLIC;
        }
        if (! in_array($visibility, MediaAsset::VISIBILITIES, true)) {
            throw new InvalidArgumentException('Visibility chỉ chấp nhận: ' . implode(', ', MediaAsset::VISIBILITIES));
        }

        $defaultFolder = trim((string) $context->variable('preferred_image_folder', 'ai-generated'), " \t\n\r\0\x0B/");
        if ($defaultFolder === '') {
            $defaultFolder = 'ai-generated';
        }

        $folder = trim((string) ($args['folder'] ?? $defaultFolder), " \t\n\r\0\x0B/");
        if ($folder === '') {
            $folder = $defaultFolder;
        }

        $negativePrompt = trim((string) ($args['negative_prompt'] ?? ''));
        $visualStyleId = isset($args['visual_style_id']) && is_numeric($args['visual_style_id']) && (int) $args['visual_style_id'] > 0
            ? (int) $args['visual_style_id']
            : null;
        $shotCode = trim((string) ($args['shot_code'] ?? ''));

        $providerKey = trim((string) ($args['provider_key'] ?? $context->variable('preferred_image_provider', '')));
        $modelId = trim((string) ($args['model_id'] ?? $context->variable('preferred_image_model', '')));

        $referenceMediaId = isset($args['reference_media_id']) && is_numeric($args['reference_media_id'])
            ? (int) $args['reference_media_id']
            : null;

        $referenceImages = $referenceMediaId !== null
            ? $this->loadReferenceImages($referenceMediaId, $context)
            : [];

        $gateway = $this->gateway();

        $response = $gateway->generateImage(new AiImageRequest(
            prompt: $prompt,
            negativePrompt: $negativePrompt !== '' ? $negativePrompt : null,
            aspectRatio: $aspectRatio,
            referenceImages: $referenceImages,
            options: [],
            providerKey: $providerKey !== '' ? $providerKey : null,
            modelId: $modelId !== '' ? $modelId : null,
            module: 'media',
            operation: 'agent_tool_generate_image',
        ));

        $firstImage = $response->images[0] ?? null;
        $binary = is_array($firstImage) ? (string) ($firstImage['data'] ?? '') : '';
        if ($binary === '') {
            throw AiGatewayException::providerError(
                'Model AI không trả về dữ liệu ảnh hợp lệ.',
                ['provider' => $response->providerKey, 'model' => $response->remoteModelId]
            );
        }

        $aiRunId = method_exists($gateway, 'lastRun')
            ? $gateway->lastRun()?->id
            : null;

        $title = $this->resolveTitle($args['title'] ?? null, $prompt);
        $altText = trim((string) ($args['alt_text'] ?? ''));
        if ($altText === '') {
            $altText = $title;
        }

        $mime = is_array($firstImage) && is_string($firstImage['mime'] ?? null) && $firstImage['mime'] !== ''
            ? $firstImage['mime']
            : 'image/png';
        $slug = Str::slug(Str::limit($title, 50, ''), '-');
        $fileName = ($slug !== '' ? $slug : 'ai-image') . '.' . $this->previewStore()->extensionForMime($mime);

        $tags = is_array($args['tags'] ?? null)
            ? array_values(array_filter($args['tags'], static fn ($t): bool => is_string($t) && trim($t) !== ''))
            : [];

        $meta = array_filter([
            'prompt' => $prompt,
            'negative_prompt' => $negativePrompt !== '' ? $negativePrompt : null,
            'revised_prompt' => $response->revisedPrompt,
            'aspect_ratio' => $aspectRatio,
            'provider' => $response->providerKey,
            'model' => $response->remoteModelId,
            'ai_run_id' => $aiRunId,
            'reference_media_id' => $referenceMediaId,
            'visual_style_id' => $visualStyleId,
            'shot_code' => $shotCode !== '' ? $shotCode : null,
        ], static fn ($value): bool => $value !== null && $value !== '');

        $asset = $this->storeGeneratedMedia()->executeContent($binary, new StoreGeneratedMediaDto(
            tmpPath: '',
            kind: MediaAsset::KIND_IMAGE,
            title: $title,
            folder: $folder,
            visibility: $visibility,
            channelGroupId: $context->channelGroupId(),
            createdBy: $context->userId(),
            source: 'agent_tool',
            meta: $meta,
            altText: $altText,
            fileName: $fileName,
            mime: $mime,
            checksumSha256: null,
            description: isset($args['description']) ? (string) $args['description'] : null,
            tags: $tags,
            dedupe: false,
        ));

        $this->recordProvenance($asset, $prompt, $aiRunId, $context->userId());

        $dto = MediaItemDto::fromModel($asset->fresh());

        return (string) json_encode([
            'ok' => true,
            'media_asset_id' => $dto->id,
            'title' => $dto->title,
            'alt_text' => $dto->altText,
            'folder' => $dto->folder,
            'visibility' => $dto->visibility,
            'url' => $dto->url,
            'conversions' => $dto->conversions,
            'width' => $dto->width,
            'height' => $dto->height,
            'mime' => $dto->mime,
            'aspect_ratio' => $aspectRatio,
            'final_prompt' => $response->revisedPrompt ?: $prompt,
            'provider' => $response->providerKey,
            'model' => $response->remoteModelId,
            'ai_run_id' => $aiRunId,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * CHỨC NĂNG: Đọc ảnh tham chiếu hợp lệ từ `media_assets` thành attachment cho AI.
     * INPUT: int $mediaAssetId, AgentExecutionContextContract $context.
     * OUTPUT: list<array<string, string>>.
     * EXCEPTION: InvalidArgumentException nếu không tồn tại, sai quyền nhóm kênh hoặc không phải ảnh.
     */
    protected function loadReferenceImages(int $mediaAssetId, AgentExecutionContextContract $context): array
    {
        $asset = MediaAsset::query()->find($mediaAssetId);
        if ($asset === null || ! $asset->isImage()) {
            throw new InvalidArgumentException("Ảnh tham chiếu #{$mediaAssetId} không tồn tại hoặc không phải định dạng ảnh.");
        }

        $channelGroupId = $context->channelGroupId();
        if ($channelGroupId !== null && $asset->channel_group_id !== null && $asset->channel_group_id !== $channelGroupId) {
            throw new InvalidArgumentException("Không có quyền sử dụng ảnh tham chiếu #{$mediaAssetId} thuộc nhóm kênh khác.");
        }

        $stream = $this->mediaUsage()->openReadStream($asset->id);

        try {
            $binary = (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        if ($binary === '' || strlen($binary) > self::MAX_REFERENCE_BYTES) {
            throw new InvalidArgumentException("Ảnh tham chiếu #{$mediaAssetId} rỗng hoặc vượt quá giới hạn 8MB.");
        }

        $mediaFile = $asset->mediaFile();
        $mime = ($mediaFile !== null && ! empty($mediaFile->mime_type)) ? $mediaFile->mime_type : 'image/png';

        $item = [
            'mime' => $mime,
            'data' => base64_encode($binary),
        ];

        $url = MediaItemDto::fromModel($asset)->url;
        if (is_string($url) && $url !== '') {
            $item['url'] = $url;
        }

        return [$item];
    }

    /**
     * CHỨC NĂNG: Ghi truy vết nguồn gốc AI vào `ai_provenances` (best-effort).
     * INPUT: MediaAsset, string $prompt, ?string $aiRunId, ?int $userId. OUTPUT: void.
     */
    protected function recordProvenance(
        MediaAsset $asset,
        string $prompt,
        ?string $aiRunId,
        ?int $userId,
    ): void {
        if (! $asset->checksum_sha256 || $aiRunId === null) {
            return;
        }

        try {
            $run = AiRun::query()->find($aiRunId);
            if ($run !== null) {
                AiProvenance::record(
                    target: $asset,
                    field: 'generated_image',
                    value: $prompt,
                    run: $run,
                    appliedBy: $userId,
                );
            }
        } catch (Throwable) {
            // Không để lỗi audit/provenance làm hỏng thao tác trả ảnh đã lưu.
        }
    }

    /**
     * CHỨC NĂNG: Chọn tiêu đề lưu vào `media_assets` (giới hạn 120 ký tự).
     * INPUT: mixed $rawTitle, string $prompt. OUTPUT: string.
     */
    protected function resolveTitle(mixed $rawTitle, string $prompt): string
    {
        foreach ([$rawTitle, $prompt] as $candidate) {
            if (is_string($candidate)) {
                $clean = preg_replace('/\s+/u', ' ', trim($candidate));
                if (is_string($clean) && $clean !== '') {
                    return Str::limit($clean, 120, '');
                }
            }
        }

        return 'Ảnh AI tạo';
    }

    protected function gateway(): CoreAiGatewayContract
    {
        return $this->gateway ?? app(CoreAiGatewayContract::class);
    }

    protected function storeGeneratedMedia(): StoreGeneratedMediaAction
    {
        return $this->storeGeneratedMedia ?? app(StoreGeneratedMediaAction::class);
    }

    protected function mediaUsage(): MediaUsageServiceContract
    {
        return $this->mediaUsage ?? app(MediaUsageServiceContract::class);
    }

    protected function previewStore(): AiImagePreviewStore
    {
        return $this->previewStore ?? app(AiImagePreviewStore::class);
    }
}
