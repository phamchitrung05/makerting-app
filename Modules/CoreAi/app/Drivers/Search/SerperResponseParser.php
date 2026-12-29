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

    /**
     * Nhận diện lỗi HTTP 400 của gói Serper Free khi từ khóa có tổ hợp toán tử `site:` / `-term`.
     */
    public function isFreeTierQueryPatternError(int $status, string $errorMessage): bool
    {
        return $status === 400
            && (bool) preg_match('/query\s+pattern\s+not\s+allowed/i', $errorMessage);
    }

    /**
     * Tạo truy vấn rút gọn tương thích gói Serper Free (bỏ toán tử `site:` / `-term`,
     * đổi domain ưu tiên thành từ khóa tự nhiên ngắn gọn).
     */
    public function buildFreeTierFallbackQuery(string $rawQuery, ?string $siteFilter = null): string
    {
        // Xóa mọi toán tử site:, -"cụm từ", -từ nếu caller đã nhúng sẵn
        $clean = preg_replace('/\bsite:\S+/iu', ' ', $rawQuery) ?? $rawQuery;
        $clean = preg_replace('/-"[^"]+"/u', ' ', $clean) ?? $clean;
        $clean = preg_replace('/(?:^|\s)-\S+/u', ' ', $clean) ?? $clean;
        $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? '');

        // Cắt gọn tối đa 10 từ đầu tiên để tránh quá dài khiến kết quả loãng
        $words = preg_split('/\s+/u', $clean) ?: [];
        $compact = implode(' ', array_slice($words, 0, 10));

        $siteKeyword = $this->siteFilterToKeyword($siteFilter);
        if ($siteKeyword !== null && ! str_contains(mb_strtolower($compact, 'UTF-8'), $siteKeyword)) {
            $compact = trim($compact . ' ' . $siteKeyword);
        }

        return mb_substr(trim($compact), 0, 110);
    }

    /**
     * Lọc & ưu tiên lại danh sách ảnh ở PHP khi chạy chế độ fallback gói Serper Free:
     * 1) Loại bỏ ảnh có tiêu đề chứa từ khóa loại trừ (`mockup`, `bottle`, `3d`...).
     * 2) Đẩy các ảnh thuộc nguồn ưu tiên (vd `pinterest.com` / `pinimg.com`) lên đầu danh sách.
     *
     * @param  list<AiImageSearchItemDto>  $items
     * @param  list<string>  $excludeTerms
     * @return list<AiImageSearchItemDto>
     */
    public function refineFallbackImageItems(
        array $items,
        ?string $siteFilter,
        array $excludeTerms,
        int $limit,
    ): array {
        $normalizedExcludes = array_values(array_filter(array_map(
            static fn ($t): string => mb_strtolower(ltrim(trim((string) $t), '-'), 'UTF-8'),
            $excludeTerms,
        )));

        $filtered = array_values(array_filter($items, static function (AiImageSearchItemDto $item) use ($normalizedExcludes): bool {
            if ($normalizedExcludes === []) {
                return true;
            }
            $titleLow = mb_strtolower($item->title, 'UTF-8');
            foreach ($normalizedExcludes as $term) {
                if ($term !== '' && str_contains($titleLow, $term)) {
                    return false;
                }
            }

            return true;
        }));

        // Nếu lọc quá chặt làm rỗng kết quả thì giữ nguyên tập ban đầu
        if ($filtered === []) {
            $filtered = $items;
        }

        $siteKeyword = $this->siteFilterToKeyword($siteFilter);
        if ($siteKeyword !== null) {
            usort($filtered, static function (AiImageSearchItemDto $a, AiImageSearchItemDto $b) use ($siteKeyword): int {
                $aMatch = self::matchesPreferredSource($a, $siteKeyword) ? 1 : 0;
                $bMatch = self::matchesPreferredSource($b, $siteKeyword) ? 1 : 0;
                if ($aMatch !== $bMatch) {
                    return $bMatch <=> $aMatch;
                }

                return $a->position <=> $b->position;
            });
        }

        return array_slice($filtered, 0, max(1, $limit));
    }

    private function siteFilterToKeyword(?string $siteFilter): ?string
    {
        if ($siteFilter === null) {
            return null;
        }
        $clean = strtolower(trim((string) (preg_replace('#^https?://#i', '', $siteFilter) ?? '')));
        $clean = ltrim(trim($clean, '/'), 'www.');
        if ($clean === '') {
            return null;
        }

        $root = explode('.', $clean)[0] ?? '';

        return $root !== '' ? $root : null;
    }

    private static function matchesPreferredSource(AiImageSearchItemDto $item, string $siteKeyword): bool
    {
        $hay = strtolower($item->domain . ' ' . $item->sourceLink . ' ' . $item->imageUrl . ' ' . $item->source);
        if (str_contains($hay, $siteKeyword)) {
            return true;
        }

        return $siteKeyword === 'pinterest' && str_contains($hay, 'pinimg.com');
    }
}
