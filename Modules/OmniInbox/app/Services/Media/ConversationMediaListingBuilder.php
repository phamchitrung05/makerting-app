<?php

namespace Modules\OmniInbox\Services\Media;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Models\MediaAssetUsage;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ tổng hợp danh sách Media & chuẩn hóa `MediaAsset`
 * cho Tab Media trong một cuộc hội thoại (`ConversationMediaListingBuilder`),
 * tách khỏi `ConversationMediaService`.
 * =====================================================================
 */
class ConversationMediaListingBuilder
{
    public const SLOT_MAP = [
        'ai_design' => 'inbox_conversation.ai_design',
        'sent'      => 'inbox_conversation.sent',
        'customer'  => 'inbox_conversation.customer',
    ];

    public const ORIGIN_LABELS = [
        'ai'       => 'AI thiết kế',
        'staff'    => 'Nhân viên',
        'customer' => 'Khách gửi',
    ];

    public function __construct(
        protected readonly InboundMediaDownloader $downloader,
    ) {}

    /**
     * CHỨC NĂNG: Tổng hợp toàn bộ ảnh & media thuộc cuộc hội thoại (AI thiết kế,
     * nhân viên gửi, khách gửi), loại trùng và lọc bỏ sticker.
     *
     * @return array{items: list<array<string, mixed>>, counts: array<string, int>}
     */
    public function build(InboxConversation $conversation): array
    {
        $itemsByKey = [];
        $assetIdToKey = [];
        $sentAssetIds = [];

        // 1. Đọc từ bảng đa hình `media_asset_usages`.
        if (class_exists(MediaAssetUsage::class)) {
            $usages = MediaAssetUsage::query()
                ->where('linkable_type', $conversation->getMorphClass())
                ->where('linkable_id', $conversation->getKey())
                ->whereIn('slot', array_values(self::SLOT_MAP))
                ->with(['mediaAsset.media'])
                ->orderByDesc('id')
                ->get();

            foreach ($usages as $usage) {
                $asset = $usage->mediaAsset;
                if ($asset === null) {
                    continue;
                }

                $origin = match ($usage->slot) {
                    self::SLOT_MAP['ai_design'] => 'ai',
                    self::SLOT_MAP['customer']  => 'customer',
                    default                     => 'staff',
                };

                $key = "asset:{$asset->id}";
                if (isset($itemsByKey[$key])) {
                    if ($origin === 'ai' && $itemsByKey[$key]['origin'] === 'staff') {
                        $itemsByKey[$key]['origin'] = 'ai';
                        $itemsByKey[$key]['origin_label'] = self::ORIGIN_LABELS['ai'];
                    }
                    continue;
                }

                $itemsByKey[$key] = $this->formatAssetItem(
                    asset: $asset,
                    origin: $origin,
                    isDraft: false,
                    isSent: false,
                    messageId: null,
                    createdAt: ($usage->created_at ?? $asset->created_at)?->toIso8601String(),
                );
                $assetIdToKey[$asset->id] = $key;
            }
        }

        // 2. Quét tin nhắn trong `inbox_messages` (bỏ sticker) để nối message_id và gom ảnh khách gửi / ảnh cũ.
        $messages = InboxMessage::query()
            ->where('conversation_id', $conversation->id)
            ->orderByDesc('id')
            ->limit(300)
            ->get();

        $missingAssetIds = [];
        $pendingMessageEntries = [];

        foreach ($messages as $msg) {
            if ($msg->message_type === MessageType::Sticker->value) {
                continue;
            }

            $attachments = is_array($msg->attachments_json) ? $msg->attachments_json : [];
            if ($attachments === []) {
                continue;
            }

            $msgOrigin = match (true) {
                $msg->direction === MessageDirection::Inbound->value => 'customer',
                $msg->sender_type === MessageSenderType::AiAuto->value || $msg->ai_run_id !== null => 'ai',
                default => 'staff',
            };
            $msgTime = ($msg->sent_at ?? $msg->created_at)?->toIso8601String();

            foreach ($attachments as $att) {
                if (! is_array($att) || $this->downloader->isNonMediaAttachment($att, $msg)) {
                    continue;
                }

                $type = strtolower((string) ($att['type'] ?? 'image'));
                $assetId = isset($att['media_asset_id']) && is_numeric($att['media_asset_id'])
                    ? (int) $att['media_asset_id']
                    : null;
                $url = trim((string) ($att['saved_url'] ?? $att['url'] ?? ''));

                if ($assetId) {
                    $sentAssetIds[$assetId] = true;
                    if (isset($assetIdToKey[$assetId])) {
                        $key = $assetIdToKey[$assetId];
                        $itemsByKey[$key]['is_sent'] = true;
                        $itemsByKey[$key]['message_id'] ??= $msg->id;
                        if ($msgTime) {
                            $itemsByKey[$key]['created_at'] = $msgTime;
                        }
                        if ($msgOrigin === 'ai') {
                            $itemsByKey[$key]['origin'] = 'ai';
                            $itemsByKey[$key]['origin_label'] = self::ORIGIN_LABELS['ai'];
                        }
                    } else {
                        $missingAssetIds[$assetId] = true;
                        $pendingMessageEntries[] = [
                            'asset_id'   => $assetId,
                            'origin'     => $msgOrigin,
                            'message_id' => $msg->id,
                            'created_at' => $msgTime,
                            'fallback'   => $att,
                        ];
                    }
                    continue;
                }

                if ($url === '') {
                    continue;
                }

                $urlHash = substr(sha1($url), 0, 12);
                $key = "msg:{$msg->id}:{$urlHash}";
                if (isset($itemsByKey[$key])) {
                    continue;
                }

                $itemsByKey[$key] = [
                    'key'            => $key,
                    'media_asset_id' => null,
                    'url'            => $url,
                    'thumb_url'      => $url,
                    'name'           => trim((string) ($att['name'] ?? '')) ?: ($msgOrigin === 'customer' ? 'Ảnh khách gửi' : 'Tệp đính kèm'),
                    'mime'           => $att['mime'] ?? null,
                    'type'           => ($type === 'image' || $type === 'gif') ? 'image' : 'file',
                    'width'          => null,
                    'height'         => null,
                    'size'           => null,
                    'origin'         => $msgOrigin,
                    'origin_label'   => self::ORIGIN_LABELS[$msgOrigin] ?? 'Khách gửi',
                    'is_saved_media' => false,
                    'is_draft'       => false,
                    'is_sent'        => true,
                    'message_id'     => $msg->id,
                    'ai_prompt'      => null,
                    'created_at'     => $msgTime,
                ];
            }
        }

        if ($missingAssetIds !== [] && class_exists(MediaAsset::class)) {
            $loadedAssets = MediaAsset::query()
                ->with('media')
                ->whereIn('id', array_keys($missingAssetIds))
                ->get()
                ->keyBy('id');

            foreach ($pendingMessageEntries as $entry) {
                $assetId = $entry['asset_id'];
                $key = "asset:{$assetId}";
                if (isset($itemsByKey[$key])) {
                    continue;
                }

                $asset = $loadedAssets->get($assetId);
                if ($asset !== null) {
                    $itemsByKey[$key] = $this->formatAssetItem(
                        asset: $asset,
                        origin: $entry['origin'],
                        isDraft: false,
                        isSent: true,
                        messageId: $entry['message_id'],
                        createdAt: $entry['created_at'],
                    );
                    $assetIdToKey[$assetId] = $key;
                } elseif (! empty($entry['fallback']['url'])) {
                    $fb = $entry['fallback'];
                    $url = trim((string) $fb['url']);
                    $itemsByKey[$key] = [
                        'key'            => $key,
                        'media_asset_id' => $assetId,
                        'url'            => $url,
                        'thumb_url'      => $url,
                        'name'           => (string) ($fb['name'] ?? "Media #{$assetId}"),
                        'mime'           => $fb['mime'] ?? null,
                        'type'           => ($fb['type'] ?? 'image') === 'image' ? 'image' : 'file',
                        'width'          => null,
                        'height'         => null,
                        'size'           => null,
                        'origin'         => $entry['origin'],
                        'origin_label'   => self::ORIGIN_LABELS[$entry['origin']] ?? 'Media',
                        'is_saved_media' => false,
                        'is_draft'       => false,
                        'is_sent'        => true,
                        'message_id'     => $entry['message_id'],
                        'ai_prompt'      => null,
                        'created_at'     => $entry['created_at'],
                    ];
                }
            }
        }

        // 3. Quét ảnh trong bản nháp AI đang chờ duyệt (`pending_ai_draft_meta_json`).
        $draftMeta = is_array($conversation->pending_ai_draft_meta_json)
            ? $conversation->pending_ai_draft_meta_json
            : [];
        $draftAttachments = is_array($draftMeta['attachments'] ?? null) ? $draftMeta['attachments'] : [];
        $draftAt = isset($draftMeta['generated_at']) ? (string) $draftMeta['generated_at'] : null;

        foreach ($draftAttachments as $idx => $att) {
            if (! is_array($att)) {
                continue;
            }
            $assetId = isset($att['media_asset_id']) && is_numeric($att['media_asset_id'])
                ? (int) $att['media_asset_id']
                : null;
            if ($assetId && isset($assetIdToKey[$assetId])) {
                $key = $assetIdToKey[$assetId];
                if (empty($sentAssetIds[$assetId])) {
                    $itemsByKey[$key]['is_draft'] = true;
                }
                continue;
            }
            if ($assetId && class_exists(MediaAsset::class)) {
                $asset = MediaAsset::query()->with('media')->find($assetId);
                if ($asset !== null) {
                    $key = "asset:{$asset->id}";
                    $itemsByKey[$key] = $this->formatAssetItem(
                        asset: $asset,
                        origin: 'ai',
                        isDraft: empty($sentAssetIds[$assetId]),
                        isSent: ! empty($sentAssetIds[$assetId]),
                        messageId: null,
                        createdAt: $draftAt ?? $asset->created_at?->toIso8601String(),
                    );
                    $assetIdToKey[$asset->id] = $key;
                    continue;
                }
            }

            $url = trim((string) ($att['url'] ?? ''));
            if ($url !== '') {
                $key = 'draft:' . $idx . ':' . substr(sha1($url), 0, 10);
                $itemsByKey[$key] = [
                    'key'            => $key,
                    'media_asset_id' => $assetId,
                    'url'            => $url,
                    'thumb_url'      => $url,
                    'name'           => (string) ($att['name'] ?? 'Ảnh AI thiết kế (nháp)'),
                    'mime'           => $att['mime'] ?? 'image/png',
                    'type'           => ($att['type'] ?? 'image') === 'image' ? 'image' : 'file',
                    'width'          => null,
                    'height'         => null,
                    'size'           => null,
                    'origin'         => 'ai',
                    'origin_label'   => self::ORIGIN_LABELS['ai'],
                    'is_saved_media' => false,
                    'is_draft'       => true,
                    'is_sent'        => false,
                    'message_id'     => null,
                    'ai_prompt'      => null,
                    'created_at'     => $draftAt,
                ];
            }
        }

        $items = array_values($itemsByKey);
        usort($items, static function (array $a, array $b): int {
            $ta = ! empty($a['created_at']) ? strtotime((string) $a['created_at']) : 0;
            $tb = ! empty($b['created_at']) ? strtotime((string) $b['created_at']) : 0;

            return $tb <=> $ta;
        });

        $counts = [
            'all'      => count($items),
            'ai'       => 0,
            'staff'    => 0,
            'customer' => 0,
        ];
        foreach ($items as $item) {
            $orig = $item['origin'] ?? 'staff';
            if (isset($counts[$orig])) {
                $counts[$orig]++;
            }
        }

        return [
            'items'  => $items,
            'counts' => $counts,
        ];
    }

    /**
     * CHỨC NĂNG: Chuyển đổi 1 `MediaAsset` thành item hiển thị đồng nhất cho Tab Media.
     *
     * @return array<string, mixed>
     */
    public function formatAssetItem(
        MediaAsset $asset,
        string $origin,
        bool $isDraft,
        bool $isSent,
        ?int $messageId,
        ?string $createdAt,
    ): array {
        $dto = MediaItemDto::fromModel($asset);
        $mediaFile = $asset->mediaFile();
        $aiMeta = $mediaFile?->getCustomProperty('ai_generation');
        $aiPrompt = is_array($aiMeta) ? ($aiMeta['prompt'] ?? $aiMeta['revised_prompt'] ?? null) : null;

        $isPrivate = $dto->visibility === MediaAsset::VISIBILITY_PRIVATE;
        $fallbackStreamUrl = "/api/v1/admin/media/assets/{$dto->id}/stream";
        if ($isPrivate && ! $dto->url && Route::has('api.media.assets.share-stream')) {
            $privateUrl = URL::temporarySignedRoute(
                'api.media.assets.share-stream',
                now()->addMinutes(60),
                ['asset' => $dto->id],
                absolute: false,
            );
        } else {
            $privateUrl = $fallbackStreamUrl;
        }
        $resolvedUrl = $dto->url ?: ($isPrivate ? $privateUrl : null);
        $thumbUrl = $dto->conversions['thumb'] ?? $resolvedUrl;

        return [
            'key'            => "asset:{$dto->id}",
            'media_asset_id' => $dto->id,
            'url'            => $resolvedUrl,
            'thumb_url'      => $thumbUrl,
            'name'           => $dto->title,
            'mime'           => $dto->mime,
            'type'           => $dto->kind === MediaAsset::KIND_IMAGE ? 'image' : 'file',
            'width'          => $dto->width,
            'height'         => $dto->height,
            'size'           => $dto->size,
            'origin'         => $origin,
            'origin_label'   => self::ORIGIN_LABELS[$origin] ?? 'Media',
            'is_saved_media' => true,
            'is_draft'       => $isDraft,
            'is_sent'        => $isSent,
            'message_id'     => $messageId,
            'ai_prompt'      => is_string($aiPrompt) && trim($aiPrompt) !== '' ? trim($aiPrompt) : null,
            'created_at'     => $createdAt ?? $dto->createdAt,
        ];
    }
}
