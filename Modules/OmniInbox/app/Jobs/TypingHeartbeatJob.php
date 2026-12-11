<?php

namespace Modules\OmniInbox\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Modules\OmniInbox\Contracts\TypingIndicatorDriverContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Models\InboxConversation;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job duy trì trạng thái đang soạn tin (`typing_on`)
 * định kỳ cho tới khi AI Agent hoàn tất suy luận và gửi phản hồi.
 * =====================================================================
 *
 * Dùng cho các nền tảng không có daemon giữ nhịp cục bộ (như Facebook
 * Messenger) để tránh chỉ báo 3 chấm tự tắt khi LLM hoặc tool calls
 * chạy lâu hơn vài giây. Tự dừng ngay khi token trong Cache bị xóa
 * hoặc chạm giới hạn `maxBeats`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - cacheKey(int $conversationId): khóa Cache lưu token phiên typing đang chạy.
 * - handle(InboxDriverManager $drivers): kiểm tra token, gửi `typing_on` và hẹn nhịp kế tiếp.
 * =====================================================================
 */
class TypingHeartbeatJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 20;

    /**
     * CHỨC NĂNG: Khởi tạo một nhịp giữ `typing_on` gắn với `$token` duy nhất của lượt chạy AI.
     * INPUT: int $conversationId, string $token, int $intervalSeconds, int $maxBeats, int $beatIndex.
     * OUTPUT: instance TypingHeartbeatJob.
     */
    public function __construct(
        public readonly int $conversationId,
        public readonly string $token,
        public readonly int $intervalSeconds = 10,
        public readonly int $maxBeats = 5,
        public readonly int $beatIndex = 1,
    ) {
        $this->onQueue((string) config('omniinbox.queues.outbound', 'inbox-outbound'));
    }

    /**
     * CHỨC NĂNG: Trả về khóa Cache chuẩn để theo dõi phiên typing đang hoạt động của hội thoại.
     * INPUT: int $conversationId. OUTPUT: string.
     */
    public static function cacheKey(int $conversationId): string
    {
        return "omni_inbox:typing_heartbeat:{$conversationId}";
    }

    /**
     * CHỨC NĂNG: Gửi lại `typing_on` nếu phiên AI vẫn đang chạy và tự hẹn nhịp tiếp theo.
     * INPUT: InboxDriverManager $drivers. OUTPUT: void.
     */
    public function handle(InboxDriverManager $drivers): void
    {
        $activeToken = Cache::get(self::cacheKey($this->conversationId));
        if (! is_string($activeToken) || $activeToken !== $this->token) {
            return;
        }

        /** @var ?InboxConversation $conversation */
        $conversation = InboxConversation::query()
            ->with(['channel', 'contact'])
            ->find($this->conversationId);

        if (
            $conversation === null
            || $conversation->channel === null
            || $conversation->ai_mode !== ConversationAiMode::AiAuto->value
        ) {
            return;
        }

        $channel = $conversation->channel;
        if (! $drivers->supports((string) $channel->platform)) {
            return;
        }

        $driver = $drivers->forChannel($channel);
        if (! $driver instanceof TypingIndicatorDriverContract) {
            return;
        }

        try {
            $driver->sendTypingIndicator($channel, $conversation, 'typing_on');
        } catch (Throwable) {
            // Best-effort: lỗi typing tuyệt đối không ảnh hưởng luồng chính.
        }

        if (
            $this->beatIndex < $this->maxBeats
            && Cache::get(self::cacheKey($this->conversationId)) === $this->token
        ) {
            self::dispatch(
                conversationId: $this->conversationId,
                token: $this->token,
                intervalSeconds: $this->intervalSeconds,
                maxBeats: $this->maxBeats,
                beatIndex: $this->beatIndex + 1,
            )->delay(max(2, $this->intervalSeconds));
        }
    }
}
