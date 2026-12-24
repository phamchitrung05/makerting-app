<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Models\AiWorkflowVersion;
use Modules\AiWorkflow\Services\AiWorkflowRunService;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphValidator;
use Modules\Blog\Register\RegisterAiWorkflow as BlogWorkflowRegistrar;
use Modules\ContentPlanner\Register\RegisterAiWorkflow as ContentWorkflowRegistrar;
use Modules\ContentPlanner\Services\CampaignWorkflowDispatcherService;
use Modules\Core\Contracts\WorkflowTriggerRegistryContract;
use Modules\Customer\Models\Customer;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Order\Register\RegisterAiWorkflow as OrderWorkflowRegistrar;
use Modules\Order\Services\OrderWorkflowTriggerService;
use Modules\Payment\Register\RegisterAiWorkflow as PaymentWorkflowRegistrar;
use Modules\Payment\Services\PaymentDebtWorkflowService;
use Modules\SocialPublisher\Register\RegisterAiWorkflow as SocialWorkflowRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test xác minh Task W10 — mở rộng Domain Triggers
 * cho `Order`, `Payment`, `ContentPlanner`, `Blog`, `SocialPublisher`
 * và chạy thực tế chuỗi quét đơn nháp, công nợ và chiến dịch nội dung.
 * =====================================================================
 */
class AiWorkflowDomainExtensionsTest extends TestCase
{
    use RefreshDatabase;

    private function createPublishedWorkflow(string $code, string $triggerType, string $scope, array $graph): AiWorkflow
    {
        $wf = AiWorkflow::query()->create([
            'code'              => $code,
            'name'              => "Workflow {$code}",
            'module_scope'      => $scope,
            'trigger_type'      => $triggerType,
            'status'            => 'published',
            'published_version' => 1,
            'is_active'         => true,
            'graph_json'        => $graph,
        ]);

        AiWorkflowVersion::query()->create([
            'workflow_id'  => $wf->id,
            'version'      => 1,
            'name'         => $wf->name,
            'trigger_type' => $triggerType,
            'graph_json'   => $graph,
            'checksum'     => hash('sha256', json_encode($graph)),
            'published_at' => now(),
        ]);

        return $wf;
    }

    public function test_all_w10_domain_triggers_are_registered_via_core_contract(): void
    {
        $registry = app(WorkflowTriggerRegistryContract::class);
        $all = $registry->all();

        foreach ([
            OrderWorkflowRegistrar::TRIGGER_DRAFT_UNCONFIRMED,
            OrderWorkflowRegistrar::TRIGGER_COMPLETED_UNPAID,
            PaymentWorkflowRegistrar::TRIGGER_DEBT_REPORT_SCHEDULED,
            PaymentWorkflowRegistrar::TRIGGER_OVERDUE_DEBT_ALERT,
            ContentWorkflowRegistrar::TRIGGER_CAMPAIGN_SCHEDULED,
            BlogWorkflowRegistrar::TRIGGER_POST_DRAFT_REQUESTED,
            SocialWorkflowRegistrar::TRIGGER_CAMPAIGN_PUBLISH_READY,
        ] as $expectedTrigger) {
            $this->assertArrayHasKey($expectedTrigger, $all, "Thiếu trigger {$expectedTrigger}");
        }
    }

    public function test_order_and_payment_workflow_triggers_scan_and_dispatch_idempotently(): void
    {
        $customer = Customer::query()->create([
            'name'  => 'Quán Trà Sữa Malibu',
            'phone' => '0909888777',
        ]);

        // Đơn nháp cũ 30h -> phải bị quét
        $oldDraft = Order::query()->create([
            'order_code'     => 'ODR-W10-DRAFT-OLD',
            'customer_id'    => $customer->id,
            'status'         => OrderStatus::Draft->value,
            'payment_status' => OrderPaymentStatus::Unpaid->value,
            'total_amount'   => 1200000,
            'paid_amount'    => 0,
        ]);
        Order::query()->whereKey($oldDraft->id)->update(['created_at' => now()->subHours(30)]);

        // Đơn nháp mới 2h -> bỏ qua
        Order::query()->create([
            'order_code'     => 'ODR-W10-DRAFT-NEW',
            'customer_id'    => $customer->id,
            'status'         => OrderStatus::Draft->value,
            'payment_status' => OrderPaymentStatus::Unpaid->value,
            'total_amount'   => 500000,
            'paid_amount'    => 0,
        ]);

        // Đơn hoàn thành còn công nợ 700.000đ -> phải bị quét
        $unpaidOrder = Order::query()->create([
            'order_code'     => 'ODR-W10-UNPAID-1',
            'customer_id'    => $customer->id,
            'status'         => OrderStatus::Completed->value,
            'payment_status' => OrderPaymentStatus::Partial->value,
            'total_amount'   => 1000000,
            'paid_amount'    => 300000,
            'completed_at'   => now()->subDays(3),
        ]);

        // Đơn hoàn thành đã thu đủ -> bỏ qua
        Order::query()->create([
            'order_code'     => 'ODR-W10-PAID-1',
            'customer_id'    => $customer->id,
            'status'         => OrderStatus::Completed->value,
            'payment_status' => OrderPaymentStatus::Paid->value,
            'total_amount'   => 800000,
            'paid_amount'    => 800000,
            'completed_at'   => now()->subDays(2),
        ]);

        // Workflow bắt đơn nháp quá hạn -> dừng ở Approval Gate
        $draftWf = $this->createPublishedWorkflow(
            'wf_w10_draft_guard',
            OrderWorkflowRegistrar::TRIGGER_DRAFT_UNCONFIRMED,
            'order',
            [
                'nodes' => [
                    ['id' => 't1', 'type' => 'trigger', 'data' => ['trigger_type' => OrderWorkflowRegistrar::TRIGGER_DRAFT_UNCONFIRMED]],
                    ['id' => 'c1', 'type' => 'condition', 'data' => ['expression' => 'state.order != null and (state.order.total_amount ?? 0) > 0']],
                    ['id' => 'a1', 'type' => 'handoff_escalate', 'data' => ['mode' => 'approval', 'approval_message' => 'Đơn nháp {{ state.order.order_code }} chưa chốt.']],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'c1'],
                    ['id' => 'e2', 'source' => 'c1', 'sourceHandle' => 'true', 'target' => 'a1'],
                ],
            ],
        );

        // Workflow bắt đơn hoàn thành còn công nợ -> dừng ở Approval Gate
        $unpaidWf = $this->createPublishedWorkflow(
            'wf_w10_unpaid_guard',
            OrderWorkflowRegistrar::TRIGGER_COMPLETED_UNPAID,
            'order',
            [
                'nodes' => [
                    ['id' => 't1', 'type' => 'trigger', 'data' => ['trigger_type' => OrderWorkflowRegistrar::TRIGGER_COMPLETED_UNPAID]],
                    ['id' => 'c1', 'type' => 'condition', 'data' => ['expression' => 'state.order != null and (state.order.unpaid_amount ?? 0) >= 500000']],
                    ['id' => 'a1', 'type' => 'handoff_escalate', 'data' => ['mode' => 'approval', 'approval_message' => 'Công nợ {{ state.order.order_code }}: {{ state.order.unpaid_amount }}đ.']],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'c1'],
                    ['id' => 'e2', 'source' => 'c1', 'sourceHandle' => 'true', 'target' => 'a1'],
                ],
            ],
        );

        // Workflow báo cáo công nợ định kỳ của Payment
        $debtReportWf = $this->createPublishedWorkflow(
            'wf_w10_payment_debt_report',
            PaymentWorkflowRegistrar::TRIGGER_DEBT_REPORT_SCHEDULED,
            'order',
            [
                'nodes' => [
                    ['id' => 't1', 'type' => 'trigger', 'data' => ['trigger_type' => PaymentWorkflowRegistrar::TRIGGER_DEBT_REPORT_SCHEDULED]],
                    ['id' => 'c1', 'type' => 'condition', 'data' => ['expression' => 'state.debt_summary != null and (state.debt_summary.total_unpaid_amount ?? 0) > 0']],
                    ['id' => 'a1', 'type' => 'handoff_escalate', 'data' => ['mode' => 'approval', 'approval_message' => 'Tổng công nợ: {{ state.debt_summary.total_unpaid_amount }}đ ({{ state.debt_summary.total_unpaid_orders }} đơn).']],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'c1'],
                    ['id' => 'e2', 'source' => 'c1', 'sourceHandle' => 'true', 'target' => 'a1'],
                ],
            ],
        );

        $orderScanner = app(OrderWorkflowTriggerService::class);
        $draftRes = $orderScanner->scanDraftUnconfirmedOrders(24);
        $this->assertSame(1, $draftRes['scanned']);
        $this->assertSame(1, $draftRes['dispatched']);
        $this->assertSame(WorkflowRunStatus::WaitingApproval->value, $draftRes['runs'][0]['status']);
        $this->assertSame('ODR-W10-DRAFT-OLD', $draftRes['runs'][0]['state']['order']['order_code']);

        // Quét lại lần 2 -> không tạo phiên trùng vì phiên của $oldDraft vẫn đang mở
        $draftRes2 = $orderScanner->scanDraftUnconfirmedOrders(24);
        $this->assertSame(0, $draftRes2['dispatched']);

        $unpaidRes = $orderScanner->scanCompletedUnpaidOrders(1);
        $this->assertSame(1, $unpaidRes['scanned']);
        $this->assertSame(1, $unpaidRes['dispatched']);
        $this->assertSame(700000.0, (float) $unpaidRes['runs'][0]['state']['order']['unpaid_amount']);
        $this->assertSame($unpaidOrder->id, (int) $unpaidRes['runs'][0]['state']['order']['id']);

        // Chạy lệnh Artisan order:scan-workflow-triggers -> xanh & không nhân bản run
        $this->assertSame(0, Artisan::call('order:scan-workflow-triggers'));
        $this->assertSame(1, AiWorkflowRun::query()->where('workflow_id', $draftWf->id)->count());
        $this->assertSame(1, AiWorkflowRun::query()->where('workflow_id', $unpaidWf->id)->count());

        // Payment debt summary report + lệnh Artisan
        $paymentService = app(PaymentDebtWorkflowService::class);
        $debtRes = $paymentService->dispatchDebtSummaryReport();
        $this->assertSame(1, $debtRes['debt_summary']['total_unpaid_orders']);
        $this->assertSame(700000.0, (float) $debtRes['debt_summary']['total_unpaid_amount']);
        $this->assertSame(1, $debtRes['dispatched']);
        $this->assertSame(1, AiWorkflowRun::query()->where('workflow_id', $debtReportWf->id)->count());
        $this->assertSame(0, Artisan::call('payment:dispatch-debt-workflow-report'));
    }

    public function test_content_planner_campaign_trigger_and_multi_agent_template_validate_and_run(): void
    {
        // 1. Kiểm định mẫu pipeline Đa Agent (Nghiên cứu -> Viết bài -> Tạo ảnh -> Cổng duyệt -> Đăng đa kênh)
        $validator = app(WorkflowGraphValidator::class);
        $multiAgentGraph = [
            'nodes' => [
                ['id' => 't1', 'type' => 'trigger', 'data' => ['trigger_type' => ContentWorkflowRegistrar::TRIGGER_CAMPAIGN_SCHEDULED]],
                [
                    'id'   => 'a1_research',
                    'type' => 'agent_step',
                    'data' => ['agent_code' => 'studio.central_assistant', 'prompt_template' => 'Nghiên cứu {{ slots.topic }}'],
                ],
                [
                    'id'   => 'a2_writer',
                    'type' => 'agent_step',
                    'data' => ['agent_code' => 'writing_style.writer', 'prompt_template' => 'Viết bài {{ slots.topic }}'],
                ],
                [
                    'id'   => 'a3_visual',
                    'type' => 'agent_step',
                    'data' => ['agent_code' => 'visual_style.art_director', 'prompt_template' => 'Tạo ảnh {{ slots.topic }}'],
                ],
                [
                    'id'   => 'g1_approval',
                    'type' => 'handoff_escalate',
                    'data' => ['mode' => 'approval', 'approval_message' => 'Duyệt chiến dịch {{ slots.topic }}'],
                ],
                [
                    'id'   => 'a4_publish',
                    'type' => 'agent_step',
                    'data' => ['agent_code' => 'studio.central_assistant', 'prompt_template' => 'Đăng đa kênh {{ slots.target_channels }}'],
                ],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'a1_research'],
                ['id' => 'e2', 'source' => 'a1_research', 'sourceHandle' => 'next', 'target' => 'a2_writer'],
                ['id' => 'e3', 'source' => 'a2_writer', 'sourceHandle' => 'next', 'target' => 'a3_visual'],
                ['id' => 'e4', 'source' => 'a3_visual', 'sourceHandle' => 'next', 'target' => 'g1_approval'],
                ['id' => 'e5', 'source' => 'g1_approval', 'sourceHandle' => 'approved', 'target' => 'a4_publish'],
            ],
        ];
        $this->assertSame([], $validator->validateForPublish($multiAgentGraph));

        // 2. Chạy thực tế CampaignWorkflowDispatcherService với sơ đồ deterministic (0 gọi LLM) qua Approval Gate
        $this->createPublishedWorkflow(
            'wf_w10_campaign_flow',
            ContentWorkflowRegistrar::TRIGGER_CAMPAIGN_SCHEDULED,
            'content',
            [
                'nodes' => [
                    ['id' => 't1', 'type' => 'trigger', 'data' => ['trigger_type' => ContentWorkflowRegistrar::TRIGGER_CAMPAIGN_SCHEDULED]],
                    ['id' => 'c1', 'type' => 'condition', 'data' => ['expression' => 'state.campaign != null and str_contains(state.campaign.topic, "ly nhựa")']],
                    ['id' => 'g1', 'type' => 'handoff_escalate', 'data' => ['mode' => 'approval', 'approval_message' => 'Chờ duyệt bài {{ slots.topic }} cho {{ slots.target_channels }}.']],
                    ['id' => 'done', 'type' => 'handoff_escalate', 'data' => ['mode' => 'escalate', 'reason' => 'Đã duyệt đăng đa kênh {{ slots.target_channels }}.']],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'c1'],
                    ['id' => 'e2', 'source' => 'c1', 'sourceHandle' => 'true', 'target' => 'g1'],
                    ['id' => 'e3', 'source' => 'g1', 'sourceHandle' => 'approved', 'target' => 'done'],
                ],
            ],
        );

        $dispatchRes = app(CampaignWorkflowDispatcherService::class)->dispatchCampaignSlot([
            'campaign_id'     => 10,
            'slot_id'         => 501,
            'topic'           => 'Bí quyết chọn in ly nhựa PP mùa hè cho quán trà sữa',
            'target_channels' => ['blog', 'facebook', 'zalo'],
        ]);

        $this->assertSame(1, $dispatchRes['dispatched']);
        $runId = (int) $dispatchRes['runs'][0]['run_id'];
        $this->assertSame(WorkflowRunStatus::WaitingApproval->value, $dispatchRes['runs'][0]['status']);
        $this->assertStringContainsString('blog, facebook, zalo', $dispatchRes['runs'][0]['replies'][0]['text']);

        // Duyệt cổng -> chạy nốt nhánh xuất bản
        $run = AiWorkflowRun::query()->findOrFail($runId);
        $approved = app(AiWorkflowRunService::class)->approveRun($run, 'approved', 'OK cho đăng');
        $this->assertSame(WorkflowRunStatus::Escalated->value, $approved['result']['status']);
    }
}
