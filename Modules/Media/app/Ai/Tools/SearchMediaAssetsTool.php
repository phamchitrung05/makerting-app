<?php

namespace Modules\Media\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `media.search` cho AI Agent tìm tài nguyên Media.
 * =====================================================================
 *
 * Thuộc `Modules/Media` (Tầng 2), cài đặt `StudioToolContract` (Tầng 0)
 * để không phụ thuộc ngược vào `Modules/AiAgentStudio` (Tầng 3).
 *
 * Cho phép AI Agent tự tra cứu kho `media_assets` hiện có theo từ khóa
 * (`title`, `alt_text`, `description`, `tags`), `kind`, `folder` và
 * `visibility`, tự động giới hạn phạm vi `channel_group_id` từ ngữ cảnh
 * chạy (nếu có + tài nguyên dùng chung `null`) và che `url` trực tiếp
 * đối với asset `private` qua `MediaItemDto::fromModel()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key()                : trả mã `'media.search'`.
 * - module()             : trả `'media'`.
 * - label()              : nhãn hiển thị tiếng Việt.
 * - description()        : mô tả công dụng cho Admin & LLM.
 * - requiredPermission() : yêu cầu quyền `'media.view'`.
 * - toSdkTool()          : dựng Tool chuẩn `Laravel\Ai\Contracts\Tool`.
 * - executeSearch()      : truy vấn Eloquent và chuẩn hóa JSON trả về LLM.
 * =====================================================================
 */
class SearchMediaAssetsTool implements StudioToolContract
{
    private const DEFAULT_LIMIT = 10;

    private const MAX_LIMIT = 20;

    /** INPUT: không. OUTPUT: string mã Tool duy nhất. */
    public function key(): string
    {
        return 'media.search';
    }

    /** INPUT: không. OUTPUT: string slug module sở hữu. */
    public function module(): string
    {
        return 'media';
    }

    /** INPUT: không. OUTPUT: string nhãn hiển thị trên AI Agent Studio UI. */
    public function label(): string
    {
        return 'Tìm tài nguyên Media';
    }

    /** INPUT: không. OUTPUT: string mô tả chức năng cho Admin & LLM. */
    public function description(): string
    {
        return 'Tìm ảnh, video, âm thanh hoặc tài liệu có sẵn trong thư viện Media theo từ khóa, loại file (kind), thư mục (folder) và mức hiển thị (visibility).';
    }

    /** INPUT: không. OUTPUT: string quyền Spatie bắt buộc (`media.view`). */
    public function requiredPermission(): ?string
    {
        return 'media.view';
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
                protected SearchMediaAssetsTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->executeSearch($request->all(), $this->context);
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'keyword' => $schema->string()
                        ->description('Từ khóa tìm trong tiêu đề, alt text, mô tả hoặc tags (để trống nếu muốn lấy mới nhất).'),
                    'kind' => $schema->string()
                        ->enum(MediaAsset::KINDS)
                        ->description('Loại tài nguyên: image, video, audio, document hoặc archive.'),
                    'folder' => $schema->string()
                        ->description('Thư mục chứa media (vd: root, blog, products).'),
                    'visibility' => $schema->string()
                        ->enum(MediaAsset::VISIBILITIES)
                        ->description('Mức hiển thị: public (có URL trực tiếp) hoặc private.'),
                    'limit' => $schema->integer()
                        ->min(1)
                        ->max(20)
                        ->description('Số lượng kết quả tối đa cần trả về (mặc định 10, tối đa 20).'),
                ];
            }
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực thi truy vấn `media_assets` và trả JSON cho LLM.
     * =====================================================================
     * INPUT: array<string, mixed> $args, AgentExecutionContextContract $context.
     * OUTPUT: string JSON `{ ok, count, items }`.
     * SIDE EFFECT: đọc DB `media_assets` + `media` (read-only).
     * =====================================================================
     */
    public function executeSearch(array $args, AgentExecutionContextContract $context): string
    {
        $keyword = trim((string) ($args['keyword'] ?? ''));
        $kind = isset($args['kind']) ? trim((string) $args['kind']) : '';
        $folder = isset($args['folder']) ? trim((string) $args['folder'], " \t\n\r\0\x0B/") : '';
        $visibility = isset($args['visibility']) ? trim((string) $args['visibility']) : '';
        $limit = max(1, min(self::MAX_LIMIT, (int) ($args['limit'] ?? self::DEFAULT_LIMIT)));

        if ($kind !== '' && ! in_array($kind, MediaAsset::KINDS, true)) {
            return (string) json_encode([
                'ok' => false,
                'error' => 'invalid_kind',
                'message' => 'Loại media không hợp lệ. Chỉ chấp nhận: ' . implode(', ', MediaAsset::KINDS),
            ], JSON_UNESCAPED_UNICODE);
        }

        if ($visibility !== '' && ! in_array($visibility, MediaAsset::VISIBILITIES, true)) {
            return (string) json_encode([
                'ok' => false,
                'error' => 'invalid_visibility',
                'message' => 'Visibility chỉ chấp nhận: ' . implode(', ', MediaAsset::VISIBILITIES),
            ], JSON_UNESCAPED_UNICODE);
        }

        $channelGroupId = $context->channelGroupId();

        $assets = MediaAsset::query()
            ->with(['media' => fn ($mq) => $mq->where('collection_name', MediaAsset::COLLECTION_LIBRARY)])
            ->when($channelGroupId !== null, function (Builder $q) use ($channelGroupId): void {
                // Chỉ lấy tài nguyên thuộc nhóm kênh hiện tại hoặc tài nguyên dùng chung (null).
                $q->where(function (Builder $sub) use ($channelGroupId): void {
                    $sub->where('channel_group_id', $channelGroupId)
                        ->orWhereNull('channel_group_id');
                });
            })
            ->when($kind !== '', fn (Builder $q) => $q->where('kind', $kind))
            ->when($visibility !== '', fn (Builder $q) => $q->where('visibility', $visibility))
            ->when($folder !== '', function (Builder $q) use ($folder): void {
                $q->where(function (Builder $sub) use ($folder): void {
                    $sub->where('folder', $folder)
                        ->orWhere('folder', 'like', $folder . '/%');
                });
            })
            ->when($keyword !== '', function (Builder $q) use ($keyword): void {
                $lower = mb_strtolower($keyword, 'UTF-8');
                $q->where(function (Builder $sub) use ($keyword, $lower): void {
                    $sub->where('title', 'like', "%{$keyword}%")
                        ->orWhere('alt_text', 'like', "%{$keyword}%")
                        ->orWhere('description', 'like', "%{$keyword}%")
                        ->orWhereRaw('LOWER(CAST(tags AS CHAR)) LIKE ?', ["%{$lower}%"]);
                });
            })
            ->latest('id')
            ->limit($limit)
            ->get();

        $items = $assets->map(function (MediaAsset $asset): array {
            $dto = MediaItemDto::fromModel($asset);

            return [
                'media_asset_id' => $dto->id,
                'kind' => $dto->kind,
                'visibility' => $dto->visibility,
                'folder' => $dto->folder,
                'title' => $dto->title,
                'alt_text' => $dto->altText,
                'description' => $dto->description,
                'tags' => $dto->tags,
                'url' => $dto->url,
                'width' => $dto->width,
                'height' => $dto->height,
                'duration_ms' => $dto->durationMs,
                'mime' => $dto->mime,
                'channel_group_id' => $dto->channelGroupId,
            ];
        })->values()->all();

        return (string) json_encode([
            'ok' => true,
            'count' => count($items),
            'items' => $items,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
