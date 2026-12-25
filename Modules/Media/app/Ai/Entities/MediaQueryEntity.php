<?php

namespace Modules\Media\Ai\Entities;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu đọc `media` cho Universal
 * Data Query Tool (`studio.query_data`).
 * =====================================================================
 *
 * Tự động giới hạn phạm vi `channel_group_id` từ ngữ cảnh chạy (nếu có +
 * tài nguyên dùng chung `null`) và che URL trực tiếp đối với asset `private`
 * thông qua `MediaItemDto::fromModel()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - entity() / module() / label() / description() / requiredPermission(): metadata & quyền `media.view`.
 * - allowedFields() / defaultFields() / allowedFilters() / allowedIncludes() / allowedSorts(): khai báo schema đọc.
 * - executeQuery(QueryEntityRequestDto): lọc `MediaAsset` theo `channel_group_id`, kind, folder, visibility, từ khóa.
 * - applySort(Builder, ?string): sắp xếp truy vấn Media (mặc định `id DESC`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `QueryEntityRequestDto` kèm `channelGroupId` ngữ cảnh.
 * - OUTPUT: Danh sách tài nguyên Media sạch qua `MediaItemDto`.
 * =====================================================================
 */
class MediaQueryEntity implements QueryableEntityContract
{
    public const ENTITY_KEY = 'media';

    /** CHỨC NĂNG: Trả khóa entity 'media'. INPUT: không. OUTPUT: string. */
    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    /** CHỨC NĂNG: Trả slug module sở hữu 'media'. INPUT: không. OUTPUT: string. */
    public function module(): string
    {
        return 'media';
    }

    /** CHỨC NĂNG: Trả nhãn hiển thị tiếng Việt. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Thư viện Media';
    }

    /** CHỨC NĂNG: Trả mô tả ngắn phạm vi tra cứu thư viện Media. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Tra cứu ảnh, video, âm thanh hoặc tài liệu trong thư viện Media theo từ khóa, loại file (kind), thư mục và mức hiển thị.';
    }

    /** CHỨC NĂNG: Trả quyền Spatie bắt buộc (`media.view`). INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'media.view';
    }

    /**
     * CHỨC NĂNG: Khai báo các trường tài nguyên Media được phép đọc.
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFields(): array
    {
        return [
            'id'               => 'ID tài nguyên Media',
            'kind'             => 'Loại media (image, video, audio, document, archive)',
            'visibility'       => 'Mức hiển thị (public hoặc private)',
            'folder'           => 'Thư mục lưu trữ',
            'title'            => 'Tiêu đề tài nguyên',
            'alt_text'         => 'Văn bản thay thế (alt)',
            'description'      => 'Mô tả tài nguyên',
            'tags'             => 'Danh sách thẻ từ khóa',
            'url'              => 'URL truy cập trực tiếp (tự động ẩn nếu private)',
            'width'            => 'Chiều rộng ảnh/video (px)',
            'height'           => 'Chiều cao ảnh/video (px)',
            'duration_ms'      => 'Thời lượng (ms)',
            'mime'             => 'MIME type',
            'channel_group_id' => 'ID nhóm kênh sở hữu (null = dùng chung)',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo bộ trường mặc định khi AI không chỉ định `fields`.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function defaultFields(): array
    {
        return [
            'id',
            'kind',
            'visibility',
            'folder',
            'title',
            'description',
            'url',
            'tags',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo các khóa lọc hợp lệ (`kind`, `folder`, `visibility`).
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFilters(): array
    {
        return [
            'kind'       => 'Lọc theo loại: image, video, audio, document, archive',
            'folder'     => 'Lọc theo thư mục (hỗ trợ tiền tố thư mục con)',
            'visibility' => 'Lọc mức hiển thị: public hoặc private',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo các quan hệ `includes` hỗ trợ (hiện rỗng).
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedIncludes(): array
    {
        return [];
    }

    /**
     * CHỨC NĂNG: Khai báo danh sách cột được phép sắp xếp.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function allowedSorts(): array
    {
        return ['id', 'title', 'created_at'];
    }

    /**
     * CHỨC NĂNG: Truy vấn `MediaAsset` có giới hạn `channel_group_id` và xuất qua `MediaItemDto`.
     * INPUT: QueryEntityRequestDto $request. OUTPUT: list<array<string, mixed>>.
     *
     * @return list<array<string, mixed>>
     */
    public function executeQuery(QueryEntityRequestDto $request): array
    {
        $channelGroupId = $request->context?->channelGroupId();

        $query = MediaAsset::query()
            ->with(['media' => static fn ($mq) => $mq->where('collection_name', MediaAsset::COLLECTION_LIBRARY)])
            ->when($channelGroupId !== null, static function (Builder $q) use ($channelGroupId): void {
                $q->where(static function (Builder $sub) use ($channelGroupId): void {
                    $sub->where('channel_group_id', $channelGroupId)
                        ->orWhereNull('channel_group_id');
                });
            });

        if ($request->id !== null && $request->id !== '') {
            $query->whereKey((int) $request->id);
        } elseif ($request->code !== null && trim($request->code) !== '') {
            $query->where('title', trim($request->code));
        } else {
            $kind = trim((string) $request->filter('kind', ''));
            if ($kind !== '' && in_array($kind, MediaAsset::KINDS, true)) {
                $query->where('kind', $kind);
            }

            $visibility = trim((string) $request->filter('visibility', ''));
            if ($visibility !== '' && in_array($visibility, MediaAsset::VISIBILITIES, true)) {
                $query->where('visibility', $visibility);
            }

            $folder = trim((string) $request->filter('folder', ''), " \t\n\r\0\x0B/");
            if ($folder !== '') {
                $escapedFolder = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $folder);
                $query->where(static function (Builder $sub) use ($folder, $escapedFolder): void {
                    $sub->where('folder', $folder)
                        ->orWhereRaw("folder LIKE ? ESCAPE '!'", [$escapedFolder . '/%']);
                });
            }

            if ($request->keyword !== null && trim($request->keyword) !== '') {
                $keyword = trim($request->keyword);
                $escapedKeyword = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keyword);
                $escapedLower = mb_strtolower($escapedKeyword, 'UTF-8');
                $query->where(static function (Builder $sub) use ($escapedKeyword, $escapedLower): void {
                    $sub->whereRaw("title LIKE ? ESCAPE '!'", ["%{$escapedKeyword}%"])
                        ->orWhereRaw("alt_text LIKE ? ESCAPE '!'", ["%{$escapedKeyword}%"])
                        ->orWhereRaw("description LIKE ? ESCAPE '!'", ["%{$escapedKeyword}%"])
                        ->orWhereRaw("LOWER(CAST(tags AS CHAR)) LIKE ? ESCAPE '!'", ["%{$escapedLower}%"]);
                });
            }
        }

        $this->applySort($query, $request->sort);

        return $query
            ->limit(max(1, $request->limit))
            ->get()
            ->map(function (MediaAsset $asset) use ($request): array {
                $dto = MediaItemDto::fromModel($asset);
                $fields = array_flip($request->fields);

                $all = [
                    'id'               => $dto->id,
                    'kind'             => $dto->kind,
                    'visibility'       => $dto->visibility,
                    'folder'           => $dto->folder,
                    'title'            => $dto->title,
                    'alt_text'         => $dto->altText,
                    'description'      => $dto->description,
                    'tags'             => $dto->tags,
                    'url'              => $dto->url,
                    'width'            => $dto->width,
                    'height'           => $dto->height,
                    'duration_ms'      => $dto->durationMs,
                    'mime'             => $dto->mime,
                    'channel_group_id' => $dto->channelGroupId,
                ];

                $row = [];
                foreach ($all as $key => $val) {
                    if (isset($fields[$key])) {
                        $row[$key] = $val;
                    }
                }

                return $row;
            })
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Áp dụng thứ tự sắp xếp hợp lệ lên query builder Media (mặc định `id DESC`).
     * INPUT: Builder $query, ?string $sort. OUTPUT: void.
     */
    protected function applySort(Builder $query, ?string $sort): void
    {
        if ($sort === null || trim($sort) === '') {
            $query->latest('id');

            return;
        }

        $desc = str_starts_with($sort, '-');
        $col = ltrim($sort, '-');
        $query->orderBy($col, $desc ? 'desc' : 'asc');
    }
}
