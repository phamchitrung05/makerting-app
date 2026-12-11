<?php

namespace Modules\Media\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Media\Http\Requests\MediaAssetIndexRequest;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Models\MediaFolder;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service truy vấn, lọc, thống kê và nạp quan hệ MediaAsset.
 * =====================================================================
 * Tách logic truy vấn danh sách, dropdown options, cây thư mục, thống kê
 * dung lượng và chuyển thư mục hàng loạt ra khỏi MediaAssetController.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - paginate()          : Truy vấn danh sách phân trang + bộ lọc nhanh + tìm kiếm + sắp xếp.
 * - options()           : Lấy danh sách option gọn nhẹ cho dropdown (ẩn URL trực tiếp với private).
 * - folderTreeCounts()  : Tổng hợp cây thư mục kèm số lượng asset cộng dồn theo prefix cha.
 * - libraryStats()      : Thống kê tổng số tệp & dung lượng (active + thùng rác).
 * - bulkMoveFolder()    : Cập nhật thư mục hàng loạt cho danh sách ID asset.
 * - loadAssetDetails()  : Eager load đồng nhất quan hệ cho MediaAssetResource (tránh N+1).
 * - applyFolderFilter() : Lọc query theo chính xác folder hoặc toàn bộ thư mục con dưới prefix.
 * =====================================================================
 */
class MediaAssetQueryService
{
    /**
     * Danh sách cột được phép sắp xếp (whitelist chống SQL injection).
     *
     * @var string[]
     */
    private const SORTABLE_COLUMNS = [
        'id',
        'title',
        'kind',
        'visibility',
        'folder',
        'created_at',
        'updated_at',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Truy vấn danh sách MediaAsset phân trang theo bộ lọc & sắp xếp.
     * =====================================================================
     * INPUT: MediaAssetIndexRequest (trashed, kind, visibility, folder,
     *        channel_group_id, quick, search, itemsPerPage/per_page, sortBy, orderBy).
     * OUTPUT: LengthAwarePaginator<MediaAsset>.
     * SIDE EFFECT: Chỉ đọc DB (SELECT media_assets + eager load creator/channelGroup/media + count usages).
     * =====================================================================
     */
    public function paginate(MediaAssetIndexRequest $request): LengthAwarePaginator
    {
        $perPage = (int) $request->integer('itemsPerPage', $request->integer('per_page', 24));
        $perPage = max(1, min(200, $perPage));

        $query = MediaAsset::query()
            ->with([
                'creator',
                'channelGroup',
                'media' => fn ($mq) => $mq->where('collection_name', MediaAsset::COLLECTION_LIBRARY),
            ])
            ->withCount('usages')
            /* Nhóm Thùng rác: chỉ asset đã soft-delete — phải khai báo trước
             * các filter khác để global scope SoftDeletes không lọc trước. */
            ->when(
                filter_var($request->query('trashed'), FILTER_VALIDATE_BOOLEAN),
                fn (Builder $q) => $q->onlyTrashed()
            )
            ->when($request->filled('kind'), fn (Builder $q) => $q->where('kind', $request->query('kind')))
            ->when($request->filled('visibility'), fn (Builder $q) => $q->where('visibility', $request->query('visibility')))
            ->when($request->filled('folder'), fn (Builder $q) => $this->applyFolderFilter($q, (string) $request->query('folder')))
            ->when($request->filled('channel_group_id'), fn (Builder $q) => $q->where('channel_group_id', $request->query('channel_group_id')))
            /* Bộ lọc nhanh cột trái:
             * - recent : 30 ngày gần nhất.
             * - shared : đang được gán vào model nào đó (usages > 0).
             * - ai     : có metadata ai_generation trong file media. */
            ->when($request->query('quick') === 'recent', fn (Builder $q) => $q->where('created_at', '>=', now()->subDays(30)))
            ->when($request->query('quick') === 'shared', fn (Builder $q) => $q->has('usages'))
            ->when(
                $request->query('quick') === 'ai',
                fn (Builder $q) => $q->whereHas(
                    'media',
                    fn ($mq) => $mq
                        ->where('collection_name', MediaAsset::COLLECTION_LIBRARY)
                        ->whereNotNull('custom_properties->ai_generation')
                )
            )
            ->when($request->filled('search'), fn (Builder $q) => $q->where(function (Builder $qq) use ($request): void {
                $s = (string) $request->query('search');
                $qq->where('title', 'like', "%{$s}%")
                    ->orWhere('alt_text', 'like', "%{$s}%")
                    ->orWhere('description', 'like', "%{$s}%")
                    ->orWhereRaw('LOWER(CAST(tags AS CHAR)) LIKE ?', ['%' . mb_strtolower($s, 'UTF-8') . '%']);
            }));

        $sortBy = in_array($request->query('sortBy'), self::SORTABLE_COLUMNS, true)
            ? (string) $request->query('sortBy')
            : 'id';
        $order = $request->query('orderBy') === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortBy, $order);

        return $query->paginate($perPage)->appends($request->query());
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách dropdown nhẹ tối đa 100 asset.
     * =====================================================================
     * INPUT: Request (kind, folder, channel_group_id, search).
     * OUTPUT: Collection<int, array<string, mixed>> mảng {id, title, kind, folder, url, thumb}.
     * SIDE EFFECT: Chỉ đọc DB. Asset private không trả URL trực tiếp (FE dùng /stream).
     * =====================================================================
     */
    public function options(Request $request): Collection
    {
        $query = MediaAsset::query()
            ->with(['media' => fn ($mq) => $mq->where('collection_name', MediaAsset::COLLECTION_LIBRARY)])
            ->when($request->filled('kind'), fn (Builder $q) => $q->where('kind', $request->query('kind')))
            ->when($request->filled('folder'), fn (Builder $q) => $this->applyFolderFilter($q, (string) $request->query('folder')))
            ->when($request->filled('channel_group_id'), fn (Builder $q) => $q->where('channel_group_id', $request->query('channel_group_id')))
            ->when($request->filled('search'), fn (Builder $q) => $q->where('title', 'like', '%' . $request->query('search') . '%'))
            ->orderByDesc('id')
            ->limit(100);

        return $query->get()->map(function (MediaAsset $asset): array {
            // Private: không lộ URL trực tiếp — frontend dùng /assets/{id}/stream.
            $media = $asset->visibility === MediaAsset::VISIBILITY_PUBLIC ? $asset->mediaFile() : null;
            $fullUrl = $media?->getFullUrl();

            return [
                'id' => $asset->id,
                'title' => $asset->title,
                'kind' => $asset->kind,
                'folder' => $asset->folder,
                'url' => $fullUrl,
                'thumb' => $media
                    ? ($asset->isImage() ? ($media->getUrl('thumb') ?: $fullUrl) : $fullUrl)
                    : null,
            ];
        })->values();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tổng hợp cây thư mục hiện có và số lượng asset cộng dồn theo prefix cha.
     * =====================================================================
     * INPUT: không.
     * OUTPUT: array<int, array{name: string, count: int}> đã sắp xếp theo tên đường dẫn.
     * SIDE EFFECT: Chỉ đọc DB (GROUP BY folder).
     * =====================================================================
     */
    public function folderTreeCounts(): array
    {
        /* Mỗi folder kèm số asset (tự bổ sung prefix cha còn thiếu + cộng dồn
         * count từ thư mục con để cây thư mục FE không bị rơi nút con thành gốc). */
        $rows = MediaAsset::query()
            ->select('folder')
            ->selectRaw('COUNT(*) as count')
            ->groupBy('folder')
            ->get();

        $countsByPath = [];

        foreach ($rows as $row) {
            $rawPath = trim((string) $row->folder);
            if ($rawPath === '') {
                continue;
            }

            $segments = array_values(array_filter(
                explode('/', $rawPath),
                static fn (string $segment): bool => $segment !== '',
            ));

            if ($segments === []) {
                continue;
            }

            $rowCount = (int) $row->count;
            $prefix = '';
            foreach ($segments as $segment) {
                $prefix = $prefix === '' ? $segment : "{$prefix}/{$segment}";
                $countsByPath[$prefix] = ($countsByPath[$prefix] ?? 0) + $rowCount;
            }
        }

        // Gộp thêm các thư mục thật trong bảng `media_folders` (kể cả thư mục rỗng count = 0) + metadata Google Drive.
        $folderMetaByPath = [];
        if (Schema::hasTable('media_folders')) {
            $savedFolders = MediaFolder::query()->orderBy('path')->get();
            foreach ($savedFolders as $saved) {
                $savedPath = trim((string) $saved->path, '/ ');
                if ($savedPath === '' || $savedPath === 'root') {
                    continue;
                }

                $folderMetaByPath[$savedPath] = $saved;

                $segments = array_values(array_filter(
                    explode('/', $savedPath),
                    static fn (string $segment): bool => $segment !== '',
                ));
                $prefix = '';
                foreach ($segments as $segment) {
                    $prefix = $prefix === '' ? $segment : "{$prefix}/{$segment}";
                    if (! array_key_exists($prefix, $countsByPath)) {
                        $countsByPath[$prefix] = 0;
                    }
                }
            }
        }

        ksort($countsByPath, SORT_STRING);

        $folders = [];
        foreach ($countsByPath as $name => $count) {
            /** @var MediaFolder|null $meta */
            $meta = $folderMetaByPath[$name] ?? null;
            $folders[] = [
                'id'                       => $meta?->id,
                'name'                     => $name,
                'count'                    => $count,
                'google_drive_folder_id'   => $meta?->google_drive_folder_id,
                'google_drive_folder_name' => $meta?->google_drive_folder_name,
                'is_custom_drive_folder'   => (bool) ($meta?->is_custom_drive_folder ?? false),
            ];
        }

        return $folders;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thống kê tổng số tệp & dung lượng toàn thư viện (cả active và thùng rác).
     * =====================================================================
     * INPUT: không.
     * OUTPUT: array{total_files: int, total_size_bytes: int, trashed_files: int, trashed_size_bytes: int}.
     * SIDE EFFECT: Chỉ đọc DB (LEFT JOIN media_assets với bảng media Spatie).
     * =====================================================================
     */
    public function libraryStats(): array
    {
        $morphClass = (new MediaAsset)->getMorphClass();

        $activeRow = DB::table('media_assets')
            ->leftJoin('media', function ($join) use ($morphClass): void {
                $join->on('media.model_id', '=', 'media_assets.id')
                    ->where('media.model_type', '=', $morphClass)
                    ->where('media.collection_name', '=', MediaAsset::COLLECTION_LIBRARY);
            })
            ->whereNull('media_assets.deleted_at')
            ->selectRaw('COUNT(DISTINCT media_assets.id) as total_files, COALESCE(SUM(media.size), 0) as total_size_bytes')
            ->first();

        $trashedRow = DB::table('media_assets')
            ->leftJoin('media', function ($join) use ($morphClass): void {
                $join->on('media.model_id', '=', 'media_assets.id')
                    ->where('media.model_type', '=', $morphClass)
                    ->where('media.collection_name', '=', MediaAsset::COLLECTION_LIBRARY);
            })
            ->whereNotNull('media_assets.deleted_at')
            ->selectRaw('COUNT(DISTINCT media_assets.id) as trashed_files, COALESCE(SUM(media.size), 0) as trashed_size_bytes')
            ->first();

        return [
            'total_files' => (int) ($activeRow->total_files ?? 0),
            'total_size_bytes' => (int) ($activeRow->total_size_bytes ?? 0),
            'trashed_files' => (int) ($trashedRow->trashed_files ?? 0),
            'trashed_size_bytes' => (int) ($trashedRow->trashed_size_bytes ?? 0),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Di chuyển hàng loạt asset sang một thư mục mới.
     * =====================================================================
     * INPUT: int[] $ids, string $folder (đã chuẩn hóa).
     * OUTPUT: int số bản ghi đã được cập nhật.
     * SIDE EFFECT: UPDATE cột folder trên bảng media_assets.
     * =====================================================================
     */
    public function bulkMoveFolder(array $ids, string $folder): int
    {
        return (int) MediaAsset::query()
            ->whereIn('id', $ids)
            ->update(['folder' => $folder]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Eager load đồng nhất các quan hệ cho MediaAssetResource (tránh N+1).
     * =====================================================================
     * INPUT: MediaAsset|EloquentCollection $target, bool $withUsages (true khi xem chi tiết).
     * OUTPUT: MediaAsset|EloquentCollection đã nạp đủ creator, channelGroup, media, usages_count.
     * SIDE EFFECT: Thực thi các truy vấn eager load của Eloquent.
     *
     * @template TModel of MediaAsset|EloquentCollection
     *
     * @param  TModel  $target
     * @return TModel
     * =====================================================================
     */
    public function loadAssetDetails(MediaAsset|EloquentCollection $target, bool $withUsages = false): MediaAsset|EloquentCollection
    {
        $relations = [
            'creator',
            'channelGroup',
            'media' => fn ($mq) => $mq->where('collection_name', MediaAsset::COLLECTION_LIBRARY),
        ];

        if ($withUsages) {
            $relations['usages.mediaAsset.media'] = fn ($mq) => $mq->where('collection_name', MediaAsset::COLLECTION_LIBRARY);
        }

        return $target->load($relations)->loadCount('usages');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc query theo chính xác tên folder hoặc toàn bộ thư mục con dưới prefix đó.
     * =====================================================================
     * INPUT: Builder $query, string $folder.
     * OUTPUT: void.
     * =====================================================================
     */
    private function applyFolderFilter(Builder $query, string $folder): void
    {
        $normalized = trim($folder, '/ ');
        if ($normalized === '') {
            return;
        }

        $escaped = addcslashes($normalized, '\\%_');
        $query->where(function (Builder $fq) use ($normalized, $escaped): void {
            $fq->where('folder', $normalized)
                ->orWhere('folder', 'like', $escaped . '/%');
        });
    }
}
