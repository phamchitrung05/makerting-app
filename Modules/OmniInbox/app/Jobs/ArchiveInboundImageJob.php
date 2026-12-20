<?php

namespace Modules\OmniInbox\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\Media\InboundMediaDownloader;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Queue Job chạy nền tải ảnh khách gửi (khớp quy tắc
 * Vision `[SAVE_RULE: N]`) từ CDN Zalo/Messenger về thư viện `MediaAsset`
 * đúng thư mục & quyền hiển thị để không làm chậm luồng trả lời AI.
 * =====================================================================
 */
class ArchiveInboundImageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 30];

    public function __construct(
        public readonly int $conversationId,
        public readonly int $messageId,
        public readonly string $url,
        public readonly string $folder,
        public readonly string $visibility,
        public readonly ?int $ruleIndex = null,
    ) {
        $this->onQueue((string) config('omniinbox.queues.ai', 'ai-agent'));
    }

    public function handle(InboundMediaDownloader $downloader): void
    {
        $conversation = InboxConversation::query()
            ->with(['contact', 'channel'])
            ->find($this->conversationId);

        if ($conversation === null) {
            Log::warning('OmniInbox: bỏ qua ArchiveInboundImageJob vì không tìm thấy hội thoại', [
                'conversation_id' => $this->conversationId,
                'message_id'      => $this->messageId,
            ]);

            return;
        }

        try {
            $meta = array_filter([
                'archive_rule_index' => $this->ruleIndex,
                'archived_by'        => 'vision_auto',
            ], static fn ($v) => $v !== null);

            $downloader->downloadAndStore(
                conversation: $conversation,
                messageId: $this->messageId,
                url: $this->url,
                userId: null,
                folder: $this->folder,
                visibility: $this->visibility,
                source: 'inbox_vision_auto',
                extraMeta: $meta,
            );
        } catch (InvalidArgumentException $e) {
            // Lỗi dữ liệu không thể retry (URL không hợp lệ, tin nhắn bị xóa, không phải ảnh...).
            Log::warning('OmniInbox: bỏ qua lưu ảnh tự động do dữ liệu không hợp lệ', [
                'conversation_id' => $this->conversationId,
                'message_id'      => $this->messageId,
                'folder'          => $this->folder,
                'error'           => $e->getMessage(),
            ]);
        } catch (Throwable $e) {
            Log::warning('OmniInbox: lưu ảnh tự động thất bại', [
                'conversation_id' => $this->conversationId,
                'message_id'      => $this->messageId,
                'folder'          => $this->folder,
                'attempt'         => $this->attempts(),
                'error'           => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
