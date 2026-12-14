<?php

namespace Modules\OmniInbox\Services\Media;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ tải ảnh khách gửi từ nền tảng ngoài chống SSRF &
 * lưu vào thư viện `MediaAsset` (`InboundMediaDownloader`).
 * =====================================================================
 */
class InboundMediaDownloader
{
    /**
     * CHỨC NĂNG: Tải ảnh từ URL trong tin nhắn inbound (đã kiểm tra SSRF), lưu thành `MediaAsset` và cập nhật `attachments_json`.
     *
     * @return array{asset: MediaAsset, message: InboxMessage}
     */
    public function downloadAndStore(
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
                return ['asset' => $existing, 'message' => $message];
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

        $dto = MediaItemDto::fromModel($asset->fresh());
        $attachments[$matchedIndex]['media_asset_id'] = $asset->id;
        if ($dto->url) {
            $attachments[$matchedIndex]['saved_url'] = $dto->url;
        }
        $message->forceFill(['attachments_json' => $attachments])->save();

        return ['asset' => $asset->fresh(), 'message' => $message];
    }

    /**
     * @param  array<string, mixed>  $att
     */
    public function isNonMediaAttachment(array $att, InboxMessage $message): bool
    {
        if (
            strtolower((string) ($att['type'] ?? '')) === MessageType::Sticker->value
            || ! empty($att['sticker_id'])
            || $message->message_type === MessageType::Sticker->value
        ) {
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
     * CHỨC NĂNG: Chặn URL không hợp lệ hoặc trỏ tới IP nội bộ (SSRF).
     */
    public function assertSafeExternalUrl(string $url): void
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
