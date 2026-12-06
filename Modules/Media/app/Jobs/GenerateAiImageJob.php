<?php

namespace Modules\Media\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Modules\Media\Actions\GenerateAiPreviewImagesAction;
use Modules\Media\Services\AiImagePreviewStore;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job nền gọi CoreAi tạo bộ ảnh preview tạm cho dialog Media.
 * =====================================================================
 *
 * Chạy trên queue cấu hình tại `media.ai_image_queue` (mặc định `'ai-media'`)
 * với thời gian tối đa đọc từ `media.ai_image_timeout` (mặc định `360` giây).
 * Ủy quyền toàn bộ việc gọi CoreAi, lưu disk tạm và cập nhật Cache tracker
 * cho GenerateAiPreviewImagesAction; có hook failed() chốt lỗi khi worker timeout.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : jobId (UUID), userId, payload yêu cầu tạo ảnh.
 * - OUTPUT: trạng thái `ready` hoặc `failed` lưu vào Cache cho endpoint polling.
 * =====================================================================
 */
class GenerateAiImageJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 360;

    /**
     * CHỨC NĂNG: Khởi tạo job và gắn queue + timeout cấu hình từ `Modules/Media/config/config.php`.
     * INPUT: string $jobId, int $userId, array $payload.
     * OUTPUT: instance job sẵn sàng dispatch.
     */
    public function __construct(
        public string $jobId,
        public int $userId,
        public array $payload,
    ) {
        $configuredTimeout = (int) config('media.ai_image_timeout', 360);
        $this->timeout = $configuredTimeout > 0 ? $configuredTimeout : 360;
        $this->onQueue((string) config('media.ai_image_queue', 'ai-media'));
    }

    /**
     * CHỨC NĂNG: Xử lý tạo ảnh AI ở worker nền và cập nhật tracker Cache.
     * INPUT: GenerateAiPreviewImagesAction $action (Laravel container inject).
     * OUTPUT: void.
     * SIDE EFFECT: gọi CoreAiGatewayContract, ghi disk `temp_processing` + Cache.
     */
    public function handle(GenerateAiPreviewImagesAction $action): void
    {
        $action->execute($this->jobId, $this->userId, $this->payload);
    }

    /**
     * CHỨC NĂNG: Chốt trạng thái failed trên Cache tracker khi worker timeout hoặc lỗi đột ngột ngoài handle().
     * INPUT: Throwable $exception.
     * OUTPUT: void.
     */
    public function failed(Throwable $exception): void
    {
        try {
            $message = Str::limit($exception->getMessage() ?: get_class($exception), 1000);
            app(AiImagePreviewStore::class)->markJobFailed(
                $this->jobId,
                'Không thể tạo ảnh từ AI: ' . $message,
                'job_failed',
            );
        } catch (Throwable) {
            // Tránh throw lại trong hook failed().
        }
    }
}
