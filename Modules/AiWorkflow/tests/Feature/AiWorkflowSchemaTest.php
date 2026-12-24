<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Enums\WorkflowStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Models\AiWorkflowRunStep;
use Modules\AiWorkflow\Models\AiWorkflowVersion;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Modules\Identity\Registries\PermissionRegistry;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Tests\TestCase;

class AiWorkflowSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_ai_workflow_tables_and_relations_work(): void
    {
        $this->assertTrue(Schema::hasTable('ai_workflows'));
        $this->assertTrue(Schema::hasTable('ai_workflow_versions'));
        $this->assertTrue(Schema::hasTable('ai_workflow_runs'));
        $this->assertTrue(Schema::hasTable('ai_workflow_run_steps'));

        $workflow = AiWorkflow::query()->create([
            'code'              => 'sales_sticker_test',
            'name'              => 'Tư vấn tem nhãn test',
            'module_scope'      => 'omni_inbox',
            'trigger_type'      => WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            'graph_json'        => ['nodes' => [], 'edges' => []],
            'status'            => WorkflowStatus::Published->value,
            'published_version' => 1,
            'is_active'         => true,
        ]);

        $version = AiWorkflowVersion::query()->create([
            'workflow_id'  => $workflow->id,
            'version'      => 1,
            'name'         => $workflow->name,
            'trigger_type' => $workflow->trigger_type,
            'graph_json'   => $workflow->graph_json,
            'checksum'     => hash('sha256', 'v1'),
            'published_at' => now(),
        ]);

        $run = AiWorkflowRun::query()->create([
            'workflow_id'      => $workflow->id,
            'workflow_version' => 1,
            'correlation_type' => 'inbox_conversation',
            'correlation_id'   => 31,
            'status'           => WorkflowRunStatus::WaitingInput->value,
            'current_node_id'  => 'n3_collect_brief',
            'state_json'       => ['slots' => ['qty' => 500]],
            'missing_slots_json' => ['surface', 'size'],
            'timeout_at'       => now()->subMinute(),
            'timeout_handle'   => 'timeout',
            'started_at'       => now(),
        ]);

        $step = AiWorkflowRunStep::query()->create([
            'run_id'            => $run->id,
            'step_no'           => 1,
            'node_id'           => 'n3_collect_brief',
            'node_type'         => WorkflowNodeType::CollectBrief->value,
            'execution_mode'    => WorkflowNodeType::CollectBrief->executionMode(),
            'status'            => WorkflowStepResultDto::STATUS_PAUSED,
            'edge_handle_taken' => null,
            'duration_ms'       => 12,
            'created_at'        => now(),
        ]);

        $this->assertTrue($workflow->versions->contains($version));
        $this->assertTrue($workflow->runs->contains($run));
        $this->assertTrue($run->steps->contains($step));
        $this->assertTrue(AiWorkflow::query()->published()->whereKey($workflow->id)->exists());
        $this->assertTrue(AiWorkflowRun::query()->active()->forCorrelation('inbox_conversation', 31)->exists());
        $this->assertTrue(AiWorkflowRun::query()->dueTimeout()->whereKey($run->id)->exists());
        $this->assertSame(WorkflowStatus::Published, $workflow->statusEnum());
        $this->assertSame(WorkflowRunStatus::WaitingInput, $run->statusEnum());
    }

    public function test_workflow_permissions_are_registered_in_identity(): void
    {
        $registry = app(PermissionRegistry::class);
        $modules = $registry->all();

        $this->assertArrayHasKey('workflow', $modules);
        $perms = array_keys($modules['workflow']['permissions'] ?? []);
        foreach (['workflow.view', 'workflow.create', 'workflow.update', 'workflow.publish', 'workflow.manage'] as $perm) {
            $this->assertContains($perm, $perms);
        }
    }

    public function test_core_dtos_and_expression_language_work(): void
    {
        $input = WorkflowDispatchInputDto::fromArray([
            'trigger_type'     => WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            'correlation_type' => 'inbox_conversation',
            'correlation_id'   => 31,
            'message_text'     => 'In 500 tem tròn 6cm',
        ]);
        $this->assertSame(31, $input->correlationId);
        $this->assertSame('inbox_message', $input->toArray()['trigger_type']);

        $paused = WorkflowStepResultDto::paused(
            pauseStatus: WorkflowStepResultDto::PAUSE_WAITING_INPUT,
            statePatch: ['slots' => ['qty' => 500]],
            missingSlots: ['surface', 'size'],
            timeoutSeconds: 7200,
        );
        $this->assertSame('paused', $paused->status);
        $this->assertSame(['surface', 'size'], $paused->missingSlots);

        $expr = new ExpressionLanguage();
        $this->assertTrue((bool) $expr->evaluate('price > 0 and qty >= 500', ['price' => 350000, 'qty' => 500]));
        $this->assertFalse((bool) $expr->evaluate('price > 0', ['price' => 0]));
    }
}
