<?php

namespace Modules\OmniInbox\Services\Vision;

use Illuminate\Support\Collection;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ lọc ảnh hợp lệ & đánh dấu bỏ qua chùm album outbound
 * cho `InboundImageVisionService` (`VisionBulkAlbumFilter`).
 * =====================================================================
 */
class VisionBulkAlbumFilter
{
    /**
     * CHỨC NĂNG: Gom các ảnh outbound liên tiếp thành cụm album và đánh dấu `bulk_album` cho phần dư.
     *
     * @param  Collection<int, InboxMessage>  $messages
     */
    public function markBulkOutboundAlbumSkips(Collection $messages, int $minImages, int $gapSeconds): void
    {
        if ($minImages <= 0) {
            return;
        }

        $entries = [];
        foreach ($messages as $message) {
            if (! $message instanceof InboxMessage || $message->direction !== MessageDirection::Outbound->value) {
                continue;
            }

            $attachments = is_array($message->attachments_json) ? $message->attachments_json : [];
            if ($attachments === []) {
                continue;
            }

            $ts = ($message->sent_at ?? $message->created_at)?->getTimestamp() ?? 0;
            foreach ($attachments as $index => $att) {
                if (! is_array($att) || ! $this->isAnalyzableImageAttachment($message, $att)) {
                    continue;
                }

                $entries[] = [
                    'message'  => $message,
                    'index'    => $index,
                    'ts'       => $ts,
                    'analyzed' => trim((string) ($att['ai_vision_summary'] ?? '')) !== '',
                    'skipped'  => trim((string) ($att['ai_vision_skipped'] ?? '')) !== '',
                ];
            }
        }

        if (count($entries) < $minImages) {
            return;
        }

        $clusters = [];
        $currentCluster = [$entries[0]];
        for ($i = 1, $total = count($entries); $i < $total; $i++) {
            $gap = abs($entries[$i]['ts'] - $entries[$i - 1]['ts']);
            if ($gap <= $gapSeconds) {
                $currentCluster[] = $entries[$i];
            } else {
                $clusters[] = $currentCluster;
                $currentCluster = [$entries[$i]];
            }
        }
        $clusters[] = $currentCluster;

        $dirtyMessages = [];
        foreach ($clusters as $cluster) {
            if (count($cluster) < $minImages) {
                continue;
            }

            $hasAnalyzed = false;
            foreach ($cluster as $item) {
                if ($item['analyzed']) {
                    $hasAnalyzed = true;
                    break;
                }
            }

            $representativeKey = $hasAnalyzed ? null : (count($cluster) - 1);

            foreach ($cluster as $idxInCluster => $item) {
                if ($item['analyzed'] || $item['skipped'] || $idxInCluster === $representativeKey) {
                    continue;
                }

                /** @var InboxMessage $msg */
                $msg = $item['message'];
                $attIdx = $item['index'];
                $attachments = is_array($msg->attachments_json) ? $msg->attachments_json : [];
                if (! isset($attachments[$attIdx]) || ! is_array($attachments[$attIdx])) {
                    continue;
                }

                $attachments[$attIdx]['ai_vision_skipped'] = 'bulk_album';
                $msg->forceFill(['attachments_json' => $attachments]);
                $dirtyMessages[$msg->id] = $msg;
            }
        }

        foreach ($dirtyMessages as $msg) {
            $msg->save();
        }
    }

    /**
     * CHỨC NĂNG: Kiểm tra 1 attachment có phải ảnh thật cần đọc Vision (bỏ qua sticker, contact_card).
     *
     * @param  array<string, mixed>  $att
     */
    public function isAnalyzableImageAttachment(InboxMessage $message, array $att): bool
    {
        $type = strtolower(trim((string) ($att['type'] ?? '')));

        if (
            $type === MessageType::Sticker->value
            || ! empty($att['sticker_id'])
            || $message->message_type === MessageType::Sticker->value
        ) {
            return false;
        }

        $attUrl = strtolower(trim((string) ($att['url'] ?? '')));
        if ($type === 'contact_card' || $attUrl === 'https://zaloapp.com') {
            return false;
        }

        $isImage = $type === MessageType::Image->value
            || $type === 'gif'
            || ($type === '' && $message->message_type === MessageType::Image->value);

        if (! $isImage) {
            return false;
        }

        if (! empty($att['media_asset_id']) && is_numeric($att['media_asset_id'])) {
            return true;
        }

        return $this->extractRemoteImageUrl($att) !== null;
    }

    /**
     * CHỨC NĂNG: Trích xuất URL ảnh hợp lệ (`http://` hoặc `https://`) từ attachment.
     *
     * @param  array<string, mixed>  $att
     */
    public function extractRemoteImageUrl(array $att): ?string
    {
        foreach (['url', 'preview_url', 'thumb'] as $key) {
            $url = trim((string) ($att[$key] ?? ''));
            if ($url !== '' && preg_match('#^https?://#i', $url) === 1) {
                return $url;
            }
        }

        return null;
    }
}
