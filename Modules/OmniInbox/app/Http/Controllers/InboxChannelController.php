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
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\ConversationStatus;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Http\Requests\StoreInboxChannelRequest;
use Modules\OmniInbox\Http\Requests\UpdateInboxChannelRequest;
use Modules\OmniInbox\Http\Resources\InboxChannelResource;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\ChannelTokenService;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\WritingStyle\Models\WritingProfile;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller CRUD kênh kết nối & cấp options cho OmniInbox.
 * =====================================================================
 */
class InboxChannelController extends Controller
{
    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly InboxDriverManager $drivers,
        protected readonly OmniInboxConfigService $config,
    ) {}

    public function options(): JsonResponse
    {
        $writingProfiles = class_exists(WritingProfile::class)
            ? WritingProfile::query()->usable()->orderBy('name')->get(['id', 'name', 'content_type'])->toArray()
            : [];

        $visualStyles = class_exists(VisualStyle::class)
            ? VisualStyle::query()->enabled()->orderBy('name')->get(['id', 'name', 'status'])->toArray()
            : [];

        $aiAgents = [];
        if (class_exists(AiAgent::class)) {
            $aiAgents = AiAgent::query()
                ->active()
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'module_scope'])
                ->toArray();
        }
        if (class_exists(AgentPresetRegistry::class) && app()->bound(AgentPresetRegistry::class)) {
            $existingCodes = array_column($aiAgents, 'code');
            foreach (app(AgentPresetRegistry::class)->all() as $preset) {
                if ($preset->moduleScope() === AiAgent::SCOPE_OMNI_INBOX && ! in_array($preset->code(), $existingCodes, true)) {
                    $def = $preset->definition();
                    array_unshift($aiAgents, [
                        'id'           => null,
                        'code'         => $preset->code(),
                        'name'         => (string) ($def['name'] ?? $preset->code()),
                        'module_scope' => $preset->moduleScope(),
                    ]);
                }
            }
        }

        return BaseResponse::success([
            'platforms' => array_map(static fn (InboxPlatform $p): array => [
                'value'          => $p->value,
                'label'          => $p->label(),
                'icon'           => $p->icon(),
                'color'          => $p->color(),
                'phase1_ready'   => $p->isImplementedInPhase1(),
            ], InboxPlatform::cases()),
            'auth_types' => array_map(static fn (ChannelAuthType $a): array => [
                'value' => $a->value,
                'label' => $a->label(),
            ], ChannelAuthType::cases()),
            'channel_statuses' => array_map(static fn (ChannelStatus $s): array => [
                'value' => $s->value,
                'label' => $s->label(),
            ], ChannelStatus::cases()),
            'conversation_statuses' => array_map(static fn (ConversationStatus $s): array => [
                'value' => $s->value,
                'label' => $s->label(),
            ], ConversationStatus::cases()),
            'ai_modes' => array_map(static fn (ConversationAiMode $m): array => [
                'value' => $m->value,
                'label' => $m->label(),
            ], ConversationAiMode::cases()),
            'outcomes' => array_map(static fn (ConversationOutcome $o): array => [
                'value' => $o->value,
                'label' => $o->label(),
            ], ConversationOutcome::cases()),
            'writing_profiles' => $writingProfiles,
            'visual_styles'    => $visualStyles,
            'ai_agents'        => $aiAgents,
            'defaults'         => $this->config->globalDefaults(),
        ], 'Lấy cấu hình OmniInbox thành công');
    }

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

            /** @var InboxChannel $channel */
            $channel = InboxChannel::query()->create([
                'code'                       => $code,
                'platform'                   => $data['platform'],
                'auth_type'                  => $data['auth_type'] ?? ChannelAuthType::Token->value,
                'channel_group_id'           => $data['channel_group_id'] ?? null,
                'external_channel_id'        => isset($data['external_channel_id']) ? trim((string) $data['external_channel_id']) ?: null : null,
                'name'                       => trim((string) $data['name']),
                'default_ai_mode'            => $data['default_ai_mode'] ?? $this->config->defaultAiMode(),
                'default_writing_profile_id' => $data['default_writing_profile_id'] ?? null,
                'default_visual_style_id'    => $data['default_visual_style_id'] ?? null,
                'settings_json'              => $data['settings_json'] ?? [
                    'debounce_seconds'    => $this->config->debounceSeconds(),
                    'human_pause_minutes' => $this->config->humanPauseMinutes(),
                ],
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

    public function show(Request $request, InboxChannel $channel): JsonResponse
    {
        $channel->loadCount('conversations');

        return BaseResponse::success(
            (new InboxChannelResource($channel))->resolve($request),
            'Lấy chi tiết kênh thành công',
        );
    }

    public function update(UpdateInboxChannelRequest $request, InboxChannel $channel): JsonResponse
    {
        $data = $request->validated();
        $userId = $request->user()?->id;

        $updated = DB::transaction(function () use ($channel, $data, $userId): InboxChannel {
            $updates = ['updated_by' => $userId];
            foreach ([
                'name',
                'auth_type',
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

            if (array_key_exists('settings_json', $data) && is_array($data['settings_json'])) {
                $updates['settings_json'] = array_merge($channel->settings_json ?? [], $data['settings_json']);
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

    public function destroy(InboxChannel $channel): JsonResponse
    {
        $channel->delete();

        return BaseResponse::noContent();
    }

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
            $channel->forceFill([
                'external_channel_id' => $channel->external_channel_id ?: (string) $result['profile']['id'],
                'avatar_url'          => $result['profile']['avatar_url'] ?? $channel->avatar_url,
                'status'              => ChannelStatus::Active->value,
            ])->save();
        }

        return BaseResponse::success([
            'test_result' => $result,
            'channel'     => (new InboxChannelResource($channel->fresh()->loadCount('conversations')))->resolve($request),
        ], $result['message']);
    }
}
