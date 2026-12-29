<?php

namespace Modules\CoreAi\Drivers\Search;

use Modules\CoreAi\DTOs\AiImageSearchItemDto;
use Modules\CoreAi\DTOs\AiWebSearchItemDto;
use Modules\CoreAi\Exceptions\AiGatewayException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ chuẩn hóa dữ liệu phản hồi & kiểm tra SSRF URL cho
 * `SerperSearchDriver` (`SerperResponseParser`).
 * =====================================================================
 */
class SerperResponseParser
{
    /**
     * @param  array<string, mixed>  $body
     * @return list<AiWebSearchItemDto>
     */
    public function parseWebItems(array $body, int $limit): array
    {
        $organic = is_array($body['organic'] ?? null) ? $body['organic'] : [];
        $items = [];

        foreach ($organic as $idx => $row) {
            if (! is_array($row)) {
                continue;
            }
            $link = trim((string) ($row['link'] ?? ''));
            $title = trim((string) ($row['title'] ?? ''));
            if ($link === '' || $title === '') {
                continue;
            }
            $host = (string) (parse_url($link, PHP_URL_HOST) ?: '');
            $items[] = new AiWebSearchItemDto(
                title: $title,
                link: $link,
                snippet: trim((string) ($row['snippet'] ?? '')),
                domain: ltrim(strtolower($host), 'www.'),
                position: (int) ($row['position'] ?? ($idx + 1)),
                date: isset($row['date']) && is_string($row['date']) ? trim($row['date']) : null,
            );
            if (count($items) >= $limit) {
                break;
            }
        }

        return $items;
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<AiImageSearchItemDto>
     */
    public function parseImageItems(array $rows, int $limit): array
    {
        $items = [];

        foreach ($rows as $idx => $row) {
            if (! is_array($row)) {
                continue;
            }
            $imageUrl = trim((string) ($row['imageUrl'] ?? $row['image'] ?? $row['thumbnailUrl'] ?? $row['thumbnail'] ?? ''));
            if ($imageUrl === '' || ! preg_match('#^https?://#i', $imageUrl)) {
                continue;
            }
            $thumbUrl = trim((string) ($row['thumbnailUrl'] ?? $row['thumbnail'] ?? $imageUrl));
            $sourceLink = trim((string) ($row['link'] ?? ''));
            $domain = trim((string) ($row['domain'] ?? ''));
            if ($domain === '' && $sourceLink !== '') {
                $domain = ltrim(strtolower((string) (parse_url($sourceLink, PHP_URL_HOST) ?: '')), 'www.');
            }

            $items[] = new AiImageSearchItemDto(
                title: trim((string) ($row['title'] ?? '')),
                imageUrl: $imageUrl,
                imageWidth: max(0, (int) ($row['imageWidth'] ?? 0)),
                imageHeight: max(0, (int) ($row['imageHeight'] ?? 0)),
                thumbnailUrl: $thumbUrl,
                thumbnailWidth: max(0, (int) ($row['thumbnailWidth'] ?? 0)),
                thumbnailHeight: max(0, (int) ($row['thumbnailHeight'] ?? 0)),
                source: trim((string) ($row['source'] ?? $domain)),
                domain: $domain,
                sourceLink: $sourceLink,
                position: (int) ($row['position'] ?? ($idx + 1)),
            );
            if (count($items) >= $limit) {
                break;
            }
        }

        return $items;
    }

    public function validatePublicImageUrl(string $rawUrl): string
    {
        $url = trim($rawUrl);
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw AiGatewayException::validation('URL ảnh đầu vào của Visual Lens không hợp lệ.');
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw AiGatewayException::validation('Visual Lens chỉ chấp nhận URL ảnh công khai http/https.');
        }

        if (in_array($host, ['localhost', '127.0.0.1', '0.0.0.0', '::1'], true)
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')) {
            throw AiGatewayException::validation('URL ảnh nội bộ không được phép gửi ra dịch vụ Visual Lens bên ngoài.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw AiGatewayException::validation('Địa chỉ IP nội bộ không được phép gửi ra dịch vụ Visual Lens bên ngoài.');
        }

        return $url;
    }
}
