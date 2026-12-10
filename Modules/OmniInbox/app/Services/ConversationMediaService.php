<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Models\MediaAssetUsage;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use RuntimeException;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản lý Media đa hình và tổng hợp tài nguyên ảnh của
 * từng cuộc hội thoại (`ConversationMediaService`).
 * =====================================================================
 *
 * Kết nối `InboxConversation` với bảng `media_asset_usages` (`HasMediaSlots`)
 * qua 3 slot: `ai_design`, `sent`, `customer`; đồng thời tổng hợp thêm các ảnh
 * trong lịch sử `inbox_messages` (chiều khách gửi/nhân viên/AI, lọc bỏ sticker)
 * và bản nháp AI (`pending_ai_draft_meta_json`) cho Tab Media trên Live Chat.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - attachAsset()          : gắn `MediaAsset` vào `InboxConversation` theo slot an toàn.
 * - saveInboundAttachment(): tải ảnh CDN khách gửi về `media_assets` và gắn slot `customer`.
 * - listForConversation()  : tổng hợp & loại trùng toàn bộ media của hội thoại kèm bộ đếm theo nguồn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation`, `media_asset_id`, `slotAlias`, URL ảnh khách gửi.
 * - OUTPUT: danh sách item media chuẩn hóa + counts (`all`, `ai`, `staff`, `customer`).
 * =====================================================================
 */
class ConversationMediaService
{
    private const SLOT_MAP = [
        'ai_design' => 'inbox_conversation.ai_design',
        'sent'      => 'inbox_conversation.sent',
        'customer'  => 'inbox_conversation.customer',
    ];

    private const ORIGIN_LABELS = [
        'ai'       => 'AI thiết kế',
        'staff'    => 'Nhân viên',
        'customer' => 'Khách gửi',
    ];

    /**
     * CHỨC NĂNG: Gắn một MediaAsset vào cuộc hội thoại theo slot đa hình (`ai_design` | `sent` | `customer`).
     * INPUT: InboxConversation $conversation, int $mediaAssetId, string $slotAlias.
     * OUTPUT: bool (true nếu gắn thành công, false nếu asset không tồn tại hoặc lỗi module Media).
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
     * =====================================================================
     * CHỨC NĂNG: Tải ảnh từ tin nhắn khách gửi về thư viện `media_assets`
     * và gắn đa hình vào slot `inbox_conversation.customer`.
     * =====================================================================
     *
     * INPUT:
     * - $conversation: InboxConversation chứa tin nhắn.
     * - $messageId: int ID `InboxMessage` chiều inbound.
     * - $url: string URL ảnh gốc khách gửi.
     * - $userId: ?int ID nhân viên thao tác lưu.
     *
     * OUTPUT:
     * - array<string, mixed>: item media đã chuẩn hóa sau khi lưu.
     *
     * EXCEPTION:
     * - InvalidArgumentException / RuntimeException nếu tin nhắn không hợp lệ,
     *   URL không an toàn hoặc tải tệp thất bại.
     * =====================================================================
     *
     * @return array<string, mixed>
     */
    public function saveInboundAttachment(
        InboxConversation $conversation,
        int $messageId,
        string $url,
        ?int $userId = null,
    ): array {
        $cleanUrl = trim($url);
        $this->assertSafeExternalUrl($cleanUrl);

        /** @var ?InboxMessage $message */
        $message = InboxMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', MessageDirection::Inbound->value)
            ->find($messageId);

        if ($message === null) {
            throw new InvalidArgumentException('Không tìm thấy tin nhắn khách hàng hợp lệ trong hội thoại này.');
        }

        $attachments = is_array($message->attachments_json) ? $message->attachments_json : [];
        $matchedIndex = null;
        foreach ($attachments as $idx => $att) {
            if (is_array($att) && trim((string) ($att['url'] ?? '')) === $cleanUrl && ! $this->isNonMediaAttachment($att, $message)) {
                $matchedIndex = $idx;
                break;
            }
        }

        if ($matchedIndex === null) {
            throw new InvalidArgumentException('Không tìm thấy tệp ảnh khớp URL trong tin nhắn của khách.');
        }

        $existingAssetId = isset($attachments[$matchedIndex]['media_asset_id']) && is_numeric($attachments[$matchedIndex]['media_asset_id'])
            ? (int) $attachments[$matchedIndex]['media_asset_id']
            : null;

        if ($existingAssetId) {
            $existing = MediaAsset::query()->find($existingAssetId);
            if ($existing !== null) {
                $this->attachAsset($conversation, $existing->id, 'customer');

                return $this->formatAssetItem($existing, 'customer', false, true, $message->id, $message->sent_at?->toIso8601String());
            }
        }

        $response = Http::timeout(20)->get($cleanUrl);
        if (! $response->successful()) {
            throw new RuntimeException('Không tải được ảnh từ đường dẫn gốc của nền tảng (HTTP ' . $response->status() . ').');
        }

        $binary = $response->body();
        if ($binary === '') {
            throw new RuntimeException('Dữ liệu ảnh tải về rỗng.');
        }

        $headerMime = strtolower(trim(explode(';', (string) $response->header('Content-Type', ''))[0]));
        $ext = match ($headerMime) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif'  => 'gif',
            default      => 'png',
        };

        $customerName = trim((string) ($conversation->contact?->display_name ?? 'Khách'));
        $title = "Ảnh khách gửi - {$customerName} #{$message->id}";
        $fileName = Str::slug("khach-{$conversation->id}-{$message->id}", '-') . '.' . $ext;

        /** @var StoreGeneratedMediaAction $storeAction */
        $storeAction = app(StoreGeneratedMediaAction::class);
        $asset = $storeAction->executeContent($binary, new StoreGeneratedMediaDto(
            tmpPath: '',
            kind: MediaAsset::KIND_IMAGE,
            title: Str::limit($title, 180, ''),
            folder: 'omni-inbox/customer',
            visibility: MediaAsset::VISIBILITY_PUBLIC,
            channelGroupId: $conversation->channel?->channel_group_id,
            createdBy: $userId,
            source: 'inbox_inbound',
            meta: [
                'conversation_id' => $conversation->id,
                'message_id'      => $message->id,
                'source_url'      => $cleanUrl,
            ],
            altText: $title,
            fileName: $fileName,
            mime: str_starts_with($headerMime, 'image/') ? $headerMime : 'image/png',
            dedupe: true,
        ));

        $this->attachAsset($conversation, $asset->id, 'customer');

        $dto = MediaItemDto::fromModel($asset->fresh());
        $attachments[$matchedIndex]['media_asset_id'] = $asset->id;
        if ($dto->url) {
            $attachments[$matchedIndex]['saved_url'] = $dto->url;
        }
        $message->forceFill(['attachments_json' => $attachments])->save();

        return $this->formatAssetItem(
            asset: $asset->fresh(),
            origin: 'customer',
            isDraft: false,
            isSent: true,
            messageId: $message->id,
            createdAt: ($message->sent_at ?? $message->created_at)?->toIso8601String(),
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tổng hợp toàn bộ ảnh & media thuộc cuộc hội thoại (AI thiết kế,
     * nhân viên gửi, khách gửi), loại trùng và lọc bỏ sticker.
     * =====================================================================
     *
     * INPUT: InboxConversation $conversation.
     * OUTPUT: array{items: list<array<string, mixed>>, counts: array<string, int>}.
     *
     * @return array{items: list<array<string, mixed>>, counts: array<string, int>}
     */
    public function listForConversation(InboxConversation $conversation): array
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
                    // Ưu tiên giữ nhãn nguồn gốc 'ai' hoặc 'customer' nếu đã có slot 'sent' đính kèm lại.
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
                if (! is_array($att) || $this->isNonMediaAttachment($att, $msg)) {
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
    private function formatAssetItem(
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
        $resolvedUrl = $dto->url ?: ($isPrivate ? $fallbackStreamUrl : null);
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

    /**
     * CHỨC NĂNG: Nhận diện attachment không phải ảnh/tệp thiết kế (sticker, danh thiếp Zalo)
     * để không đưa nhầm vào Tab Ảnh/Media.
     *
     * @param  array<string, mixed>  $att
     */
    private function isNonMediaAttachment(array $att, InboxMessage $message): bool
    {
        if ($this->isStickerAttachment($att, $message)) {
            return true;
        }

        $type = strtolower(trim((string) ($att['type'] ?? '')));
        $url = strtolower(trim((string) ($att['url'] ?? '')));
        $title = trim((string) ($att['title'] ?? ''));

        return $type === 'contact_card'
            || str_contains($type, 'recommended')
            || ($url === 'https://zaloapp.com' && $title !== '');
    }

    /**
     * CHỨC NĂNG: Nhận diện attachment sticker để không đưa nhầm vào Tab Ảnh/Media.
     *
     * @param  array<string, mixed>  $att
     */
    private function isStickerAttachment(array $att, InboxMessage $message): bool
    {
        return strtolower((string) ($att['type'] ?? '')) === MessageType::Sticker->value
            || ! empty($att['sticker_id'])
            || $message->message_type === MessageType::Sticker->value;
    }

    /**
     * CHỨC NĂNG: Chặn URL không hợp lệ hoặc trỏ tới IP nội bộ (SSRF) trước khi tải ảnh khách gửi.
     */
    private function assertSafeExternalUrl(string $url): void
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException('Đường dẫn ảnh không hợp lệ (chỉ hỗ trợ HTTP/HTTPS).');
        }

        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new InvalidArgumentException('Không cho phép tải ảnh từ địa chỉ nội bộ.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $isPublic = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            if ($isPublic === false) {
                throw new InvalidArgumentException('Không cho phép tải ảnh từ dải IP nội bộ.');
            }
        }
    }
}
