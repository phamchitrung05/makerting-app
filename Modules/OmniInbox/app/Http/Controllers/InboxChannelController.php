<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Http\Requests\StoreInboxChannelRequest;
use Modules\OmniInbox\Http\Requests\UpdateInboxChannelRequest;
use Modules\OmniInbox\Http\Resources\InboxChannelResource;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\ChannelTokenService;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller CRUD kênh kết nối OmniInbox & test kết nối
 * (`InboxChannelController`). OAuth tách sang `ChannelOAuthController`,
 * options tách sang `InboxOptionsController`.
 * =====================================================================
 */
class InboxChannelController extends Controller
{
    /**
     * CHỨC NĂNG: Khởi tạo controller với token service, driver manager và config service.
     * INPUT: ChannelTokenService $tokens, InboxDriverManager $drivers, OmniInboxConfigService $config.
     * OUTPUT: instance controller.
     */
    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly InboxDriverManager $drivers,
        protected readonly OmniInboxConfigService $config,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Liệt kê các kênh kết nối kèm số lượng hội thoại và bộ lọc tìm kiếm.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request hỗ trợ query `platform`, `status`, `search`.
     *
     * OUTPUT:
     * - JsonResponse: danh sách `InboxChannelResource` sắp xếp giảm dần theo `id`.
     * =====================================================================
     */
    public function index(Request $request): JsonResponse
    {
        $query = InboxChannel::query()->withCount('conversations');

        if ($platform = trim((string) $request->query('platform', ''))) {
            $query->where('platform', $platform);
        }
        if ($status = trim((string) $request->query('status', ''))) {
            $query->where('status', $status);
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($sub) use ($search): void {
                $sub->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('external_channel_id', 'like', "%{$search}%");
            });
        }

        $channels = $query->orderByDesc('id')->get();

        return BaseResponse::success([
            'items' => InboxChannelResource::collection($channels)->resolve($request),
        ], 'Lấy danh sách kênh OmniInbox thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới một kênh kết nối và mã hóa credentials vào DB.
     * =====================================================================
     *
     * INPUT:
     * - $request: StoreInboxChannelRequest đã validate tên, mã kênh, nền tảng, AI mode và credentials.
     *
     * OUTPUT:
     * - JsonResponse: HTTP 201 (`BaseResponse::created`) trả `InboxChannelResource`.
     *
     * SIDE EFFECT / TRANSACTION:
     * - Thực hiện trong `DB::transaction()`: tạo `InboxChannel` (tự sinh `code` slug nếu trống)
     *   và gọi `ChannelTokenService::writeCredentials()` với `$merge = false`.
     * =====================================================================
     */
    public function store(StoreInboxChannelRequest $request): JsonResponse
    {
        $data = $request->validated();
        $userId = $request->user()?->id;

        $channel = DB::transaction(function () use ($data, $userId): InboxChannel {
            $code = trim((string) ($data['code'] ?? ''));
            if ($code === '') {
                $base = Str::slug((string) $data['name']);
                $code = ($base !== '' ? Str::limit($base, 48, '') : 'channel') . '-' . Str::lower(Str::random(6));
            }

            $externalChannelId = isset($data['external_channel_id']) ? trim((string) $data['external_channel_id']) ?: null : null;
            $this->releaseArchivedExternalChannelId((string) $data['platform'], $externalChannelId);

            /** @var InboxChannel $channel */
            $channel = InboxChannel::query()->create([
                'code'                       => $code,
                'platform'                   => $data['platform'],
                'auth_type'                  => $data['auth_type'] ?? ChannelAuthType::Token->value,
                'oauth_client_app_id'        => $data['oauth_client_app_id'] ?? null,
                'channel_group_id'           => $data['channel_group_id'] ?? null,
                'external_channel_id'        => $externalChannelId,
                'name'                       => trim((string) $data['name']),
                'default_ai_mode'            => $data['default_ai_mode'] ?? $this->config->defaultAiMode(),
                'default_writing_profile_id' => $data['default_writing_profile_id'] ?? null,
                'default_visual_style_id'    => $data['default_visual_style_id'] ?? null,
                'settings_json'              => $this->normalizeChannelSettings(
                    is_array($data['settings_json'] ?? null)
                        ? $data['settings_json']
                        : [
                            'debounce_seconds'    => $this->config->debounceSeconds(),
                            'human_pause_minutes' => $this->config->humanPauseMinutes(),
                        ]
                ),
                'status'                     => $data['status'] ?? ChannelStatus::Active->value,
                'created_by'                 => $userId,
                'updated_by'                 => $userId,
            ]);

            if (! empty($data['credentials']) && is_array($data['credentials'])) {
                $this->tokens->writeCredentials($channel, $data['credentials'], false);
            }

            return $channel->fresh()->loadCount('conversations');
        });

        return BaseResponse::created(
            (new InboxChannelResource($channel))->resolve($request),
            'Tạo kênh kết nối thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy thông tin chi tiết một kênh kết nối kèm số hội thoại.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request.
     * - $channel: InboxChannel cần xem.
     *
     * OUTPUT:
     * - JsonResponse: `InboxChannelResource` đã che giấu secret.
     * =====================================================================
     */
    public function show(Request $request, InboxChannel $channel): JsonResponse
    {
        $channel->loadCount('conversations');

        return BaseResponse::success(
            (new InboxChannelResource($channel))->resolve($request),
            'Lấy chi tiết kênh thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật cấu hình kênh kết nối và merge credentials mới (nếu gửi lên).
     * =====================================================================
     *
     * INPUT:
     * - $request: UpdateInboxChannelRequest đã validate.
     * - $channel: InboxChannel cần cập nhật.
     *
     * OUTPUT:
     * - JsonResponse: `InboxChannelResource` sau khi làm mới dữ liệu.
     *
     * SIDE EFFECT / TRANSACTION:
     * - Trong `DB::transaction()`: cập nhật các trường cấu hình, merge `settings_json` và
     *   gọi `ChannelTokenService::writeCredentials(..., merge: true)` nếu có credentials mới.
     * =====================================================================
     */
    public function update(UpdateInboxChannelRequest $request, InboxChannel $channel): JsonResponse
    {
        $data = $request->validated();
        $userId = $request->user()?->id;

        $updated = DB::transaction(function () use ($channel, $data, $userId): InboxChannel {
            $updates = ['updated_by' => $userId];
            foreach ([
                'name',
                'auth_type',
                'oauth_client_app_id',
                'channel_group_id',
                'external_channel_id',
                'default_ai_mode',
                'default_writing_profile_id',
                'default_visual_style_id',
                'status',
            ] as $field) {
                if (array_key_exists($field, $data)) {
                    $updates[$field] = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
                }
            }

            if (array_key_exists('external_channel_id', $updates)) {
                $updates['external_channel_id'] = trim((string) ($updates['external_channel_id'] ?? '')) ?: null;
                $this->releaseArchivedExternalChannelId((string) $channel->platform, $updates['external_channel_id']);
            }

            if (array_key_exists('settings_json', $data) && is_array($data['settings_json'])) {
                $updates['settings_json'] = $this->normalizeChannelSettings(
                    array_merge($channel->settings_json ?? [], $data['settings_json'])
                );
            }

            $channel->fill($updates)->save();

            if (! empty($data['credentials']) && is_array($data['credentials'])) {
                $this->tokens->writeCredentials($channel, $data['credentials'], true);
            }

            return $channel->fresh()->loadCount('conversations');
        });

        return BaseResponse::success(
            (new InboxChannelResource($updated))->resolve($request),
            'Cập nhật kênh kết nối thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa mềm kênh kết nối khỏi danh sách hoạt động.
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel cần xóa.
     *
     * OUTPUT:
     * - JsonResponse: HTTP 204 No Content.
     *
     * SIDE EFFECT:
     * - Đặt `deleted_at` trên bảng `inbox_channels`.
     * =====================================================================
     */
    public function destroy(InboxChannel $channel): JsonResponse
    {
        // Giải phóng cặp (platform, external_channel_id) khỏi ràng buộc UNIQUE khi xóa mềm để có thể kết nối lại sau này.
        if ($channel->external_channel_id !== null && $channel->external_channel_id !== '') {
            $settings = $channel->settings_json ?? [];
            $settings['archived_external_channel_id'] = $channel->external_channel_id;
            $channel->forceFill([
                'external_channel_id' => null,
                'settings_json'       => $settings,
            ])->save();
        }

        $channel->delete();

        return BaseResponse::noContent();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra kết nối API trực tiếp với nền tảng ngoài cho kênh.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request.
     * - $channel: InboxChannel cần kiểm tra token/profile.
     *
     * OUTPUT:
     * - JsonResponse: `test_result` + `channel` nếu thành công, hoặc lỗi 422 nếu nền tảng chưa hỗ trợ / token lỗi.
     *
     * SIDE EFFECT:
     * - Gọi HTTP ra nền tảng qua driver; cập nhật `external_channel_id`, `avatar_url` và đặt `status = active` nếu đọc được profile.
     * =====================================================================
     */
    public function testConnection(Request $request, InboxChannel $channel): JsonResponse
    {
        if (! $this->drivers->supports((string) $channel->platform)) {
            return BaseResponse::error("Nền tảng [{$channel->platform}] chưa hỗ trợ kiểm tra kết nối ở Phase 1.", 422);
        }

        $result = $this->drivers->driver((string) $channel->platform)->testConnection($channel);
        if (! $result['ok']) {
            return BaseResponse::error($result['message'], 422, [], $result);
        }

        if (! empty($result['profile']['id'])) {
            $resolvedExtId = $channel->external_channel_id ?: (string) $result['profile']['id'];
            $this->releaseArchivedExternalChannelId((string) $channel->platform, $resolvedExtId);
            $channel->forceFill([
                'external_channel_id' => $resolvedExtId,
                'avatar_url'          => $result['profile']['avatar_url'] ?? $channel->avatar_url,
                'status'              => ChannelStatus::Active->value,
            ])->save();
        }

        return BaseResponse::success([
            'test_result' => $result,
            'channel'     => (new InboxChannelResource($channel->fresh()->loadCount('conversations')))->resolve($request),
        ], $result['message']);
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa các khóa text tùy chọn trong `settings_json` của kênh (trim khoảng trắng và chuyển chuỗi rỗng thành null).
     * INPUT: array<string, mixed> $settings.
     * OUTPUT: array<string, mixed>.
     */
    private function normalizeChannelSettings(array $settings): array
    {
        foreach (['ai_persona_name', 'ai_agent_preset_key'] as $optionalTextKey) {
            if (array_key_exists($optionalTextKey, $settings)) {
                $normalized = trim((string) ($settings[$optionalTextKey] ?? ''));
                $settings[$optionalTextKey] = $normalized !== '' ? $normalized : null;
            }
        }

        if (array_key_exists('is_executive_channel', $settings)) {
            $settings['is_executive_channel'] = filter_var($settings['is_executive_channel'], FILTER_VALIDATE_BOOLEAN);
        }

        if (! empty($settings['is_executive_channel'])) {
            // Kênh Điều hành Nội bộ dùng duy nhất Center Agent, xóa `ai_agent_preset_key` và `ai_workflow_id` tư vấn.
            $settings['ai_agent_preset_key'] = null;
            $settings['ai_workflow_id'] = null;
        }

        if (array_key_exists('ai_workflow_id', $settings)) {
            $rawWfId = $settings['ai_workflow_id'];
            $settings['ai_workflow_id'] = is_numeric($rawWfId) && (int) $rawWfId > 0 ? (int) $rawWfId : null;
        }

        if (array_key_exists('debounce_seconds', $settings)) {
            $rawDebounce = $settings['debounce_seconds'];
            $settings['debounce_seconds'] = ($rawDebounce !== null && $rawDebounce !== '' && is_numeric($rawDebounce))
                ? max(1, min(30, (int) $rawDebounce))
                : null;
        }

        if (array_key_exists('executive_admin_user_id', $settings)) {
            $rawId = $settings['executive_admin_user_id'];
            $settings['executive_admin_user_id'] = is_numeric($rawId) && (int) $rawId > 0 ? (int) $rawId : null;
        }

        return $settings;
    }

    /**
     * CHỨC NĂNG: Giải phóng `external_channel_id` đang bị bản ghi đã xóa mềm nắm giữ để tránh lỗi SQL 1062 khi kết nối lại.
     * INPUT: string $platform, ?string $externalChannelId. OUTPUT: void.
     */
    private function releaseArchivedExternalChannelId(string $platform, ?string $externalChannelId): void
    {
        if ($externalChannelId === null || $externalChannelId === '') {
            return;
        }

        InboxChannel::onlyTrashed()
            ->where('platform', $platform)
            ->where('external_channel_id', $externalChannelId)
            ->get()
            ->each(function (InboxChannel $trashed): void {
                $settings = $trashed->settings_json ?? [];
                $settings['archived_external_channel_id'] = $trashed->external_channel_id;
                $trashed->forceFill([
                    'external_channel_id' => null,
                    'settings_json'       => $settings,
                ])->save();
            });
    }
}
