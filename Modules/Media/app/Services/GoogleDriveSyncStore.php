<?php

namespace Modules\Media\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Media\Models\MediaAsset;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Theo dõi trạng thái & tiến độ Worker đồng bộ Media
 * lên Google Drive thông qua Cache (chia sẻ giữa API và Queue Worker).
 * =====================================================================
 */
class GoogleDriveSyncStore
{
    private const JOB_KEY_PREFIX = 'google_drive_sync_job:';
    private const LATEST_JOB_KEY = 'google_drive_sync_latest_job';
    private const TTL_HOURS = 24;

    /**
     * @return array<string, mixed>
     */
    public function initJob(string $jobId, int $userId, int $total, bool $force = false, ?int $limit = null): array
    {
        $now = now()->toIso8601String();
        $payload = [
            'job_id'        => $jobId,
            'user_id'       => $userId,
            'status'        => 'queued',
            'force'         => $force,
            'limit'         => $limit,
            'total'         => max(0, $total),
            'processed'     => 0,
            'uploaded'      => 0,
            'updated'       => 0,
            'skipped'       => 0,
            'failed'        => 0,
            'progress'      => 0,
            'current_asset' => null,
            'errors'        => [],
            'message'       => 'Worker đã được đưa vào hàng đợi xử lý.',
            'created_at'    => $now,
            'started_at'    => null,
            'updated_at'    => $now,
            'finished_at'   => null,
        ];

        $this->putJob($jobId, $payload);
        Cache::put(self::LATEST_JOB_KEY, $jobId, now()->addHours(self::TTL_HOURS));

        return $payload;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getJob(string $jobId): ?array
    {
        $job = Cache::get(self::JOB_KEY_PREFIX . $jobId);

        return is_array($job) ? $job : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLatestJob(): ?array
    {
        $latestId = Cache::get(self::LATEST_JOB_KEY);
        if (! is_string($latestId) || $latestId === '') {
            return null;
        }

        return $this->getJob($latestId);
    }

    public function hasActiveJob(int $staleMinutes = 15): bool
    {
        $latest = $this->getLatestJob();
        if (! $latest) {
            return false;
        }

        if (! in_array($latest['status'] ?? '', ['queued', 'running'], true)) {
            return false;
        }

        $updatedAt = $latest['updated_at'] ?? $latest['created_at'] ?? null;
        if (is_string($updatedAt)) {
            try {
                if (Carbon::parse($updatedAt)->lt(now()->subMinutes($staleMinutes))) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function markRunning(string $jobId, int $total): ?array
    {
        $job = $this->getJob($jobId);
        if (! $job) {
            return null;
        }

        $now = now()->toIso8601String();
        $job['status'] = 'running';
        $job['total'] = max(0, $total);
        $job['started_at'] = $job['started_at'] ?: $now;
        $job['updated_at'] = $now;
        $job['message'] = $total > 0
            ? "Đang đồng bộ 0/{$total} tệp media lên Google Drive..."
            : 'Không có tệp media nào cần đồng bộ.';

        $this->putJob($jobId, $job);

        return $job;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function markAssetProcessing(string $jobId, MediaAsset $asset): ?array
    {
        $job = $this->getJob($jobId);
        if (! $job) {
            return null;
        }

        $job['current_asset'] = [
            'id'     => $asset->id,
            'title'  => Str::limit((string) $asset->title, 120),
            'folder' => (string) ($asset->folder ?? 'root'),
        ];
        $job['updated_at'] = now()->toIso8601String();
        $this->putJob($jobId, $job);

        return $job;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>|null
     */
    public function recordAssetResult(string $jobId, MediaAsset $asset, array $result): ?array
    {
        $job = $this->getJob($jobId);
        if (! $job) {
            return null;
        }

        $status = (string) ($result['status'] ?? 'failed');
        $job['processed'] = (int) ($job['processed'] ?? 0) + 1;

        if ($status === 'uploaded') {
            $job['uploaded'] = (int) ($job['uploaded'] ?? 0) + 1;
        } elseif ($status === 'updated') {
            $job['updated'] = (int) ($job['updated'] ?? 0) + 1;
        } elseif ($status === 'skipped') {
            $job['skipped'] = (int) ($job['skipped'] ?? 0) + 1;
        } else {
            $job['failed'] = (int) ($job['failed'] ?? 0) + 1;
            $errors = is_array($job['errors'] ?? null) ? $job['errors'] : [];
            if (count($errors) < 50) {
                $errors[] = [
                    'asset_id' => $asset->id,
                    'title'    => Str::limit((string) $asset->title, 120),
                    'message'  => Str::limit((string) ($result['message'] ?? 'Lỗi không xác định'), 300),
                ];
            }
            $job['errors'] = $errors;
        }

        $total = max(1, (int) ($job['total'] ?? 1));
        $job['progress'] = (int) min(100, round(($job['processed'] / $total) * 100));
        $job['updated_at'] = now()->toIso8601String();
        $job['message'] = "Đang đồng bộ {$job['processed']}/{$job['total']} tệp media lên Google Drive...";

        $this->putJob($jobId, $job);

        return $job;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function markCompleted(string $jobId): ?array
    {
        $job = $this->getJob($jobId);
        if (! $job) {
            return null;
        }

        $total = (int) ($job['total'] ?? 0);
        $uploaded = (int) ($job['uploaded'] ?? 0);
        $updated = (int) ($job['updated'] ?? 0);
        $skipped = (int) ($job['skipped'] ?? 0);
        $failed = (int) ($job['failed'] ?? 0);

        $now = now()->toIso8601String();
        $job['status'] = 'completed';
        $job['progress'] = 100;
        $job['current_asset'] = null;
        $job['updated_at'] = $now;
        $job['finished_at'] = $now;
        $job['message'] = $failed === 0
            ? "Đồng bộ hoàn tất {$total} tệp media (tải mới: {$uploaded}, cập nhật: {$updated}, bỏ qua: {$skipped})."
            : "Đồng bộ {$total} tệp media: thành công " . ($uploaded + $updated + $skipped) . ", lỗi {$failed}.";

        $this->putJob($jobId, $job);

        return $job;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function markFailed(string $jobId, string $message): ?array
    {
        $job = $this->getJob($jobId);
        if (! $job) {
            return null;
        }

        $now = now()->toIso8601String();
        $job['status'] = 'failed';
        $job['current_asset'] = null;
        $job['updated_at'] = $now;
        $job['finished_at'] = $now;
        $job['message'] = Str::limit($message, 500);

        $this->putJob($jobId, $job);

        return $job;
    }

    /**
     * Thống kê tổng quan số tệp đã đồng bộ / chờ đồng bộ + job mới nhất.
     *
     * @return array<string, mixed>
     */
    public function getOverview(?string $jobId = null): array
    {
        $totalMedia = MediaAsset::query()->count();
        $syncedMedia = MediaAsset::query()
            ->whereHas('media', function ($q) {
                $q->where('collection_name', MediaAsset::COLLECTION_LIBRARY)
                    ->whereNotNull('custom_properties->google_drive->file_id');
            })
            ->count();

        $pendingQueueJobs = 0;
        if (config('queue.default') === 'database' && Schema::hasTable('jobs')) {
            $pendingQueueJobs = DB::table('jobs')
                ->where('queue', 'default')
                ->count();
        }

        $job = ($jobId !== null && $jobId !== '')
            ? $this->getJob($jobId)
            : $this->getLatestJob();

        return [
            'stats' => [
                'total_media'        => $totalMedia,
                'synced_media'       => $syncedMedia,
                'pending_media'      => max(0, $totalMedia - $syncedMedia),
                'queue_pending_jobs' => $pendingQueueJobs,
            ],
            'job' => $job,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function putJob(string $jobId, array $payload): void
    {
        Cache::put(self::JOB_KEY_PREFIX . $jobId, $payload, now()->addHours(self::TTL_HOURS));
    }
}
