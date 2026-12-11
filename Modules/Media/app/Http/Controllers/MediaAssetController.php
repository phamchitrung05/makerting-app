<?php

namespace Modules\Media\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Media\Actions\UploadMediaAssetAction;
use Modules\Media\Http\Requests\MediaAssetBulkMoveRequest;
use Modules\Media\Http\Requests\MediaAssetIndexRequest;
use Modules\Media\Http\Requests\MediaAssetStoreRequest;
use Modules\Media\Http\Requests\MediaAssetUpdateRequest;
use Modules\Media\Http\Resources\MediaAssetResource;
use Modules\Media\Jobs\SyncMediaAssetToGoogleDriveJob;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Services\GoogleDriveStorageService;
use Modules\Media\Services\MediaAssetQueryService;
use Modules\Media\Services\MediaStreamResponder;
use Modules\Media\Support\MediaMetadataHelper;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileIsTooBig;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller API điều phối CRUD và stream cho MediaAsset.
 * =====================================================================
 * Phạm vi: CRUD assets (/assets, /options, /folders, /stats, /bulk-folder,
 * /restore, /force) và stream/share (/stream, /share-link, /share-stream,
 * /media/drive). Truy vấn ủy quyền cho MediaAssetQueryService, stream ủy quyền
 * cho MediaStreamResponder, slots/usages tách sang MediaUsageController.
 * Quyền: media.view cho đọc, media.manage cho ghi.
 * =====================================================================
 */
class MediaAssetController extends Controller
{
    private const SHARE_LINK_TTL_MINUTES = 60;

    public function __construct(
        private readonly UploadMediaAssetAction $upload,
        private readonly MediaAssetQueryService $queries,
        private readonly MediaStreamResponder $streamer,
        private readonly GoogleDriveStorageService $googleDrive,
    ) {}

    /**
     * CHỨC NĂNG: Trả danh sách MediaAsset phân trang cho bảng/lưới thư viện.
     * INPUT: MediaAssetIndexRequest. OUTPUT: BaseResponse::dataTable.
     */
    public function index(MediaAssetIndexRequest $request)
    {
        $paginator = $this->queries->paginate($request);

        return BaseResponse::dataTable(
            $paginator->setCollection(
                MediaAssetResource::collection($paginator->getCollection())->collection
            )
        );
    }

    /**
     * CHỨC NĂNG: Trả danh sách option nhẹ cho dropdown chọn media.
     * INPUT: Request. OUTPUT: BaseResponse::success.
     */
    public function options(Request $request)
    {
        return BaseResponse::success($this->queries->options($request));
    }

    /**
     * CHỨC NĂNG: Trả cây thư mục kèm số lượng asset cộng dồn theo prefix cha.
     * INPUT: không. OUTPUT: BaseResponse::success.
     */
    public function folders()
    {
        return BaseResponse::success($this->queries->folderTreeCounts());
    }

    /**
     * CHỨC NĂNG: Trả thống kê tổng số tệp & dung lượng toàn thư viện (kể cả thùng rác).
     * INPUT: không. OUTPUT: BaseResponse::success.
     */
    public function stats()
    {
        return BaseResponse::success($this->queries->libraryStats());
    }

    /**
     * CHỨC NĂNG: Chuyển hàng loạt asset sang một thư mục mới.
     * INPUT: MediaAssetBulkMoveRequest. OUTPUT: BaseResponse::success {updated, folder}.
     * SIDE EFFECT: UPDATE folder hàng loạt qua MediaAssetQueryService.
     */
    public function bulkMoveFolder(MediaAssetBulkMoveRequest $request)
    {
        $folder = $request->normalizedFolder();
        $ids = $request->assetIds();
        $updated = $this->queries->bulkMoveFolder($ids, $folder);

        if ($updated > 0 && $this->googleDrive->shouldAutoSyncMedia()) {
            foreach ($ids as $assetId) {
                SyncMediaAssetToGoogleDriveJob::dispatch((int) $assetId)->afterCommit();
            }
        }

        return BaseResponse::success(
            ['updated' => $updated, 'folder' => $folder],
            "Đã chuyển {$updated} tệp sang thư mục \"{$folder}\"",
        );
    }

    /**
     * CHỨC NĂNG: Trả chi tiết một MediaAsset kèm danh sách usages (hỗ trợ ?trashed=1).
     * INPUT: MediaAsset, Request. OUTPUT: BaseResponse::success MediaAssetResource.
     */
    public function show(MediaAsset $asset, Request $request)
    {
        $this->abortIfTrashedWithoutAccess($asset, $request);

        $this->queries->loadAssetDetails($asset, withUsages: true);

        return BaseResponse::success(new MediaAssetResource($asset));
    }

    /**
     * CHỨC NĂNG: Upload đơn hoặc nhiều file vào thư viện qua UploadMediaAssetAction.
     * INPUT: MediaAssetStoreRequest. OUTPUT: BaseResponse::success (201/200) hoặc 422.
     * SIDE EFFECT: Ghi file vật lý + tạo bản ghi media_assets & media Spatie.
     */
    public function store(MediaAssetStoreRequest $request)
    {
        $options = [
            'folder' => MediaMetadataHelper::normalizeFolder($request->input('folder', 'root')),
            'visibility' => $request->input('visibility', MediaAsset::VISIBILITY_PUBLIC),
            'channel_group_id' => $request->input('channel_group_id'),
            'title' => $request->input('title'),
            'alt_text' => $request->input('alt_text'),
            'description' => $request->input('description'),
            'tags' => $request->input('tags'),
            'allowed_kinds' => $request->input('allowed_kinds'),
            'dedupe' => $request->boolean('dedupe', true),
            'created_by' => $request->user()?->id,
        ];

        // Multi-upload khi có 'files[]'.
        if ($request->hasFile('files')) {
            try {
                $assets = $this->upload->executeMany($request->file('files'), $options);
            } catch (InvalidArgumentException | FileIsTooBig $e) {
                return BaseResponse::error($e->getMessage(), 422);
            }

            $assetCollection = $this->queries->loadAssetDetails(new EloquentCollection($assets));

            return BaseResponse::success(
                MediaAssetResource::collection($assetCollection),
                'Tải lên ' . count($assets) . ' file thành công',
            );
        }

        try {
            $asset = $this->upload->execute($request->file('file'), $options);
        } catch (InvalidArgumentException | FileIsTooBig $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        $statusCode = $asset->wasRecentlyCreated ? 201 : 200;
        $message = $asset->wasRecentlyCreated
            ? 'Tải lên thành công'
            : 'File đã tồn tại (trả về bản ghi cũ theo checksum)';

        $this->queries->loadAssetDetails($asset);

        return BaseResponse::success(
            new MediaAssetResource($asset),
            $message,
        )->setStatusCode($statusCode);
    }

    /**
     * CHỨC NĂNG: Cập nhật metadata và di chuyển disk khi đổi visibility (public <-> private).
     * INPUT: MediaAsset, MediaAssetUpdateRequest. OUTPUT: BaseResponse::success hoặc 502.
     * SIDE EFFECT: Có thể di chuyển file giữa media_public <-> media_private và UPDATE media_assets.
     */
    public function update(MediaAsset $asset, MediaAssetUpdateRequest $request)
    {
        $data = $request->validated();
        $oldVisibility = $asset->visibility;
        $newVisibility = $data['visibility'] ?? $oldVisibility;

        // Đổi visibility -> di chuyển file vật lý giữa media_public <-> media_private trước khi lưu DB.
        if ($newVisibility !== $oldVisibility) {
            $moved = $asset->moveMediaFileToDisk(MediaAsset::diskForVisibility($newVisibility));
            if (! $moved && $newVisibility === MediaAsset::VISIBILITY_PRIVATE) {
                return BaseResponse::error('Không chuyển được file sang disk riêng tư.', 502);
            }
        }

        $oldFolder = (string) $asset->folder;
        $asset->update($data);

        if (isset($data['folder']) && (string) $data['folder'] !== $oldFolder && $this->googleDrive->shouldAutoSyncMedia()) {
            SyncMediaAssetToGoogleDriveJob::dispatch($asset->id)->afterCommit();
        }

        $fresh = $this->queries->loadAssetDetails($asset->fresh());

        return BaseResponse::success(
            new MediaAssetResource($fresh),
            'Cập nhật media thành công',
        );
    }

    /**
     * CHỨC NĂNG: Gỡ toàn bộ usages liên kết và soft-delete MediaAsset trong transaction.
     * INPUT: MediaAsset. OUTPUT: BaseResponse::success {id, usages_detached}.
     * SIDE EFFECT: DELETE media_asset_usages + soft-delete media_assets (DB::transaction).
     */
    public function destroy(MediaAsset $asset)
    {
        // Soft delete không kích FK cascade -> phải dọn usages thủ công trước khi xóa mềm.
        $usages = $asset->usages()->count();

        DB::transaction(function () use ($asset): void {
            $asset->usages()->delete();
            $asset->delete();
        });

        return BaseResponse::success(
            ['id' => $asset->id, 'usages_detached' => $usages],
            'Đã xóa media' . ($usages > 0 ? " (đã gỡ {$usages} liên kết)" : ''),
        );
    }

    /**
     * CHỨC NĂNG: Khôi phục MediaAsset đã xóa mềm từ thùng rác.
     * INPUT: MediaAsset (withTrashed). OUTPUT: BaseResponse::success MediaAssetResource.
     * SIDE EFFECT: UPDATE deleted_at = null trên media_assets.
     */
    public function restore(MediaAsset $asset)
    {
        if ($asset->trashed()) {
            $asset->restore();
        }

        $fresh = $this->queries->loadAssetDetails($asset->fresh());

        return BaseResponse::success(
            new MediaAssetResource($fresh),
            'Đã khôi phục media',
        );
    }

    /**
     * CHỨC NĂNG: Xóa vĩnh viễn MediaAsset, file Spatie và bản sao Google Drive (nếu có).
     * INPUT: MediaAsset (withTrashed). OUTPUT: BaseResponse::success {id, force_deleted}.
     * SIDE EFFECT: DELETE usages + forceDelete MediaAsset trong transaction + gọi GoogleDriveStorageService.
     */
    public function forceDestroy(MediaAsset $asset)
    {
        $id = $asset->id;
        $driveFileId = $asset->mediaFile()?->getCustomProperty('google_drive.file_id');

        DB::transaction(function () use ($asset): void {
            $asset->usages()->delete();
            // Spatie InteractsWithMedia::bootInteractsWithMedia() xóa file vật lý khi forceDeleting = true.
            $asset->forceDelete();
        });

        if (is_string($driveFileId) && $driveFileId !== '') {
            try {
                app(GoogleDriveStorageService::class)->deleteFile($driveFileId);
            } catch (\Throwable) {
                // Bỏ qua lỗi mạng khi dọn bản sao trên Google Drive.
            }
        }

        return BaseResponse::success(
            ['id' => $id, 'force_deleted' => true],
            'Đã xóa vĩnh viễn media',
        );
    }

    /**
     * CHỨC NĂNG: Stream file vật lý cho người dùng đã xác thực (hỗ trợ ?download=1, ?trashed=1, Range).
     * INPUT: MediaAsset, Request. OUTPUT: Response | JsonResponse 404.
     */
    public function stream(MediaAsset $asset, Request $request)
    {
        $this->abortIfTrashedWithoutAccess($asset, $request);

        return $this->streamer->streamAsset($asset, $request);
    }

    /**
     * CHỨC NĂNG: Cấp relative signed URL tạm thời (TTL 60 phút) để chia sẻ asset private.
     * INPUT: MediaAsset. OUTPUT: BaseResponse::success {url, expires_at, ttl_minutes} hoặc 404.
     */
    public function shareLink(MediaAsset $asset)
    {
        if (! $asset->mediaFile()) {
            return BaseResponse::error('Asset chưa có file vật lý.', 404);
        }

        $expiresAt = now()->addMinutes(self::SHARE_LINK_TTL_MINUTES);
        $signedUrl = URL::temporarySignedRoute(
            'api.media.assets.share-stream',
            $expiresAt,
            ['asset' => $asset->id],
            absolute: false,
        );

        return BaseResponse::success([
            'url' => $signedUrl,
            'expires_at' => $expiresAt->toIso8601String(),
            'ttl_minutes' => self::SHARE_LINK_TTL_MINUTES,
        ]);
    }

    /**
     * CHỨC NĂNG: Phát stream file vật lý qua relative signed URL (không cần Bearer token).
     * INPUT: MediaAsset, Request. OUTPUT: Response | JsonResponse 404.
     */
    public function shareStream(MediaAsset $asset, Request $request)
    {
        return $this->streamer->streamAsset($asset, $request);
    }

    /**
     * CHỨC NĂNG: Proxy công khai cố định cho tài sản public (đọc local hoặc fallback Google Drive).
     * INPUT: MediaAsset, Request. OUTPUT: Response | JsonResponse 403/404.
     */
    public function publicDrive(MediaAsset $asset, Request $request)
    {
        if ($asset->trashed()) {
            return BaseResponse::error('Media đã bị xóa.', 404);
        }

        if ($asset->visibility !== MediaAsset::VISIBILITY_PUBLIC) {
            return BaseResponse::error('Tài nguyên riêng tư không thể truy cập công khai.', 403);
        }

        return $this->streamer->streamAsset($asset, $request, publicCache: true);
    }

    /**
     * CHỨC NĂNG: Chặn truy cập show/stream đối với asset đã soft-delete khi không truyền ?trashed=1.
     * INPUT: MediaAsset $asset, Request $request. OUTPUT: void (abort 404 nếu vi phạm).
     */
    private function abortIfTrashedWithoutAccess(MediaAsset $asset, Request $request): void
    {
        if ($asset->trashed() && ! filter_var($request->query('trashed'), FILTER_VALIDATE_BOOLEAN)) {
            abort(404);
        }
    }
}
