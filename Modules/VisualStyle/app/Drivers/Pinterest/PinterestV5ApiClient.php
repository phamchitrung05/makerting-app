<?php

namespace Modules\VisualStyle\Drivers\Pinterest;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: REST Client gọi Pinterest API v5 (`PinterestV5ApiClient`).
 * =====================================================================
 *
 * Chuẩn hóa 3 endpoint đọc tài khoản & kho Pin cá nhân của chủ xưởng:
 * - `getAccount()`    : `GET /v5/user_account`
 * - `listBoards()`    : `GET /v5/boards` (đọc cả PUBLIC, PROTECTED & SECRET)
 * - `listBoardPins()` : `GET /v5/boards/{board_id}/pins` (ưu tiên ảnh gốc
 *   `originals` -> `1200x` -> `600x` và gắn link Pin gốc `pinterest.com/pin/{id}/`)
 */
class PinterestV5ApiClient
{
    /**
     * CHỨC NĂNG: Đọc thông tin hồ sơ Pinterest đang kết nối (`GET /v5/user_account`).
     *
     * @return array{
     *   pinterest_user_id: string,
     *   username: ?string,
     *   account_name: ?string,
     *   avatar_url: ?string,
     *   raw: array<string, mixed>
     * }
     */
    public function getAccount(string $accessToken): array
    {
        $body = $this->getJson($accessToken, '/user_account');

        $username = isset($body['username']) && trim((string) $body['username']) !== ''
            ? trim((string) $body['username'])
            : null;
        $userId = isset($body['id']) && trim((string) $body['id']) !== ''
            ? trim((string) $body['id'])
            : ($username ?? '');

        if ($userId === '') {
            throw new RuntimeException('Phản hồi /v5/user_account từ Pinterest không chứa định danh tài khoản.');
        }

        $accountName = trim((string) ($body['business_name'] ?? $body['full_name'] ?? $username ?? $userId));
        $avatar = isset($body['profile_image']) && trim((string) $body['profile_image']) !== ''
            ? trim((string) $body['profile_image'])
            : null;

        return [
            'pinterest_user_id' => $userId,
            'username'          => $username,
            'account_name'      => $accountName !== '' ? $accountName : null,
            'avatar_url'        => $avatar,
            'raw'               => $body,
        ];
    }

    /**
     * CHỨC NĂNG: Lấy 1 trang danh sách Board cá nhân (`GET /v5/boards`).
     *
     * @return array{items: list<array<string, mixed>>, bookmark: ?string}
     */
    public function listBoards(string $accessToken, ?string $bookmark = null, int $pageSize = 100): array
    {
        $query = ['page_size' => max(1, min(250, $pageSize))];
        if ($bookmark !== null && trim($bookmark) !== '') {
            $query['bookmark'] = trim($bookmark);
        }

        $body = $this->getJson($accessToken, '/boards', $query);
        $rawItems = is_array($body['items'] ?? null) ? $body['items'] : [];
        $items = [];

        foreach ($rawItems as $row) {
            if (! is_array($row) || empty($row['id'])) {
                continue;
            }
            $media = is_array($row['media'] ?? null) ? $row['media'] : [];
            $thumbs = is_array($media['pin_thumbnail_urls'] ?? null) ? $media['pin_thumbnail_urls'] : [];
            $coverUrl = trim((string) ($media['image_cover_url'] ?? ($thumbs[0] ?? '')));

            $items[] = [
                'external_board_id' => trim((string) $row['id']),
                'name'              => trim((string) ($row['name'] ?? 'Untitled Board')),
                'description'       => isset($row['description']) && trim((string) $row['description']) !== ''
                    ? trim((string) $row['description'])
                    : null,
                'privacy'           => strtoupper(trim((string) ($row['privacy'] ?? 'PUBLIC'))) ?: 'PUBLIC',
                'pin_count'         => max(0, (int) ($row['pin_count'] ?? 0)),
                'cover_image_url'   => $coverUrl !== '' ? $coverUrl : null,
            ];
        }

        $nextBookmark = isset($body['bookmark']) && is_string($body['bookmark']) && trim($body['bookmark']) !== ''
            ? trim($body['bookmark'])
            : null;

        return [
            'items'    => $items,
            'bookmark' => $nextBookmark,
        ];
    }

    /**
     * CHỨC NĂNG: Lấy 1 trang danh sách Pin trong 1 Board (`GET /v5/boards/{board_id}/pins`).
     *
     * @return array{items: list<array<string, mixed>>, bookmark: ?string}
     */
    public function listBoardPins(
        string $accessToken,
        string $externalBoardId,
        ?string $bookmark = null,
        int $pageSize = 50,
    ): array {
        $cleanBoardId = urlencode(trim($externalBoardId));
        $query = ['page_size' => max(1, min(250, $pageSize))];
        if ($bookmark !== null && trim($bookmark) !== '') {
            $query['bookmark'] = trim($bookmark);
        }

        $body = $this->getJson($accessToken, "/boards/{$cleanBoardId}/pins", $query);
        $rawItems = is_array($body['items'] ?? null) ? $body['items'] : [];
        $items = [];

        foreach ($rawItems as $row) {
            if (! is_array($row) || empty($row['id'])) {
                continue;
            }
            $pinId = trim((string) $row['id']);
            [$imageUrl, $thumbUrl, $width, $height] = $this->extractBestPinImages($row);
            if ($imageUrl === '') {
                continue;
            }

            $title = trim((string) ($row['title'] ?? ''));
            $desc = trim((string) ($row['description'] ?? $row['alt_text'] ?? ''));

            $items[] = [
                'pin_id'             => $pinId,
                'external_source_id' => 'pinterest:' . $pinId,
                'title'              => $title !== '' ? $title : ($desc !== '' ? mb_substr($desc, 0, 120) : "Pinterest Pin #{$pinId}"),
                'description'        => $desc !== '' ? $desc : null,
                'image_url'          => $imageUrl,
                'thumbnail_url'      => $thumbUrl !== '' ? $thumbUrl : $imageUrl,
                'image_width'        => $width,
                'image_height'       => $height,
                'pin_url'            => "https://www.pinterest.com/pin/{$pinId}/",
                'destination_link'   => isset($row['link']) && is_string($row['link']) && trim($row['link']) !== ''
                    ? trim($row['link'])
                    : null,
                'dominant_color'     => isset($row['dominant_color']) && is_string($row['dominant_color'])
                    ? strtoupper(trim($row['dominant_color']))
                    : null,
            ];
        }

        $nextBookmark = isset($body['bookmark']) && is_string($body['bookmark']) && trim($body['bookmark']) !== ''
            ? trim($body['bookmark'])
            : null;

        return [
            'items'    => $items,
            'bookmark' => $nextBookmark,
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function getJson(string $accessToken, string $endpoint, array $query = []): array
    {
        $baseUrl = rtrim((string) config('visualstyle.pinterest.api_base_url', 'https://api.pinterest.com/v5'), '/');
        $timeout = max(5, (int) config('visualstyle.pinterest.timeout', 20));

        $response = Http::withToken($accessToken)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout($timeout)
            ->get($baseUrl . $endpoint, $query);

        $decoded = $response->json();
        $body = is_array($decoded) ? $decoded : [];

        if (! $response->successful()) {
            $err = (string) ($body['message'] ?? $body['error'] ?? ('HTTP ' . $response->status()));
            throw new RuntimeException("Pinterest API v5 lỗi ({$endpoint} · HTTP {$response->status()}): {$err}");
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $pinRow
     * @return array{0: string, 1: string, 2: int, 3: int}
     */
    private function extractBestPinImages(array $pinRow): array
    {
        $media = is_array($pinRow['media'] ?? null) ? $pinRow['media'] : [];
        $images = is_array($media['images'] ?? null) ? $media['images'] : [];

        $bestUrl = '';
        $width = 0;
        $height = 0;
        foreach (['originals', '1200x', '600x', '400x300', '150x150'] as $key) {
            $slot = $images[$key] ?? null;
            if (is_array($slot) && ! empty($slot['url'])) {
                $bestUrl = trim((string) $slot['url']);
                $width = max(0, (int) ($slot['width'] ?? 0));
                $height = max(0, (int) ($slot['height'] ?? 0));
                break;
            }
        }

        $thumbUrl = '';
        foreach (['400x300', '600x', '150x150'] as $tKey) {
            $slot = $images[$tKey] ?? null;
            if (is_array($slot) && ! empty($slot['url'])) {
                $thumbUrl = trim((string) $slot['url']);
                break;
            }
        }

        return [$bestUrl, $thumbUrl ?: $bestUrl, $width, $height];
    }
}
