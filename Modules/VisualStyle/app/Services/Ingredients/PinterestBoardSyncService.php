<?php

namespace Modules\VisualStyle\Services\Ingredients;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\VisualStyle\Drivers\Pinterest\PinterestV5ApiClient;
use Modules\VisualStyle\Drivers\Pinterest\PinterestV5OAuthClient;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Models\VisualPinterestBoard;
use Modules\VisualStyle\Models\VisualPinterestConnection;
use Modules\VisualStyle\Models\VisualReference;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ quản lý kết nối Pinterest cá nhân, ánh xạ
 * Board → Ngăn Chất liệu & đồng bộ Pin ở chế độ **0đ LLM** (`PinterestBoardSyncService`).
 * =====================================================================
 *
 * Luồng hoạt động (Task 3.2):
 * - Hoàn tất callback OAuth2 -> lưu `VisualPinterestConnection` mã hóa &
 *   đồng bộ danh sách toàn bộ Board (kể cả Secret Board).
 * - Khi phát hiện Board mới: tự động đoán ngăn chất liệu theo tên Board
 *   (vd *"Typo đẹp"* -> `typography`, *"Hoa lá cute"* -> `decoration_motif`)
 *   nhưng giữ nguyên cấu hình thủ công cho các Board đã có.
 * - Khi bấm **"Đồng bộ"** (xử lý ở `PinterestPinSyncService`): chỉ tải các Pin mới chưa có `external_source_id`,
 *   lưu kèm link Pin gốc (`https://www.pinterest.com/pin/{id}/`), chạy
 *   Python đo CIE Lab & `pHash` (0 tốn token LLM) và cập nhật `TaskCenter`.
 */
class PinterestBoardSyncService
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly PinterestV5OAuthClient $oauthClient,
        private readonly PinterestV5ApiClient $apiClient,
        private readonly PinterestPinSyncService $pinSync,
    ) {}

    /** CHỨC NĂNG: Trả kết nối Pinterest mới nhất chưa bị ngắt. */
    public function getActiveConnection(): ?VisualPinterestConnection
    {
        return VisualPinterestConnection::query()
            ->where('status', '!=', VisualPinterestConnection::STATUS_REVOKED)
            ->latest('id')
            ->first();
    }

    /**
     * CHỨC NĂNG: Kiểm tra kết nối Pinterest từ Tab Cài đặt (giống `testGoogleDrive` của `Media`).
     * Hỗ trợ kiểm tra trên cả dữ liệu nháp chưa bấm Lưu (`$overrides`) ở cả 2 chế độ:
     * - `access_token`: xác thực thật tới `/v5/user_account` + `/v5/boards` và tùy chọn gắn kết nối luôn.
     * - `oauth2`      : kiểm tra cặp `App ID / App Secret` + xác thực kết nối OAuth hiện hành (nếu đã ủy quyền).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function testSettingsConnection(array $overrides = [], bool $persistTokenConnection = false, ?int $userId = null): array
    {
        $cfg = $this->oauthClient->resolveRuntimeConfig($overrides);

        if ($cfg['auth_mode'] === 'access_token') {
            if ($cfg['access_token'] === '') {
                return [
                    'ok'      => false,
                    'mode'    => 'access_token',
                    'message' => 'Chưa nhập Pinterest Personal Access Token.',
                ];
            }

            try {
                $account = $this->apiClient->getAccount($cfg['access_token']);
                $boardSample = $this->apiClient->listBoards($cfg['access_token'], null, 50);
                $boardsCount = count($boardSample['items']);

                if ($persistTokenConnection) {
                    $conn = VisualPinterestConnection::query()->updateOrCreate(
                        ['pinterest_user_id' => $account['pinterest_user_id']],
                        [
                            'username'               => $account['username'],
                            'account_name'           => $account['account_name'],
                            'avatar_url'             => $account['avatar_url'],
                            'access_token_encrypted' => $cfg['access_token'],
                            'scopes_json'            => $cfg['scopes'],
                            'status'                 => VisualPinterestConnection::STATUS_ACTIVE,
                            'connected_by'           => $userId,
                        ],
                    );
                    $boardsCount = $this->syncBoardsList($conn)->count();
                }

                return [
                    'ok'           => true,
                    'mode'         => 'access_token',
                    'connected'    => true,
                    'message'      => 'Kết nối Pinterest API v5 thành công qua Access Token.',
                    'account'      => [
                        'pinterest_user_id' => $account['pinterest_user_id'],
                        'username'          => $account['username'],
                        'account_name'      => $account['account_name'],
                        'avatar_url'        => $account['avatar_url'],
                    ],
                    'boards_count' => $boardsCount,
                ];
            } catch (\Throwable $e) {
                return [
                    'ok'      => false,
                    'mode'    => 'access_token',
                    'message' => 'Kiểm tra Access Token thất bại: ' . $e->getMessage(),
                ];
            }
        }

        // Chế độ OAuth 2.0
        if ($cfg['app_id'] === '' || $cfg['app_secret'] === '') {
            return [
                'ok'      => false,
                'mode'    => 'oauth2',
                'message' => 'Thiếu Pinterest App ID hoặc App Secret cho chế độ OAuth 2.0.',
            ];
        }

        $activeConn = $this->getActiveConnection();
        if ($activeConn !== null) {
            try {
                $token = $this->oauthClient->ensureValidAccessToken($activeConn);
                $account = $this->apiClient->getAccount($token);

                return [
                    'ok'           => true,
                    'mode'         => 'oauth2',
                    'connected'    => true,
                    'message'      => 'Kết nối OAuth 2.0 Pinterest đang hoạt động tốt.',
                    'account'      => [
                        'pinterest_user_id' => $account['pinterest_user_id'],
                        'username'          => $account['username'],
                        'account_name'      => $account['account_name'],
                        'avatar_url'        => $account['avatar_url'],
                    ],
                    'boards_count' => $activeConn->boards()->count(),
                ];
            } catch (\Throwable $e) {
                return [
                    'ok'      => false,
                    'mode'    => 'oauth2',
                    'message' => 'Tài khoản OAuth đã liên kết gặp lỗi xác thực: ' . $e->getMessage(),
                ];
            }
        }

        return [
            'ok'           => true,
            'mode'         => 'oauth2',
            'connected'    => false,
            'redirect_uri' => $cfg['redirect_uri'],
            'message'      => 'Cấu hình App ID & App Secret hợp lệ. Hãy lưu cấu hình rồi bấm "Kết nối OAuth 2.0 với Pinterest" để ủy quyền tài khoản.',
        ];
    }

    /**
     * CHỨC NĂNG: Hoàn tất callback OAuth2 Pinterest v5 — đổi token, lấy hồ sơ
     * tài khoản và đồng bộ danh sách Board lần đầu.
     *
     * @return array{
     *   connection: VisualPinterestConnection,
     *   boards: Collection<int, VisualPinterestBoard>,
     *   return_path: string
     * }
     */
    public function completeOAuthCallback(string $code, string $state): array
    {
        $stateData = $this->oauthClient->consumeState($state);
        $tokenPayload = $this->oauthClient->exchangeCode($code);
        $account = $this->apiClient->getAccount($tokenPayload['access_token']);

        $connection = VisualPinterestConnection::query()->updateOrCreate(
            ['pinterest_user_id' => $account['pinterest_user_id']],
            [
                'username'                 => $account['username'],
                'account_name'             => $account['account_name'],
                'avatar_url'               => $account['avatar_url'],
                'access_token_encrypted'   => $tokenPayload['access_token'],
                'refresh_token_encrypted'  => $tokenPayload['refresh_token'],
                'token_expires_at'         => $tokenPayload['expires_in']
                    ? now()->addSeconds($tokenPayload['expires_in'])
                    : null,
                'refresh_token_expires_at' => $tokenPayload['refresh_token_expires_in']
                    ? now()->addSeconds($tokenPayload['refresh_token_expires_in'])
                    : null,
                'scopes_json'              => $tokenPayload['scopes'],
                'status'                   => VisualPinterestConnection::STATUS_ACTIVE,
                'connected_by'             => $stateData['user_id'],
            ],
        );

        $boards = $this->syncBoardsList($connection);

        return [
            'connection'  => $connection->fresh(),
            'boards'      => $boards,
            'return_path' => $stateData['return_path'],
        ];
    }

    /** CHỨC NĂNG: Ngắt kết nối Pinterest và xóa token đã lưu. */
    public function disconnect(VisualPinterestConnection $connection): VisualPinterestConnection
    {
        $connection->update([
            'status'                  => VisualPinterestConnection::STATUS_REVOKED,
            'access_token_encrypted'  => '',
            'refresh_token_encrypted' => null,
        ]);

        return $connection->fresh() ?? $connection;
    }

    /**
     * CHỨC NĂNG: Đồng bộ danh sách toàn bộ Board từ Pinterest API v5 (`GET /v5/boards`).
     *
     * @return Collection<int, VisualPinterestBoard>
     */
    public function syncBoardsList(VisualPinterestConnection $connection): Collection
    {
        $cfg = $this->oauthClient->resolveRuntimeConfig();
        $includeSecret = $cfg['include_secret_boards'];
        $accessToken = $this->oauthClient->ensureValidAccessToken($connection);
        $bookmark = null;
        $pages = 0;

        do {
            $page = $this->apiClient->listBoards($accessToken, $bookmark, 100);
            foreach ($page['items'] as $boardData) {
                if (! $includeSecret && in_array($boardData['privacy'], ['SECRET', 'PROTECTED'], true)) {
                    continue;
                }
                $existing = VisualPinterestBoard::query()
                    ->where('connection_id', $connection->id)
                    ->where('external_board_id', $boardData['external_board_id'])
                    ->first();

                if ($existing !== null) {
                    $existing->update([
                        'name'            => $boardData['name'],
                        'description'     => $boardData['description'],
                        'privacy'         => $boardData['privacy'],
                        'pin_count'       => $boardData['pin_count'],
                        'cover_image_url' => $boardData['cover_image_url'],
                    ]);
                } else {
                    $guessedCategory = $this->guessCategoryFromBoardName(
                        $boardData['name'] . ' ' . ($boardData['description'] ?? ''),
                    );

                    VisualPinterestBoard::query()->create([
                        'connection_id'     => $connection->id,
                        'external_board_id' => $boardData['external_board_id'],
                        'name'              => $boardData['name'],
                        'description'       => $boardData['description'],
                        'privacy'           => $boardData['privacy'],
                        'pin_count'         => $boardData['pin_count'],
                        'cover_image_url'   => $boardData['cover_image_url'],
                        'mapped_category'   => $guessedCategory->value,
                        'default_role'      => $guessedCategory->defaultRole()->value,
                        'auto_sync'         => false,
                    ]);
                }
            }

            $bookmark = $page['bookmark'];
            $pages++;
        } while ($bookmark !== null && $pages < 10);

        $connection->update(['last_synced_at' => now()]);

        return $connection->boards()->withCount('references')->get();
    }

    /**
     * CHỨC NĂNG: Cập nhật cấu hình ánh xạ Board → Ngăn Chất liệu & Vai trò DNA.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateBoardMapping(VisualPinterestBoard $board, array $data): VisualPinterestBoard
    {
        $patch = [];

        if (isset($data['mapped_category'])) {
            $cat = VisualIngredientCategory::tryFrom((string) $data['mapped_category'])
                ?? throw new InvalidArgumentException('Ngăn chất liệu ánh xạ không hợp lệ.');
            $patch['mapped_category'] = $cat->value;
            if (! isset($data['default_role'])) {
                $patch['default_role'] = $cat->defaultRole()->value;
            }
        }

        if (isset($data['default_role'])) {
            $role = VisualReferenceRole::tryFrom((string) $data['default_role'])
                ?? throw new InvalidArgumentException('Vai trò học DNA mặc định không hợp lệ.');
            $patch['default_role'] = $role->value;
        }

        if (array_key_exists('auto_sync', $data)) {
            $patch['auto_sync'] = (bool) $data['auto_sync'];
        }

        if ($patch !== []) {
            $board->update($patch);
        }

        return $board->fresh() ?? $board;
    }

    /**
     * CHỨC NĂNG: Duyệt trực tiếp danh sách Pin của 1 Board trên khu vực "Pinterest của tôi",
     * kèm cờ `already_saved`, `existing_reference_id` và `pin_url` mở Pin gốc.
     *
     * @return array{board: VisualPinterestBoard, items: list<array<string, mixed>>, bookmark: ?string}
     */
    public function browseBoardPins(
        VisualPinterestBoard $board,
        ?string $bookmark = null,
        int $pageSize = 30,
    ): array {
        $connection = $board->connection;
        if ($connection === null) {
            throw new RuntimeException('Board Pinterest không có kết nối tài khoản hợp lệ.');
        }

        $accessToken = $this->oauthClient->ensureValidAccessToken($connection);
        $page = $this->apiClient->listBoardPins($accessToken, $board->external_board_id, $bookmark, $pageSize);

        $extIds = array_values(array_filter(array_column($page['items'], 'external_source_id')));
        $existingMap = $extIds !== []
            ? VisualReference::query()
                ->where('status', '!=', VisualReference::STATUS_REVOKED)
                ->whereIn('external_source_id', $extIds)
                ->pluck('id', 'external_source_id')
                ->all()
            : [];

        $items = [];
        foreach ($page['items'] as $pin) {
            $extId = (string) $pin['external_source_id'];
            $existingId = isset($existingMap[$extId]) ? (int) $existingMap[$extId] : null;
            $pin['already_saved'] = $existingId !== null;
            $pin['existing_reference_id'] = $existingId;
            $pin['mapped_category'] = $board->mapped_category;
            $items[] = $pin;
        }

        return [
            'board'    => $board,
            'items'    => $items,
            'bookmark' => $page['bookmark'],
        ];
    }

    /** CHỨC NĂNG: Tạo tiến trình và xếp hàng đồng bộ Pin, chuyển tiếp sang `PinterestPinSyncService`. */
    public function dispatchBoardSync(VisualPinterestBoard $board, ?int $maxPins = null, ?int $userId = null): SystemTaskRun
    {
        return $this->pinSync->dispatchBoardSync($board, $maxPins, $userId);
    }

    /**
     * CHỨC NĂNG: Thực thi đồng bộ Pin mới, chuyển tiếp sang `PinterestPinSyncService`.
     *
     * @return array<string, mixed>
     */
    public function syncBoardPins(
        VisualPinterestBoard $board,
        ?string $taskRunId = null,
        ?int $maxPins = null,
        ?int $userId = null,
    ): array {
        return $this->pinSync->syncBoardPins($board, $taskRunId, $maxPins, $userId);
    }

    /** CHỨC NĂNG: Đoán ngăn chất liệu theo từ khóa trong tên và mô tả Board. */
    private function guessCategoryFromBoardName(string $text): VisualIngredientCategory
    {
        $low = mb_strtolower($text, 'UTF-8');

        if (preg_match('/(typo|font|lettering|chữ|thư pháp|calligraphy|script)/iu', $low) === 1) {
            return VisualIngredientCategory::Typography;
        }
        if (preg_match('/(layout|frame|border|badge|bố cục|khung|nhãn|sticker|label)/iu', $low) === 1) {
            return VisualIngredientCategory::LayoutFrame;
        }
        if (preg_match('/(texture|giấy|kraft)/iu', $low) === 1) {
            return VisualIngredientCategory::BackgroundTexture;
        }
        if (preg_match('/(palette|swatch|colou?r scheme|bảng màu|phối màu|tông màu|hòa sắc|hoà sắc)/iu', $low) === 1) {
            return VisualIngredientCategory::ColorPalette;
        }
        if (preg_match('/(background|nền|pattern|màu nước|watercolor)/iu', $low) === 1) {
            return VisualIngredientCategory::BackgroundTexture;
        }
        if (preg_match('/\b(màu|colou?rs?)\b/iu', $low) === 1) {
            return VisualIngredientCategory::ColorPalette;
        }

        return VisualIngredientCategory::DecorationMotif;
    }
}
