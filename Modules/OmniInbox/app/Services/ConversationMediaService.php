<?php

namespace Modules\OmniInbox\Services;

use Modules\Media\Models\MediaAsset;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\Media\ConversationMediaListingBuilder;
use Modules\OmniInbox\Services\Media\InboundMediaDownloader;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Facade quản lý Media đa hình và tổng hợp tài nguyên ảnh
 * của từng cuộc hội thoại (`ConversationMediaService`).
 * =====================================================================
 *
 * Kết nối `InboxConversation` với bảng `media_asset_usages` (`HasMediaSlots`)
 * qua 3 slot: `ai_design`, `sent`, `customer`; ủy quyền tải ảnh inbound cho
 * `InboundMediaDownloader` và tổng hợp danh sách cho `ConversationMediaListingBuilder`.
 * =====================================================================
 */
class ConversationMediaService
{
    protected readonly InboundMediaDownloader $downloader;

    protected readonly ConversationMediaListingBuilder $listingBuilder;

    public function __construct(
        ?InboundMediaDownloader $downloader = null,
        ?ConversationMediaListingBuilder $listingBuilder = null,
    ) {
        $this->downloader = $downloader ?? new InboundMediaDownloader();
        $this->listingBuilder = $listingBuilder ?? new ConversationMediaListingBuilder($this->downloader);
    }

    /**
     * CHỨC NĂNG: Gắn một MediaAsset vào cuộc hội thoại theo slot đa hình (`ai_design` | `sent` | `customer`).
     */
    public function attachAsset(InboxConversation $conversation, int $mediaAssetId, string $slotAlias = 'sent'): bool
    {
        if ($mediaAssetId <= 0 || ! class_exists(MediaAsset::class)) {
            return false;
        }

        try {
            $asset = MediaAsset::query()->find($mediaAssetId);
            if ($asset === null) {
                return false;
            }

            $conversation->attachMedia($asset, $slotAlias, null, false);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * CHỨC NĂNG: Tải ảnh từ tin nhắn khách gửi về thư viện `media_assets` và gắn slot `customer`.
     *
     * @return array<string, mixed>
     */
    public function saveInboundAttachment(
        InboxConversation $conversation,
        int $messageId,
        string $url,
        ?int $userId = null,
    ): array {
        ['asset' => $asset, 'message' => $message] = $this->downloader->downloadAndStore(
            conversation: $conversation,
            messageId: $messageId,
            url: $url,
            userId: $userId,
        );

        $this->attachAsset($conversation, $asset->id, 'customer');

        return $this->listingBuilder->formatAssetItem(
            asset: $asset,
            origin: 'customer',
            isDraft: false,
            isSent: true,
            messageId: $message->id,
            createdAt: ($message->sent_at ?? $message->created_at)?->toIso8601String(),
        );
    }

    /**
     * CHỨC NĂNG: Tổng hợp toàn bộ ảnh & media thuộc cuộc hội thoại (AI thiết kế, nhân viên gửi, khách gửi).
     *
     * @return array{items: list<array<string, mixed>>, counts: array<string, int>}
     */
    public function listForConversation(InboxConversation $conversation): array
    {
        return $this->listingBuilder->build($conversation);
    }
}
