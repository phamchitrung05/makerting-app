<?php

namespace Modules\OmniInbox\Services\Config;

use Closure;
use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phân giải & kiểm tra AI Agent của kênh, danh sách
 * UID Chủ shop và quyền Điều hành Trung tâm (`ChannelAgentResolver`).
 * =====================================================================
 */
class ChannelAgentResolver
{
    /**
     * CHỨC NĂNG: Kiểm tra mã Agent có hợp lệ & đang khả dụng để gán cho kênh OmniInbox hay không.
     */
    public function isSelectableChannelAgentCode(string $code): bool
    {
        $normalized = trim($code);
        if ($normalized === '') {
            return false;
        }

        try {
            if (class_exists(AiAgent::class) && Schema::hasTable('ai_agents')) {
                $agent = AiAgent::query()->where('code', $normalized)->first(['id', 'module_scope', 'is_active']);
                if ($agent !== null) {
                    return (bool) $agent->is_active && $agent->module_scope === AiAgent::SCOPE_OMNI_INBOX;
                }
            }
        } catch (Throwable) {
            return true;
        }

        if (class_exists(AgentPresetRegistry::class) && app()->bound(AgentPresetRegistry::class)) {
            foreach (app(AgentPresetRegistry::class)->all() as $preset) {
                if ($preset->code() === $normalized && $preset->moduleScope() === AiAgent::SCOPE_OMNI_INBOX) {
                    return true;
                }
            }
        }

        return ! class_exists(AiAgent::class) || ! Schema::hasTable('ai_agents');
    }

    /**
     * CHỨC NĂNG: Rule validate dùng chung cho FormRequest khi gán `settings_json.ai_agent_preset_key`.
     */
    public function validateChannelAgentPresetCode(mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        if (! $this->isSelectableChannelAgentCode($value)) {
            $fail('AI Agent đã chọn không tồn tại, đang tạm tắt hoặc không thuộc phạm vi omni_inbox.');
        }
    }

    /**
     * CHỨC NĂNG: Đọc danh sách UID Zalo của Chủ shop / Quản trị viên được phân quyền trên kênh.
     *
     * @return list<string>
     */
    public function ownerUids(InboxChannel $channel): array
    {
        $raw = data_get($channel->settings_json, 'owner_zalo_uids', []);
        if (is_string($raw)) {
            $raw = preg_split('/[\s,;]+/', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [];
        }

        $uids = [];
        foreach ($raw as $uid) {
            $clean = trim((string) $uid);
            if ($clean !== '') {
                $uids[] = $clean;
            }
        }

        return array_values(array_unique($uids));
    }

    /**
     * CHỨC NĂNG: Kiểm tra kênh có phải Kênh Điều hành Nội bộ (chuyên chạy Center Agent cho Chủ shop) không.
     */
    public function isExecutiveChannel(?InboxChannel $channel = null): bool
    {
        return (bool) ($channel?->setting('is_executive_channel') ?? false);
    }

    /**
     * CHỨC NĂNG: Phân giải User Admin đại diện quyền Spatie khi chạy Center Agent trên kênh/hội thoại.
     */
    public function executiveAdminUserId(InboxChannel $channel, ?InboxConversation $conversation = null): ?int
    {
        $candidates = [
            $channel->setting('executive_admin_user_id'),
            $conversation ? data_get($conversation->context_json, 'executive_admin_user_id') : null,
            $conversation?->assigned_user_id,
            $channel->updated_by,
            $channel->created_by,
        ];

        foreach ($candidates as $candidate) {
            if (is_numeric($candidate) && (int) $candidate > 0) {
                return (int) $candidate;
            }
        }

        return null;
    }
}
