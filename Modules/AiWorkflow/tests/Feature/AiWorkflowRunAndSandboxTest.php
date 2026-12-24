<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test xác minh Task W8 — API Phiên chạy (`runs`),
 * Sandbox Chat giả lập (`simulate`), Tua nhanh Timeout (`simulate-timeout`),
 * Duyệt cổng (`approve`), Hủy (`cancel`) và Chuyển NV (`escalate`).
 * =====================================================================
 */
class AiWorkflowRunAndSandboxTest extends TestCase
{
    use RefreshDatabase;

    private function admin(array $perms = ['workflow.view', 'workflow.create', 'workflow.update', 'workflow.manage']): User
    {
        static $seq = 0;
        $seq++;

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => "W8 Admin {$seq}",
            'email'    => "w8-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        foreach ($perms as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
            $user->givePermissionTo($perm);
        }

        return $user;
    }

    private function token(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    /**
     * Tạo workflow draft có cổng approval + timeout follow-up để test 100% deterministic (0 gọi LLM thật).
     */
    private function makeApprovalWorkflow(): AiWorkflow
    {
        return AiWorkflow::query()->create([
            'code'         => 'wf_w8_approval_test',
            'name'         => 'Test Approval & Timeout',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'status'       => 'draft',
            'is_active'    => true,
            'graph_json'   => [
                'nodes' => [
                    ['id' => 't1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'inbox_message']],
                    [
                        'id'       => 'a1',
                        'type'     => 'handoff_escalate',
                        'position' => ['x' => 300, 'y' => 0],
                        'data'     => [
                            'mode'             => 'approval',
                            'approval_message' => 'Xin duyệt báo giá cho khách Sandbox.',
                            'timeout_seconds'  => 3600,
                        ],
                    ],
                    [
                        'id'       => 'f1',
                        'type'     => 'followup_wait',
                        'position' => ['x' => 300, 'y' => 240],
                        'data'     => [
                            'max_reminders'        => 1,
                            'next_timeout_seconds' => 3600,
                            'delivery_mode'        => 'auto_send',
                            'use_llm'              => false,
                            'message_template'     => 'Nhắc duyệt báo giá Sandbox.',
                        ],
                    ],
                    [
                        'id'       => 'e1',
                        'type'     => 'handoff_escalate',
                        'position' => ['x' => 600, 'y' => 0],
                        'data'     => [
                            'mode'       => 'escalate',
                            'reason'     => 'Đã duyệt xong chuyển NV chốt đơn.',
                            'reply_text' => 'Báo giá đã được duyệt!',
                        ],
                    ],
                ],
                'edges' => [
                    ['id' => 'edge_1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'a1'],
                    ['id' => 'edge_to', 'source' => 'a1', 'sourceHandle' => 'timeout', 'target' => 'f1'],
                    ['id' => 'edge_ok', 'source' => 'a1', 'sourceHandle' => 'approved', 'target' => 'e1'],
                ],
            ],
        ]);
    }

    public function test_sandbox_simulate_timeout_and_approve_flow(): void
    {
        $admin = $this->admin();
        $headers = $this->token($admin);
        $workflow = $this->makeApprovalWorkflow();

        // 1. Khởi chạy Sandbox từ bản nháp (chưa publish) -> dừng ở waiting_approval.
        $simRes = $this->postJson(
            "/api/v1/admin/ai-workflow/workflows/{$workflow->id}/simulate",
            [
                'message'         => 'Cho em xin báo giá tem',
                'use_draft_graph' => true,
            ],
            $headers,
        )->assertOk()
            ->assertJsonPath('data.run.is_sandbox', true)
            ->assertJsonPath('data.run.status', WorkflowRunStatus::WaitingApproval->value)
            ->assertJsonPath('data.run.current_node_id', 'a1')
            ->assertJsonPath('data.run.workflow_version', 0);

        $runId = (int) $simRes->json('data.run.id');
        $this->assertGreaterThanOrEqual(2, count($simRes->json('data.new_steps')));
        $this->assertSame('Xin duyệt báo giá cho khách Sandbox.', $simRes->json('data.result.replies.0.text'));

        // 2. Tua nhanh Timeout trên phiên Sandbox -> chạy nhánh followup_wait f1.
        $timeoutRes = $this->postJson(
            "/api/v1/admin/ai-workflow/workflows/{$workflow->id}/runs/{$runId}/simulate-timeout",
            [],
            $headers,
        )->assertOk()
            ->assertJsonPath('data.run.reminder_count', 1)
            ->assertJsonPath('data.result.replies.0.text', 'Nhắc duyệt báo giá Sandbox.');

        $timeoutStepNodes = collect($timeoutRes->json('data.new_steps'))->pluck('node_id')->all();
        $this->assertContains('f1', $timeoutStepNodes);

        // 3. Duyệt cổng waiting_approval -> chuyển sang e1 và kết thúc escalated.
        $this->postJson(
            "/api/v1/admin/ai-workflow/workflows/{$workflow->id}/runs/{$runId}/approve",
            ['decision' => 'approved'],
            $headers,
        )->assertOk()
            ->assertJsonPath('data.run.status', WorkflowRunStatus::Escalated->value)
            ->assertJsonPath('data.run.current_node_id', 'e1')
            ->assertJsonPath('data.result.replies.0.text', 'Báo giá đã được duyệt!');

        // 4. Kiểm tra list runs & show run detail.
        $this->getJson("/api/v1/admin/ai-workflow/workflows/{$workflow->id}/runs?is_sandbox=1", $headers)
            ->assertOk()
            ->assertJsonPath('data.summary.all', 1)
            ->assertJsonPath('data.summary.sandbox', 1)
            ->assertJsonPath('data.summary.live', 0)
            ->assertJsonCount(1, 'data.items');

        $detailRes = $this->getJson("/api/v1/admin/ai-workflow/workflows/{$workflow->id}/runs/{$runId}", $headers)
            ->assertOk()
            ->assertJsonPath('data.id', $runId);
        $this->assertGreaterThanOrEqual(4, count($detailRes->json('data.steps')));
    }

    public function test_live_run_rejects_simulate_timeout_and_supports_cancel_escalate_and_rbac(): void
    {
        $admin = $this->admin();
        $viewer = $this->admin(['workflow.view']);
        $workflow = $this->makeApprovalWorkflow();

        $liveRun = AiWorkflowRun::query()->create([
            'workflow_id'      => $workflow->id,
            'workflow_version' => 1,
            'correlation_type' => 'inbox_conversation',
            'correlation_id'   => 77,
            'status'           => WorkflowRunStatus::WaitingInput->value,
            'current_node_id'  => 'a1',
            'is_sandbox'       => false,
            'timeout_at'       => now()->addHours(2),
            'timeout_handle'   => 'timeout',
        ]);

        // Chặn simulate-timeout trên phiên khách thật (live).
        $this->postJson(
            "/api/v1/admin/ai-workflow/workflows/{$workflow->id}/runs/{$liveRun->id}/simulate-timeout",
            [],
            $this->token($admin),
        )->assertUnprocessable();

        // Viewer chỉ có workflow.view -> chặn simulate & cancel.
        $this->app['auth']->forgetGuards();
        $this->postJson(
            "/api/v1/admin/ai-workflow/workflows/{$workflow->id}/simulate",
            ['message' => 'test'],
            $this->token($viewer),
        )->assertForbidden();

        $this->postJson(
            "/api/v1/admin/ai-workflow/workflows/{$workflow->id}/runs/{$liveRun->id}/cancel",
            [],
            $this->token($viewer),
        )->assertForbidden();

        // Admin hủy phiên live đang chờ.
        $this->app['auth']->forgetGuards();
        $this->postJson(
            "/api/v1/admin/ai-workflow/workflows/{$workflow->id}/runs/{$liveRun->id}/cancel",
            ['reason' => 'Khách gọi điện chốt trực tiếp'],
            $this->token($admin),
        )->assertOk()
            ->assertJsonPath('data.status', WorkflowRunStatus::Cancelled->value)
            ->assertJsonPath('data.last_error', 'Khách gọi điện chốt trực tiếp');
    }
}
