<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Settings\Services\AdminPathResolver;
use Modules\VisualStyle\Drivers\Pinterest\PinterestV5OAuthClient;
use Modules\VisualStyle\Http\Requests\SyncVisualPinterestBoardRequest;
use Modules\VisualStyle\Http\Requests\TestVisualPinterestConnectionRequest;
use Modules\VisualStyle\Http\Requests\UpdateVisualPinterestBoardRequest;
use Modules\VisualStyle\Models\VisualPinterestBoard;
use Modules\VisualStyle\Models\VisualPinterestConnection;
use Modules\VisualStyle\Services\Ingredients\PinterestBoardSyncService;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản trị Kết nối Tài khoản Pinterest cá nhân
 * (OAuth2 v5), Ánh xạ Board → Ngăn Chất liệu & Đồng bộ Pin (`< 260` dòng).
 * =====================================================================
 */
class VisualPinterestController extends Controller
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly PinterestV5OAuthClient $oauthClient,
        private readonly PinterestBoardSyncService $syncService,
        private readonly AdminPathResolver $adminPaths,
    ) {}

    /** CHỨC NĂNG: Trả trạng thái cấu hình và kết nối Pinterest. */
    public function status(): JsonResponse
    {
        $cfg = $this->oauthClient->resolveRuntimeConfig();
        $connection = $this->syncService->getActiveConnection();
        $boardsCount = $connection !== null ? $connection->boards()->count() : 0;

        return BaseResponse::success([
            'enabled'               => $cfg['enabled'],
            'auth_mode'             => $cfg['auth_mode'],
            'is_app_configured'     => $this->oauthClient->isConfigured(),
            'is_oauth_configured'   => $this->oauthClient->isOAuthAppConfigured(),
            'redirect_uri'          => $cfg['redirect_uri'],
            'connected'             => $connection !== null && $connection->status === VisualPinterestConnection::STATUS_ACTIVE,
            'connection'            => $connection ? $this->serializeConnection($connection) : null,
            'boards_count'          => $boardsCount,
        ]);
    }

    /** CHỨC NĂNG: Kiểm tra kết nối Pinterest, kể cả cấu hình chưa lưu. */
    public function testConnection(TestVisualPinterestConnectionRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $result = $this->syncService->testSettingsConnection(
            overrides: $validated,
            persistTokenConnection: (bool) ($validated['connect_token'] ?? false),
            userId: $userId,
        );

        if (! ($result['ok'] ?? false)) {
            return BaseResponse::error(
                (string) ($result['message'] ?? 'Kiểm tra kết nối Pinterest thất bại.'),
                Response::HTTP_UNPROCESSABLE_ENTITY,
                [],
                $result,
            );
        }

        return BaseResponse::success($result, (string) $result['message']);
    }

    /** CHỨC NĂNG: Tạo URL để người dùng ủy quyền Pinterest. */
    public function authorizeUrl(Request $request): JsonResponse
    {
        $returnPath = is_string($request->query('return_path')) ? $request->query('return_path') : null;
        $userId = $request->user()?->id ? (int) $request->user()->id : null;

        try {
            $payload = $this->oauthClient->issueAuthorizeUrl($userId, $returnPath);
        } catch (Throwable $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success($payload);
    }

    /** CHỨC NĂNG: Nhận kết quả ủy quyền từ Pinterest rồi chuyển về giao diện. */
    public function callback(Request $request): JsonResponse|RedirectResponse
    {
        $wantsJson = $request->expectsJson() || $request->query('format') === 'json';
        $defaultReturn = (string) config('visualstyle.pinterest.frontend_return_url', '/admin/visual-style/ingredients?tab=pinterest');

        if ($request->filled('error')) {
            $errMsg = (string) ($request->query('error_description') ?? $request->query('error'));
            if ($wantsJson) {
                return BaseResponse::error("Pinterest OAuth bị từ chối: {$errMsg}", Response::HTTP_BAD_REQUEST);
            }

            return redirect()->to($this->appendQuery($defaultReturn, ['pinterest_error' => $errMsg]));
        }

        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');

        try {
            $completed = $this->syncService->completeOAuthCallback($code, $state);
        } catch (InvalidArgumentException $e) {
            if ($wantsJson) {
                return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            return redirect()->to($this->appendQuery($defaultReturn, ['pinterest_error' => $e->getMessage()]));
        } catch (Throwable $e) {
            if ($wantsJson) {
                return BaseResponse::error($e->getMessage(), Response::HTTP_BAD_GATEWAY);
            }

            return redirect()->to($this->appendQuery($defaultReturn, ['pinterest_error' => $e->getMessage()]));
        }

        if ($wantsJson) {
            return BaseResponse::success([
                'connection'   => $this->serializeConnection($completed['connection']),
                'boards_count' => $completed['boards']->count(),
                'return_path'  => $completed['return_path'],
            ], 'Kết nối tài khoản Pinterest cá nhân thành công.');
        }

        return redirect()->to($this->appendQuery($completed['return_path'], ['pinterest_connected' => '1']));
    }

    /** CHỨC NĂNG: Ngắt kết nối Pinterest và xóa token đã lưu. */
    public function disconnect(): JsonResponse
    {
        $connection = $this->syncService->getActiveConnection();
        if ($connection === null) {
            return BaseResponse::success(['disconnected' => true], 'Hiện chưa có kết nối Pinterest nào đang hoạt động.');
        }

        $this->syncService->disconnect($connection);

        return BaseResponse::success(['disconnected' => true], 'Đã ngắt kết nối tài khoản Pinterest.');
    }

    /** CHỨC NĂNG: Trả danh sách Board, làm mới từ Pinterest nếu được yêu cầu. */
    public function boards(Request $request): JsonResponse
    {
        $connection = $this->syncService->getActiveConnection();
        if ($connection === null) {
            return BaseResponse::success(['connected' => false, 'items' => []]);
        }

        try {
            $boards = filter_var($request->query('refresh', false), FILTER_VALIDATE_BOOLEAN)
                ? $this->syncService->syncBoardsList($connection)
                : $connection->boards()->withCount('references')->get();
        } catch (Throwable $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_BAD_GATEWAY);
        }

        return BaseResponse::success([
            'connected' => true,
            'items'     => $boards->map(fn (VisualPinterestBoard $b): array => $this->serializeBoard($b))->values()->all(),
        ]);
    }

    /** CHỨC NĂNG: Tải lại danh sách Board từ Pinterest. */
    public function refreshBoards(): JsonResponse
    {
        $connection = $this->syncService->getActiveConnection();
        if ($connection === null) {
            return BaseResponse::error('Chưa kết nối tài khoản Pinterest.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $boards = $this->syncService->syncBoardsList($connection);
        } catch (Throwable $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_BAD_GATEWAY);
        }

        return BaseResponse::success([
            'items' => $boards->map(fn (VisualPinterestBoard $b): array => $this->serializeBoard($b))->values()->all(),
        ], 'Đã làm mới danh sách Board từ Pinterest.');
    }

    /** CHỨC NĂNG: Đổi ngăn chất liệu, vai trò hoặc chế độ tự đồng bộ của Board. */
    public function updateBoard(UpdateVisualPinterestBoardRequest $request, VisualPinterestBoard $board): JsonResponse
    {
        $validated = $request->validated();

        $updated = $this->syncService->updateBoardMapping($board, $validated);
        $updated->loadCount('references');

        return BaseResponse::success([
            'board' => $this->serializeBoard($updated),
        ], 'Đã cập nhật ánh xạ Board sang ngăn chất liệu.');
    }

    /** CHỨC NĂNG: Trả các Pin của 1 Board theo trang. */
    public function boardPins(Request $request, VisualPinterestBoard $board): JsonResponse
    {
        $bookmark = is_string($request->query('bookmark')) ? $request->query('bookmark') : null;
        $pageSize = max(1, min(100, (int) $request->integer('page_size', 30)));
        $board->loadMissing('connection');

        try {
            $res = $this->syncService->browseBoardPins($board, $bookmark, $pageSize);
        } catch (Throwable $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_BAD_GATEWAY);
        }

        return BaseResponse::success([
            'board'    => $this->serializeBoard($res['board']),
            'items'    => $res['items'],
            'bookmark' => $res['bookmark'],
        ]);
    }

    /** CHỨC NĂNG: Bắt đầu đồng bộ Pin của 1 Board ở nền. */
    public function syncBoard(SyncVisualPinterestBoardRequest $request, VisualPinterestBoard $board): JsonResponse
    {
        $validated = $request->validated();

        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $taskRun = $this->syncService->dispatchBoardSync(
            board: $board,
            maxPins: isset($validated['max_pins']) ? (int) $validated['max_pins'] : null,
            userId: $userId,
        );

        return BaseResponse::accepted([
            'pinterest_board_id' => (int) $board->id,
            'task_run_id'        => $taskRun->id,
            'status'             => $taskRun->status,
        ], "Đã bắt đầu đồng bộ Pin từ Board \"{$board->name}\" (0đ LLM).");
    }

    /** @return array<string, mixed> */
    private function serializeConnection(VisualPinterestConnection $conn): array
    {
        return [
            'id'                => (int) $conn->id,
            'pinterest_user_id' => $conn->pinterest_user_id,
            'username'          => $conn->username,
            'account_name'      => $conn->account_name,
            'avatar_url'        => $conn->avatar_url,
            'status'            => $conn->status,
            'scopes'            => $conn->scopes_json ?? [],
            'token_expires_at'  => $conn->token_expires_at?->toIso8601String(),
            'last_synced_at'    => $conn->last_synced_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function serializeBoard(VisualPinterestBoard $board): array
    {
        return [
            'id'                => (int) $board->id,
            'connection_id'     => (int) $board->connection_id,
            'external_board_id' => $board->external_board_id,
            'name'              => $board->name,
            'description'       => $board->description,
            'privacy'           => $board->privacy,
            'pin_count'         => (int) $board->pin_count,
            'saved_count'       => isset($board->references_count) ? (int) $board->references_count : $board->references()->count(),
            'cover_image_url'   => $board->cover_image_url,
            'mapped_category'   => $board->mapped_category,
            'default_role'      => $board->default_role,
            'auto_sync'         => (bool) $board->auto_sync,
            'last_synced_at'    => $board->last_synced_at?->toIso8601String(),
        ];
    }

    /**
     * CHỨC NĂNG: Đổi link về địa chỉ quản trị đang dùng rồi gắn thêm tham số kết quả.
     *
     * @param array<string, string> $extra
     */
    private function appendQuery(string $url, array $extra): string
    {
        $sep = str_contains($url, '?') ? '&' : '?';

        return $this->adminPaths->external($url) . $sep . http_build_query($extra);
    }
}
