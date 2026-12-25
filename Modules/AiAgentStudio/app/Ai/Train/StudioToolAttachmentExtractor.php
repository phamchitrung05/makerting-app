<?php

namespace Modules\AiAgentStudio\Ai\Train;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Trích xuất ảnh/tệp đính kèm từ `toolTraces` trong
 * Phòng Train (`order.render_quote_image`, `media.generate_image`,
 * `media.attach_library_image`) để gửi thật ra kênh Zalo/Messenger.
 * =====================================================================
 */
final class StudioToolAttachmentExtractor
{
    /** @var list<string> */
    private const AUTO_ATTACH_TOOLS = [
        'media.generate_image',
        'media.attach_library_image',
        'order.render_quote_image',
    ];

    /**
     * @param  list<array<string, mixed>>  $toolTraces
     * @return list<array<string, mixed>>
     */
    public static function extract(array $toolTraces): array
    {
        $attachments = [];
        $seenKeys = [];

        foreach ($toolTraces as $trace) {
            $toolKey = (string) ($trace['tool_key'] ?? '');
            if (! in_array($toolKey, self::AUTO_ATTACH_TOOLS, true) || ($trace['status'] ?? '') !== 'ok') {
                continue;
            }

            $decoded = is_array($trace['result_data'] ?? null)
                ? $trace['result_data']
                : json_decode((string) ($trace['result_preview'] ?? ''), true);

            if (! is_array($decoded) || (array_key_exists('ok', $decoded) && $decoded['ok'] === false)) {
                continue;
            }

            $candidates = (is_array($decoded['attachments'] ?? null) && $decoded['attachments'] !== [])
                ? $decoded['attachments']
                : [$decoded];

            foreach ($candidates as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $url = trim((string) ($item['url'] ?? ''));
                $assetId = isset($item['media_asset_id']) ? (int) $item['media_asset_id'] : null;
                if ($url === '' && ! $assetId) {
                    continue;
                }

                $dedupeKey = $assetId ? "asset:{$assetId}" : "url:{$url}";
                if (isset($seenKeys[$dedupeKey])) {
                    continue;
                }
                $seenKeys[$dedupeKey] = true;

                $mime = (string) ($item['mime'] ?? 'image/png');
                $type = (string) ($item['type'] ?? (str_starts_with($mime, 'image/') ? 'image' : 'file'));

                $attachments[] = array_filter([
                    'type'           => $type,
                    'media_asset_id' => $assetId ?: null,
                    'url'            => $url !== '' ? $url : null,
                    'name'           => trim((string) ($item['name'] ?? $item['title'] ?? '')) ?: null,
                    'mime'           => $mime !== '' ? $mime : null,
                ], static fn ($v): bool => $v !== null);
            }
        }

        return $attachments;
    }
}
