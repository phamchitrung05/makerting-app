<?php

namespace Modules\OmniInbox\Ai\Memory;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationSeenWatermarkService;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ nhớ ngắn hạn theo cửa sổ tin nhắn & dấu kẹp đã xem
 * (`ConversationWindowMemory`) cho AI Agent OmniInbox.
 * =====================================================================
 *
 * Chịu trách nhiệm đọc N tin nhắn gần nhất từ `inbox_messages`, phân tách
 * thành 2 vùng `[ĐÃ XEM TRƯỚC ĐÓ]` và `[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]`
 * theo dấu kẹp `staff_last_seen_message_id`, đồng thời chuẩn hóa từng dòng
 * lịch sử hội thoại và tóm tắt đính kèm (Sticker / Ảnh / Danh thiếp Zalo / Tệp).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - resolveActiveRollingSummary(): kiểm tra & trả bản tóm tắt cuốn chiếu dài hạn đang hiệu lực.
 * - resolve(): tải và phân vùng cửa sổ lịch sử tin nhắn kèm metadata thống kê + rolling summary.
 * - formatSection(): dựng mục `## 6. LỊCH SỬ TIN NHẮN GẦN ĐÂY` đưa vào prompt AI (kèm khối Rolling Summary).
 * - formatTranscriptLine(): định dạng 1 dòng lịch sử kèm vai trò trong chat 1-1/nhóm.
 * - summarizeAttachments(): phân loại Sticker, Danh thiếp Zalo, Hình ảnh và Tệp tin.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation` và `InboxMessage`.
 * - OUTPUT: Mảng cửa sổ `{seen, unseen, all, meta}` và chuỗi lịch sử chuẩn cho prompt.
 * =====================================================================
 */
class ConversationWindowMemory
{
    public function __construct(
        protected readonly OmniInboxConfigService $config,
        protected readonly ConversationSeenWatermarkService $seenWatermark,
    ) {}

    /**
     * CHỨC NĂNG: Trả bản Tóm tắt cuốn chiếu dài hạn (`rolling_summary_json`) đang còn hiệu lực cho hội thoại
     * (bỏ qua nếu tính năng đang tắt, là Phòng Huấn luyện, hoặc đã bị `/reset` đè trên Phòng Điều hành).
     * INPUT: InboxConversation $conversation. OUTPUT: ?array<string, mixed>.
     *
     * @return ?array<string, mixed>
     */
    public function resolveActiveRollingSummary(InboxConversation $conversation): ?array
    {
        if (! $this->config->rollingSummaryEnabled() || $conversation->isTrainingRoom()) {
            return null;
        }

        $rolling = is_array($conversation->rolling_summary_json) ? $conversation->rolling_summary_json : null;
        if ($rolling === null) {
            return null;
        }

        $summaryText = trim((string) ($rolling['summary_text'] ?? ''));
        $untilId = (int) ($rolling['summarized_until_message_id'] ?? 0);
        if ($summaryText === '' || $untilId <= 0) {
            return null;
        }

        if ($conversation->isExecutiveRoom()) {
            $resetAfterId = (int) data_get($conversation->context_json, 'executive_reset_after_message_id', 0);
            if ($resetAfterId > 0 && $untilId <= $resetAfterId) {
                return null;
            }
        }

        return $rolling;
    }

    /**
     * CHỨC NĂNG: Tách lịch sử tin nhắn gần đây thành 2 vùng `[ĐÃ XEM TRƯỚC ĐÓ]` và
     * `[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]` dựa theo dấu kẹp `staff_last_seen_message_id`,
     * đồng thời áp dụng Tóm tắt cuốn chiếu dài hạn (nếu có) để cắt ngắn phần lịch sử đã nén.
     * INPUT: InboxConversation $conversation.
     * OUTPUT: array{seen: Collection, unseen: Collection, all: Collection, quoted: Collection, rolling_summary: ?array, meta: array<string, mixed>}.
     *
     * @return array{seen: Collection<int, InboxMessage>, unseen: Collection<int, InboxMessage>, all: Collection<int, InboxMessage>, quoted: Collection<int, InboxMessage>, rolling_summary: ?array<string, mixed>, meta: array<string, mixed>}
     */
    public function resolve(InboxConversation $conversation): array
    {
        $historyLimit = $this->config->maxHistoryMessages();
        $rollingSummary = $this->resolveActiveRollingSummary($conversation);
        $rollingUntilId = (int) ($rollingSummary['summarized_until_message_id'] ?? 0);
        // Khi Rolling Summary đang hiệu lực, tự nới trần lấy tin nguyên văn tối thiểu bằng
        // (recent_window + batch_size) để không bao giờ bị "hụt đoạn giữa" nếu max_history_messages đặt thấp.
        $effectiveLimit = $rollingUntilId > 0
            ? max($historyLimit, $this->config->rollingSummaryRecentWindow() + $this->config->rollingSummaryBatchSize())
            : $historyLimit;

        $messagesQuery = $conversation->messages()->reorder();
        if ($rollingUntilId > 0) {
            $messagesQuery->where('id', '>', $rollingUntilId);
        }

        $messages = $messagesQuery
            ->orderByDesc('id')
            ->limit($effectiveLimit)
            ->get()
            ->reverse()
            ->values();

        // Nạp bổ sung các tin nhắn gốc được Reply/Quote nằm ngoài cửa sổ lịch sử (cùng hội thoại)
        // để AI không bị "mù" bảng giá/ảnh khi chủ shop hoặc khách trích dẫn tin cũ.
        $inWindowIds = $messages->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $missingReplyIds = $messages->pluck('reply_to_message_id')
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->reject(static fn (int $id): bool => in_array($id, $inWindowIds, true))
            ->values()
            ->all();

        $quotedMessages = $missingReplyIds !== []
            ? InboxMessage::query()
                ->where('conversation_id', $conversation->id)
                ->whereIn('id', $missingReplyIds)
                ->orderBy('id')
                ->get()
                ->values()
            : collect();

        $checkpointId = $this->seenWatermark->resolveEffectiveCheckpointId($conversation);

        if ($checkpointId !== null) {
            $seen = $messages->filter(static fn (InboxMessage $m): bool => (int) $m->id <= $checkpointId)->values();
            $unseen = $messages->filter(static fn (InboxMessage $m): bool => (int) $m->id > $checkpointId)->values();
        } else {
            $seen = collect();
            $unseen = $messages->values();
        }

        $firstUnseen = $unseen->first();
        $lastUnseen = $unseen->last();

        return [
            'seen'            => $seen,
            'unseen'          => $unseen,
            'all'             => $messages,
            'quoted'          => $quotedMessages,
            'rolling_summary' => $rollingSummary,
            'meta'            => [
                'checkpoint_message_id'    => $checkpointId,
                'window_from_message_id'   => $firstUnseen?->id !== null ? (int) $firstUnseen->id : null,
                'window_to_message_id'     => $lastUnseen?->id !== null ? (int) $lastUnseen->id : null,
                'window_from_at'           => $firstUnseen?->sent_at?->toIso8601String(),
                'window_to_at'             => $lastUnseen?->sent_at?->toIso8601String(),
                'delta_messages_count'     => $unseen->count(),
                'customer_delta_count'     => $unseen->where('direction', MessageDirection::Inbound->value)->count(),
                'ai_delta_count'           => $unseen->where('sender_type', MessageSenderType::AiAuto->value)->count(),
                'quoted_out_of_window'     => $quotedMessages->count(),
                'rolling_summary_until_id' => $rollingUntilId > 0 ? $rollingUntilId : null,
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Dựng đoạn văn bản mục `## 6. LỊCH SỬ TIN NHẮN GẦN ĐÂY` từ cửa sổ đã phân vùng.
     * INPUT: InboxConversation $conversation, array $windowBundle.
     * OUTPUT: string.
     *
     * @param  array{seen: Collection<int, InboxMessage>, unseen: Collection<int, InboxMessage>, all: Collection<int, InboxMessage>, meta: array<string, mixed>}  $windowBundle
     */
    public function formatSection(
        InboxConversation $conversation,
        array $windowBundle,
        bool $includeMessageIds = false,
    ): string
    {
        $seenMessages = $windowBundle['seen'];
        $unseenMessages = $windowBundle['unseen'];
        $quotedMessages = $windowBundle['quoted'] ?? collect();
        $rollingSummary = is_array($windowBundle['rolling_summary'] ?? null) ? $windowBundle['rolling_summary'] : null;
        $windowMeta = $windowBundle['meta'];
        $isGroup = $conversation->thread_type === 'group';
        $tz = $this->config->displayTimezone();
        $quotedLookup = $seenMessages->concat($unseenMessages)->concat($quotedMessages)->keyBy('id');

        $transcriptLines = ["## 6. LỊCH SỬ TIN NHẮN GẦN ĐÂY (MÚI GIỜ {$tz}, PHÂN VÙNG THEO MỐC ĐÃ XEM CỦA NHÂN VIÊN)"];
        if ($seenMessages->isEmpty() && $unseenMessages->isEmpty() && $rollingSummary === null) {
            $transcriptLines[] = '(Chưa có tin nhắn nào)';
        } else {
            if ($rollingSummary !== null) {
                $untilId = (int) ($rollingSummary['summarized_until_message_id'] ?? 0);
                $compressedCount = (int) ($rollingSummary['summarized_messages_count'] ?? 0);
                $summaryText = trim((string) ($rollingSummary['summary_text'] ?? ''));
                if ($summaryText !== '') {
                    $transcriptLines[] = "### [TÓM TẮT CUỐN CHIẾU DÀI HẠN (Từ đầu đến tin #{$untilId} — Đã nén {$compressedCount} tin cũ)]";
                    $transcriptLines[] = $summaryText;
                }
            }

            if ($quotedMessages->isNotEmpty()) {
                $transcriptLines[] = '### [TIN GỐC ĐƯỢC TRÍCH DẪN (REPLY/QUOTE) NGOÀI CỬA SỔ]';
                foreach ($quotedMessages as $qm) {
                    $transcriptLines[] = $this->formatTranscriptLine($qm, $isGroup, $tz, includeMessageIds: true, quotedLookup: $quotedLookup);
                }
            }

            if ($seenMessages->isNotEmpty()) {
                $transcriptLines[] = '### [ĐÃ XEM TRƯỚC ĐÓ] (Ngữ cảnh nền trước dấu kẹp nhân viên)';
                foreach ($seenMessages as $m) {
                    $transcriptLines[] = $this->formatTranscriptLine($m, $isGroup, $tz, $includeMessageIds, $quotedLookup);
                }
            }

            if ($unseenMessages->isNotEmpty()) {
                $fromLabel = $unseenMessages->first()?->sent_at?->copy()->timezone($tz)->format('H:i') ?? '';
                $toLabel = $unseenMessages->last()?->sent_at?->copy()->timezone($tz)->format('H:i') ?? '';
                $timeSpan = $fromLabel !== '' ? " ({$fromLabel} – {$toLabel})" : '';
                $transcriptLines[] = "### [PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]{$timeSpan} — {$windowMeta['delta_messages_count']} tin mới ({$windowMeta['customer_delta_count']} khách, {$windowMeta['ai_delta_count']} AI Auto)";
                foreach ($unseenMessages as $m) {
                    $transcriptLines[] = $this->formatTranscriptLine($m, $isGroup, $tz, $includeMessageIds, $quotedLookup);
                }
            } else {
                $seenAtLabel = $conversation->staff_last_seen_at
                    ? $conversation->staff_last_seen_at->copy()->timezone($tz)->format('d/m H:i')
                    : 'lần xem gần nhất';
                $transcriptLines[] = "### [PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]\n(Không có tin nhắn mới kể từ {$seenAtLabel})";
            }
        }

        return implode("\n", $transcriptLines);
    }

    /**
     * CHỨC NĂNG: Định dạng 1 dòng lịch sử tin nhắn (kèm vai trò người gửi trong Nhóm & đính kèm/sticker).
     * INPUT: InboxMessage $m, bool $isGroup, ?string $timezone. OUTPUT: string.
     */
    public function formatTranscriptLine(
        InboxMessage $m,
        bool $isGroup = false,
        ?string $timezone = null,
        bool $includeMessageIds = false,
        ?Collection $quotedLookup = null,
    ): string
    {
        $tz = $timezone ?? $this->config->displayTimezone();
        $payload = is_array($m->platform_payload_json) ? $m->platform_payload_json : [];
        $senderRole = trim((string) ($payload['sender_role'] ?? ''));
        $senderName = trim((string) ($payload['sender_name'] ?? ''));

        if ($m->direction === MessageDirection::Inbound->value) {
            $role = ($isGroup && $senderName !== '') ? "Khách - {$senderName}" : 'Khách';
        } elseif ($m->direction === MessageDirection::Outbound->value) {
            if ($m->sender_type === MessageSenderType::AiAuto->value || $senderRole === 'assistant') {
                $role = $isGroup ? 'Trợ lý AI' : 'AI';
            } elseif ($senderRole === 'owner') {
                $role = $senderName !== '' ? "Chủ shop - {$senderName}" : 'Chủ shop';
            } else {
                $role = ($isGroup && $senderName !== '') ? "Nhân viên - {$senderName}" : 'Nhân viên';
            }
        } else {
            $role = (string) $m->direction;
        }

        $time = $m->sent_at ? $m->sent_at->copy()->timezone($tz)->format('d/m H:i') : '';
        $body = trim((string) $m->content);
        $attSummary = $this->summarizeAttachments($m);
        if ($attSummary !== '') {
            $body = $body !== '' ? "{$body} {$attSummary}" : $attSummary;
        }

        $replyHint = '';
        if ($m->reply_to_message_id) {
            $quotedMsg = $quotedLookup?->get((int) $m->reply_to_message_id);
            if ($quotedMsg instanceof InboxMessage) {
                $quotedText = trim((string) $quotedMsg->content);
                $quotedAtt = $this->summarizeAttachments($quotedMsg);
                $combinedQuote = trim($quotedText . ($quotedAtt !== '' ? " {$quotedAtt}" : ''));
                $compactQuote = Str::limit((string) preg_replace('/\s+/u', ' ', $combinedQuote), 140, '...');
                $replyHint = $compactQuote !== ''
                    ? " (trả lời tin #{$m->reply_to_message_id}: \"{$compactQuote}\")"
                    : " (trả lời tin #{$m->reply_to_message_id})";
            } else {
                $replyHint = " (trả lời tin #{$m->reply_to_message_id})";
            }
        }

        $header = ($includeMessageIds && $m->id)
            ? "[#{$m->id} | {$time}]"
            : "[{$time}]";

        return "- {$header} {$role}{$replyHint}: {$body}";
    }

    /**
     * CHỨC NĂNG: Tóm tắt đính kèm trong lịch sử chat theo đúng loại (Sticker / Hình ảnh / Tệp / Danh thiếp)
     * để AI không nhầm Sticker biểu cảm hay Danh thiếp Zalo thành ảnh mẫu sản phẩm khách gửi.
     * INPUT: InboxMessage $message. OUTPUT: string.
     */
    public function summarizeAttachments(InboxMessage $message): string
    {
        $attachments = is_array($message->attachments_json) ? $message->attachments_json : [];
        $isInbound = $message->direction === MessageDirection::Inbound->value;

        $stickerCount = 0;
        $seenStickers = [];
        $imageCount = 0;
        $imageVisionSummaries = [];
        $libraryImageLabels = [];
        $fileCount = 0;
        $contactCards = [];

        foreach ($attachments as $att) {
            if (! is_array($att)) {
                continue;
            }

            $type = strtolower((string) ($att['type'] ?? ''));
            $isSticker = $type === MessageType::Sticker->value
                || ! empty($att['sticker_id'])
                || $message->message_type === MessageType::Sticker->value;

            if ($isSticker) {
                $key = ! empty($att['sticker_id'])
                    ? 'id:' . (string) $att['sticker_id']
                    : (! empty($att['url']) ? 'url:' . (string) $att['url'] : 'idx:' . $stickerCount);
                if (! isset($seenStickers[$key])) {
                    $seenStickers[$key] = true;
                    $stickerCount++;
                }

                continue;
            }

            $attUrl = strtolower(trim((string) ($att['url'] ?? '')));
            $attTitle = trim((string) ($att['title'] ?? ''));
            $isContactCard = $type === 'contact_card'
                || ($attUrl === 'https://zaloapp.com' && $attTitle !== '');

            if ($isContactCard) {
                $cardLabel = $attTitle !== '' ? $attTitle : trim((string) ($message->content ?? 'Danh thiếp Zalo'));
                $phone = trim((string) ($att['phone'] ?? ''));
                $contactCards[] = $phone !== '' ? "{$cardLabel} (SĐT: {$phone})" : $cardLabel;
            } elseif ($type === MessageType::Image->value || $type === 'gif') {
                $imageCount++;
                $visionSummary = trim((string) ($att['ai_vision_summary'] ?? ''));
                if ($visionSummary !== '') {
                    $imageVisionSummaries[] = $visionSummary;
                }
                if (! $isInbound) {
                    $assetId = isset($att['media_asset_id']) && is_numeric($att['media_asset_id']) ? (int) $att['media_asset_id'] : null;
                    $imgName = trim((string) ($att['title'] ?? ($att['name'] ?? '')));
                    if ($assetId !== null && $imgName !== '') {
                        $libraryImageLabels[] = "#{$assetId} \"{$imgName}\"";
                    } elseif ($imgName !== '') {
                        $libraryImageLabels[] = "\"{$imgName}\"";
                    } elseif ($assetId !== null) {
                        $libraryImageLabels[] = "#{$assetId}";
                    }
                }
            } else {
                $fileCount++;
            }
        }

        if ($stickerCount === 0 && $imageCount === 0 && $fileCount === 0 && $contactCards === []) {
            if ($message->message_type === MessageType::Sticker->value) {
                $stickerCount = 1;
            } elseif ($message->message_type === MessageType::Image->value) {
                $imageCount = 1;
            } elseif ($message->message_type === MessageType::File->value) {
                $fileCount = 1;
            }
        }

        $parts = [];
        foreach ($contactCards as $cardLabel) {
            $parts[] = $isInbound
                ? "[Khách gửi Danh thiếp liên hệ Zalo: {$cardLabel} — KHÔNG phải tệp thiết kế hay logo]"
                : "[Đã gửi Danh thiếp liên hệ Zalo: {$cardLabel}]";
        }
        if ($stickerCount > 0) {
            $parts[] = $isInbound
                ? '[Khách gửi Sticker biểu cảm — KHÔNG phải ảnh mẫu sản phẩm]'
                : '[Đã gửi Sticker]';
        }
        if ($imageCount > 0) {
            if (! $isInbound && $libraryImageLabels !== []) {
                $imageLabel = '[Đã gửi ảnh thư viện: ' . implode(', ', $libraryImageLabels) . ']';
            } else {
                $imageLabel = $isInbound
                    ? "[Khách gửi {$imageCount} hình ảnh]"
                    : "[Đính kèm {$imageCount} hình ảnh]";
            }
            if ($imageVisionSummaries !== []) {
                $parts[] = $imageLabel . ' (Nội dung ảnh: ' . implode(' | ', $imageVisionSummaries) . ')';
            } else {
                $parts[] = $imageLabel;
            }
        }
        if ($fileCount > 0) {
            $parts[] = "[Đính kèm {$fileCount} tệp tin]";
        }

        return implode(' ', $parts);
    }
}
