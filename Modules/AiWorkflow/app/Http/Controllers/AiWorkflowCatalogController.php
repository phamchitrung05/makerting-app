<?php

namespace Modules\AiWorkflow\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Enums\WorkflowStatus;
use Modules\AiWorkflow\Services\Expression\SafeExpressionEvaluator;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\WorkflowNodeRegistryContract;
use Modules\Core\Contracts\WorkflowTriggerRegistryContract;
use Modules\Core\Http\Responses\BaseResponse;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller cung cấp danh mục Node, Trigger, Tool, Agent
 * và Skill thực tế cho thanh Sidebar của Canvas `@vue-flow/core`.
 * =====================================================================
 */
class AiWorkflowCatalogController extends Controller
{
    public function __construct(
        private readonly WorkflowTriggerRegistryContract $triggerRegistry,
        private readonly WorkflowNodeRegistryContract $nodeRegistry,
    ) {}

    public function index(): JsonResponse
    {
        $tools = (interface_exists(AgentToolRegistryContract::class) && app()->bound(AgentToolRegistryContract::class))
            ? app(AgentToolRegistryContract::class)->toMetadataList()
            : [];

        $agents = class_exists(AiAgent::class)
            ? AiAgent::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'module_scope', 'enabled_skills_json', 'enabled_tools_json'])
                ->map(static fn (AiAgent $a): array => [
                    'id'           => (int) $a->id,
                    'code'         => $a->code,
                    'name'         => $a->name,
                    'module_scope' => $a->module_scope,
                    'skills'       => is_array($a->enabled_skills_json) ? $a->enabled_skills_json : [],
                    'tools'        => is_array($a->enabled_tools_json) ? $a->enabled_tools_json : [],
                ])
                ->values()
                ->all()
            : [];

        $skills = class_exists(AiAgentSkill::class)
            ? AiAgentSkill::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'module_scope', 'version'])
                ->map(static fn (AiAgentSkill $s): array => [
                    'id'           => (int) $s->id,
                    'code'         => $s->code,
                    'name'         => $s->name,
                    'module_scope' => $s->module_scope,
                    'version'      => (int) $s->version,
                ])
                ->values()
                ->all()
            : [];

        return BaseResponse::success([
            'node_types'       => $this->nodeRegistry->toCatalogList(),
            'triggers'         => array_values($this->triggerRegistry->all()),
            'workflow_status'  => WorkflowStatus::options(),
            'run_status'       => WorkflowRunStatus::options(),
            'expression_roots' => SafeExpressionEvaluator::ALLOWED_ROOT_VARS,
            'tools'            => $tools,
            'agents'           => $agents,
            'skills'           => $skills,
        ], 'Lấy danh mục Workflow Canvas thành công');
    }
}
