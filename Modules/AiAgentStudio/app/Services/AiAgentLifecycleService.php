<?php

namespace Modules\AiAgentStudio\Services;

use Illuminate\Support\Str;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Models\AiAgent;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service quản lý vòng đời & metadata options của
 * `AiAgent` (`AiAgentLifecycleService`) tách khỏi `AiAgentController`.
 * =====================================================================
 */
class AiAgentLifecycleService
{
    public const SCOPE_LABELS = [
        AiAgent::SCOPE_GENERAL       => 'Đa năng (Chung)',
        AiAgent::SCOPE_WRITING_STYLE => 'DNA Văn phong',
        AiAgent::SCOPE_VISUAL_STYLE  => 'DNA Hình ảnh',
        AiAgent::SCOPE_YOUTUBE       => 'YouTube Intelligence',
        AiAgent::SCOPE_BLOG          => 'Blog & SEO',
        AiAgent::SCOPE_VIDEO         => 'Video Studio',
        AiAgent::SCOPE_SOCIAL        => 'Mạng xã hội',
        AiAgent::SCOPE_OMNI_INBOX    => 'OmniInbox (Tư vấn Chat)',
    ];

    /**
     * CHỨC NĂNG: Dựng payload options (agents, module_scopes, knowledge_domains, summary) cho UI Studio.
     *
     * @return array<string, mixed>
     */
    public function buildOptions(string $scope = ''): array
    {
        $agents = AiAgent::query()
            ->active()
            ->when($scope !== '', fn ($q) => $q->forModule($scope))
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'module_scope', 'is_system'])
            ->map(fn (AiAgent $agent): array => [
                'id'           => $agent->id,
                'code'         => $agent->code,
                'name'         => $agent->name,
                'module_scope' => $agent->module_scope,
                'is_system'    => (bool) $agent->is_system,
            ])
            ->values()
            ->all();

        $moduleScopes = [];
        foreach (AiAgent::MODULE_SCOPES as $value) {
            $moduleScopes[] = [
                'value' => $value,
                'label' => self::SCOPE_LABELS[$value] ?? $value,
            ];
        }

        $total = AiAgent::query()->count();
        $active = AiAgent::query()->where('is_active', true)->count();
        $system = AiAgent::query()->where('is_system', true)->count();

        return [
            'agents'            => $agents,
            'module_scopes'     => $moduleScopes,
            'knowledge_domains' => KnowledgeDomain::options(),
            'summary'           => [
                'total'  => $total,
                'active' => $active,
                'system' => $system,
                'custom' => max(0, $total - $system),
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Nhân bản một Agent (hệ thống hoặc tùy chỉnh) thành bản sao custom mới.
     */
    public function duplicate(AiAgent $aiAgent, ?int $userId): AiAgent
    {
        $copy = AiAgent::create([
            'code'                           => $this->generateUniqueCopyCode($aiAgent->code),
            'name'                           => Str::limit($aiAgent->name, 145, '') . ' (Bản sao)',
            'module_scope'                   => $aiAgent->module_scope,
            'description'                    => $aiAgent->description,
            'system_prompt'                  => $aiAgent->system_prompt,
            'ai_provider_id'                 => $aiAgent->ai_provider_id,
            'ai_model_id'                    => $aiAgent->ai_model_id,
            'writing_profile_id'             => $aiAgent->writing_profile_id,
            'temperature'                    => $aiAgent->temperature,
            'max_steps'                      => $aiAgent->max_steps,
            'max_tokens'                     => $aiAgent->max_tokens,
            'enabled_tools_json'             => $aiAgent->enabledTools(),
            'enabled_skills_json'            => $aiAgent->enabledSkills(),
            'allowed_knowledge_domains_json' => $aiAgent->allowed_knowledge_domains_json,
            'allowed_query_entities_json'    => $aiAgent->allowed_query_entities_json,
            'output_schema_json'             => $aiAgent->output_schema_json,
            'is_system'                      => false,
            'is_active'                      => $aiAgent->is_active,
            'version'                        => 1,
            'created_by'                     => $userId,
            'updated_by'                     => $userId,
        ]);

        return $copy->load(['provider', 'model', 'slug'])->loadCount('executions');
    }

    /**
     * CHỨC NĂNG: Sinh mã `code` duy nhất (<= 80 ký tự) khi nhân bản Agent.
     */
    protected function generateUniqueCopyCode(string $baseCode): string
    {
        $prefix = Str::limit($baseCode, 68, '');
        $candidate = $prefix . '_copy';
        $counter = 2;

        while (AiAgent::query()->where('code', $candidate)->exists()) {
            $candidate = Str::limit($baseCode, 64, '') . '_copy_' . $counter;
            $counter++;
        }

        return $candidate;
    }
}
