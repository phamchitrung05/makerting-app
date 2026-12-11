<?php

namespace Modules\Media\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Media\Jobs\SyncAllMediaToGoogleDriveJob;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Services\GoogleDriveStorageService;
use Modules\Media\Services\GoogleDriveSyncStore;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra kết nối & điều phối Worker đồng bộ Media lên
 * Google Drive từ trang Cài đặt -> Lưu trữ & Tài nguyên.
 * =====================================================================
 */
class StorageSettingsController extends Controller
{
    public function __construct(
        protected readonly GoogleDriveStorageService $googleDrive,
        protected readonly GoogleDriveSyncStore $syncStore,
    ) {}

    public function testGoogleDrive(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'google_drive_auth_mode'            => ['nullable', 'string', Rule::in(['service_account', 'oauth2'])],
            'google_drive_folder_id'            => ['nullable', 'string', 'max:190'],
            'google_drive_shared_drive_id'      => ['nullable', 'string', 'max:190'],
            'google_drive_service_account_json' => ['nullable', 'string', 'max:20000'],
            'google_drive_client_id'            => ['nullable', 'string', 'max:255'],
            'google_drive_client_secret'        => ['nullable', 'string', 'max:500'],
            'google_drive_refresh_token'        => ['nullable', 'string', 'max:2000'],
        ]);

        $result = $this->googleDrive->testConnection($validated);

        if (! ($result['ok'] ?? false)) {
            return BaseResponse::error((string) ($result['message'] ?? 'Kiểm tra Google Drive thất bại.'), 422, [], $result);
        }

        return BaseResponse::success($result, (string) $result['message']);
    }

    public function googleDriveQuota(Request $request): JsonResponse
    {
        $refresh = $request->boolean('refresh');

        return BaseResponse::success(
            $this->googleDrive->getQuotaSummary($refresh),
            'Lấy thông tin dung lượng Google Drive thành công.',
        );
    }

    public function googleDriveSyncStatus(Request $request): JsonResponse
    {
        $jobId = $request->query('job_id');
        $jobId = is_string($jobId) && Str::isUuid($jobId) ? $jobId : null;

        return BaseResponse::success(
            $this->syncStore->getOverview($jobId),
            'Lấy trạng thái đồng bộ Google Drive thành công.',
        );
    }

    public function syncGoogleDriveMedia(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'force' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:5000'],
        ]);

        $config = $this->googleDrive->resolveConfig();
        if (! ($config['google_drive_enabled'] ?? false)) {
            return BaseResponse::error('Google Drive chưa được kích hoạt trong Cài đặt Lưu trữ.', 422);
        }

        $lock = Cache::lock('google_drive_sync_dispatch', 5);
        if (! $lock->get()) {
            return BaseResponse::error('Yêu cầu khởi chạy worker đang được xử lý, vui lòng thử lại sau giây lát.', 409);
        }

        try {
            if ($this->syncStore->hasActiveJob()) {
                return BaseResponse::error(
                    'Đang có worker đồng bộ Google Drive hoạt động trong hàng đợi.',
                    409,
                    [],
                    $this->syncStore->getOverview(),
                );
            }

            $force = (bool) ($validated['force'] ?? false);
            $limit = isset($validated['limit']) ? (int) $validated['limit'] : null;

            $totalAssets = MediaAsset::query()->count();
            $targetTotal = $limit !== null ? min($totalAssets, $limit) : $totalAssets;

            $jobId = (string) Str::uuid();
            $userId = (int) $request->user()->id;

            $this->syncStore->initJob($jobId, $userId, $targetTotal, $force, $limit);
            SyncAllMediaToGoogleDriveJob::dispatch($jobId, $force, $limit);

            return BaseResponse::accepted(
                $this->syncStore->getOverview($jobId),
                'Đã khởi chạy worker đồng bộ Media lên Google Drive.',
            );
        } finally {
            $lock->release();
        }
    }
}
