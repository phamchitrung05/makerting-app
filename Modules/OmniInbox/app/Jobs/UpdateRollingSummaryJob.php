<?php

namespace Modules\OmniInbox\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\OmniInbox\Ai\Memory\ConversationRollingSummaryService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job nền cập nhật Tóm tắt cuốn chiếu dài hạn (Rolling Summary)
 * (`UpdateRollingSummaryJob`) cho từng hội thoại OmniInbox / Center Agent.
 * =====================================================================
 *
 * Chạy bất đồng bộ trên queue AI (`ai-agent`) với khóa `WithoutOverlapping`
 * theo `conversationId` để không làm trễ luồng trả lời realtime và không nén chồng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(int $conversationId): gắn queue `ai-agent` và `afterCommit()`.
 * - middleware(): khóa `WithoutOverlapping` không release chồng cho cùng hội thoại.
 * - handle(ConversationRollingSummaryService $service): gọi `refresh()` có xử lý lỗi an toàn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `int $conversationId`.
 * - OUTPUT: void (cập nhật `inbox_conversations.rolling_summary_json` hoặc ghi warning log).
 * =====================================================================
 */
class UpdateRollingSummaryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 75;

    /**
     * CHỨC NĂNG: Khởi tạo job nén cuốn chiếu, chạy sau commit trên queue AI.
     * INPUT: int $conversationId. OUTPUT: instance job.
     */
    public function __construct(
        public readonly int $conversationId,
    ) {
        $this->afterCommit();
        $this->onQueue((string) config('omniinbox.queues.ai', 'ai-agent'));
    }

    /**
     * CHỨC NĂNG: Khóa chống chạy song song nhiều job Rolling Summary trên cùng 1 hội thoại.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("omni_inbox:rolling_summary:{$this->conversationId}"))
                ->dontRelease()
                ->expireAfter(90),
        ];
    }

    /**
     * CHỨC NĂNG: Thực thi cập nhật Rolling Summary và ghi log nhẹ nếu LLM lỗi.
     * INPUT: ConversationRollingSummaryService $service. OUTPUT: void.
     */
    public function handle(ConversationRollingSummaryService $service): void
    {
        try {
            $service->refresh($this->conversationId, force: false);
        } catch (AiGatewayException $e) {
            Log::warning('OmniInbox rolling summary skipped due to AI gateway error', [
                'conversation_id' => $this->conversationId,
                'error'           => $e->getMessage(),
            ]);
        } catch (Throwable $e) {
            Log::warning('OmniInbox rolling summary failed unexpectedly', [
                'conversation_id' => $this->conversationId,
                'error'           => $e->getMessage(),
            ]);
        }
    }
}
