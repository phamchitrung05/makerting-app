<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\ConversationStatus;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\WritingStyle\Models\WritingProfile;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller cung cấp toàn bộ danh mục options và giá trị
 * mặc định dùng chung cho giao diện Admin OmniInbox (`InboxOptionsController`).
 * =====================================================================
 */
class InboxOptionsController extends Controller
{
    public function __construct(
        protected readonly OmniInboxConfigService $config,
    ) {}

    /**
     * CHỨC NĂNG: Trả danh sách enum nền tảng, trạng thái, AI modes, WritingProfile, VisualStyle, AI Agents & defaults.
     */
    public function index(): JsonResponse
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
                'value'        => $p->value,
                'label'        => $p->label(),
                'icon'         => $p->icon(),
                'color'        => $p->color(),
                'phase1_ready' => $p->isImplementedInPhase1(),
                'is_ready'     => $p->isImplemented(),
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
}
