<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Ai\Tools\ExecutiveSummaryTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Services\Report\ExecutiveSummaryExecutor;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\TaskCenter\Models\AiUsageLog;
use Modules\TaskCenter\Models\SystemAlert;
use Modules\TaskCenter\Models\SystemTaskRun;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 2 Center Agent — Tool `studio.executive_summary`
 * tổng hợp số liệu `COUNT`/`SUM` đa module (`order`, `omni_inbox`, `task_center`, `customer`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(): Khởi tạo bộ quyền Spatie cho guard `admin`.
 * - makeAdmin(array $permissions): Tạo User admin giả lập kèm quyền chỉ định.
 * - test_registry_and_tool_are_wired_across_all_four_modules(): Kiểm tra đăng ký đủ 4 provider & tool.
 * - test_executor_computes_accurate_aggregates_for_all_domains_and_optional_dates(): Kiểm tra tổng hợp số liệu chính xác & lọc ngày tùy chọn.
 * - test_executor_enforces_per_module_permissions_and_validates_dates(): Kiểm tra phân quyền từng domain & validate định dạng ngày.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - Input: Fixture DB SQLite in-memory cho Order, OmniInbox, TaskCenter, Customer và AgentExecutionContext.
 * - Output: PHPUnit assertions xác nhận độ chính xác số liệu, loại trừ Phòng Train và kiểm soát quyền RBAC.
 * =====================================================================
 */
class ExecutiveSummaryToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'agent.view',
            'order.view',
            'omni_inbox.view',
            'task-center.view',
            'customer.view',
        ] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    /**
     * @param  list<string>  $permissions
     */
    protected function makeAdmin(array $permissions): User
    {
        $user = User::query()->create([
            'name'      => 'Executive Report Admin',
            'email'     => 'exec-summary-' . uniqid() . '@example.com',
            'password'  => Hash::make('secret123'),
            'is_active' => true,
        ]);

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    public function test_registry_and_tool_are_wired_across_all_four_modules(): void
    {
        /** @var ReportMetricRegistryContract $metricRegistry */
        $metricRegistry = app(ReportMetricRegistryContract::class);
        foreach (['customer', 'customer_stock', 'inventory', 'omni_inbox', 'order', 'payment', 'shipping', 'task_center'] as $key) {
            $this->assertContains($key, $metricRegistry->keys());
        }

        /** @var AgentToolRegistryContract $toolRegistry */
        $toolRegistry = app(AgentToolRegistryContract::class);
        $tool = $toolRegistry->get(ExecutiveSummaryTool::KEY);
        $this->assertInstanceOf(ExecutiveSummaryTool::class, $tool);
        $this->assertNull($tool->requiredPermission());
    }

    public function test_executor_computes_accurate_aggregates_for_all_domains_and_optional_dates(): void
    {
        $owner = $this->makeAdmin(['order.view', 'omni_inbox.view', 'task-center.view', 'customer.view']);

        // 1. Customer & Order fixtures (1 đang sản xuất trễ hẹn nợ 3tr5, 1 hoàn thành trả đủ 2tr hôm qua, 1 đã hủy 9tr).
        $crmCustomer = Customer::query()->create([
            'name'       => 'Khách CRM 1',
            'phone'      => '0909333444',
            'is_active'  => true,
            'last_order' => now(),
        ]);

        $todayOrder = Order::query()->create([
            'order_code'           => 'ORD-TODAY-1',
            'customer_id'          => $crmCustomer->id,
            'status'               => OrderStatus::Processing->value,
            'payment_status'       => OrderPaymentStatus::Partial->value,
            'subtotal'             => 5000000,
            'total_amount'         => 5000000,
            'paid_amount'          => 1500000,
            'expected_delivery_at' => now()->subHours(5),
        ]);

        $yesterdayOrder = Order::query()->create([
            'order_code'     => 'ORD-YEST-2',
            'customer_id'    => $crmCustomer->id,
            'status'         => OrderStatus::Completed->value,
            'payment_status' => OrderPaymentStatus::Paid->value,
            'subtotal'       => 2000000,
            'total_amount'   => 2000000,
            'paid_amount'    => 2000000,
        ]);
        $yesterdayOrder->forceFill(['created_at' => now()->subDays(2)])->save();

        Order::query()->create([
            'order_code'     => 'ORD-CANCEL-3',
            'customer_id'    => $crmCustomer->id,
            'status'         => OrderStatus::Cancelled->value,
            'payment_status' => OrderPaymentStatus::Unpaid->value,
            'subtotal'       => 9000000,
            'total_amount'   => 9000000,
            'paid_amount'    => 0,
        ]);

        // 2. OmniInbox fixtures (1 escalate + unread 4 + draft, 1 bình thường won, 1 Phòng Train bị loại trừ).
        $channel = InboxChannel::query()->create([
            'code'       => 'zalo-summary-' . uniqid(),
            'platform'   => InboxPlatform::ZaloPersonal->value,
            'name'       => 'Zalo Tổng',
            'created_by' => $owner->id,
        ]);
        $c1 = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'cust1_' . uniqid(),
            'display_name'     => 'Khách A',
        ]);
        $c2 = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'cust2_' . uniqid(),
            'display_name'     => 'Khách B',
        ]);
        $cTrain = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'train_' . uniqid(),
            'display_name'     => 'Phòng Train',
        ]);

        $conv1 = InboxConversation::query()->create([
            'inbox_channel_id'      => $channel->id,
            'inbox_contact_id'      => $c1->id,
            'status'                => 'open',
            'ai_mode'               => ConversationAiMode::AiDraft->value,
            'outcome'               => ConversationOutcome::Unknown->value,
            'unread_count'          => 4,
            'needs_human_attention' => true,
            'pending_ai_draft_text' => 'Nháp báo giá 1000 ly',
            'is_training'           => false,
        ]);
        InboxConversation::query()->create([
            'inbox_channel_id'      => $channel->id,
            'inbox_contact_id'      => $c2->id,
            'status'                => 'resolved',
            'ai_mode'               => ConversationAiMode::AiAuto->value,
            'outcome'               => ConversationOutcome::Won->value,
            'unread_count'          => 0,
            'needs_human_attention' => false,
            'is_training'           => false,
        ]);
        // Phòng Train phải hoàn toàn không bị cộng vào số liệu.
        InboxConversation::query()->create([
            'inbox_channel_id'      => $channel->id,
            'inbox_contact_id'      => $cTrain->id,
            'status'                => 'open',
            'ai_mode'               => ConversationAiMode::AiAuto->value,
            'unread_count'          => 99,
            'needs_human_attention' => true,
            'is_training'           => true,
        ]);

        InboxMessage::query()->create([
            'conversation_id' => $conv1->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Báo giá ly nhựa',
            'sent_at'         => now(),
        ]);
        InboxMessage::query()->create([
            'conversation_id' => $conv1->id,
            'direction'       => MessageDirection::Outbound->value,
            'sender_type'     => MessageSenderType::AiAuto->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Dạ em gửi giá ạ',
            'sent_at'         => now(),
        ]);

        // 3. TaskCenter fixtures (1 running, 1 failed, 1 critical alert unread, 2 usage logs).
        SystemTaskRun::query()->create([
            'id'         => (string) Str::uuid(),
            'dedupe_key' => 'exec_sum_running_' . uniqid(),
            'module'     => 'omni_inbox',
            'task_type'  => 'ai_learning',
            'title'      => 'Job đang chạy',
            'status'     => SystemTaskRun::STATUS_RUNNING,
            'progress'   => 50,
        ]);
        SystemTaskRun::query()->create([
            'id'         => (string) Str::uuid(),
            'dedupe_key' => 'exec_sum_failed_' . uniqid(),
            'module'     => 'omni_inbox',
            'task_type'  => 'ai_learning',
            'title'      => 'Job lỗi',
            'status'     => SystemTaskRun::STATUS_FAILED,
            'progress'   => 20,
        ]);
        SystemAlert::query()->create([
            'severity' => SystemAlert::SEV_CRITICAL,
            'category' => 'ai',
            'title'    => 'Hết quota API',
            'message'  => 'Cần kiểm tra key',
        ]);
        AiUsageLog::query()->create([
            'provider'           => 'xpiki',
            'model'              => 'claude-sonnet-5-5',
            'capability'         => AiUsageLog::CAP_TEXT,
            'input_units'        => 1000,
            'output_units'       => 300,
            'estimated_cost_usd' => 0.015,
        ]);
        AiUsageLog::query()->create([
            'provider'           => 'xpiki',
            'model'              => 'gpt-6.2-astra',
            'capability'         => AiUsageLog::CAP_VISION,
            'input_units'        => 500,
            'output_units'       => 100,
            'estimated_cost_usd' => 0.005,
        ]);

        // 4. Customer fixture đã tạo ở bước 1 để gắn cho 3 đơn hàng.

        /** @var ExecutiveSummaryExecutor $executor */
        $executor = app(ExecutiveSummaryExecutor::class);
        $ctx = new AgentExecutionContext(userId: $owner->id);

        // A. Gọi snapshot tổng (không truyền from/to).
        $all = $executor->execute([], $ctx);
        $this->assertTrue($all['ok']);
        $this->assertNull($all['range']['from']);
        $this->assertNull($all['range']['to']);

        $orderMetrics = $all['sections']['order']['metrics'];
        $this->assertSame(1, $orderMetrics['backlog_snapshot']['active_orders_count']);
        $this->assertSame(1, $orderMetrics['backlog_snapshot']['overdue_delivery_count']);
        $this->assertSame(1, $orderMetrics['backlog_snapshot']['unpaid_orders_count']);
        $this->assertSame(3500000.0, $orderMetrics['backlog_snapshot']['outstanding_debt_amount']);
        $this->assertSame(7000000.0, $orderMetrics['orders_summary']['gross_revenue']);
        $this->assertSame(3500000.0, $orderMetrics['orders_summary']['collected_amount']);
        $this->assertSame(1, $orderMetrics['orders_summary']['cancelled_count']);

        $inboxMetrics = $all['sections']['omni_inbox']['metrics'];
        $this->assertSame(2, $inboxMetrics['inbox_snapshot']['total_conversations']);
        $this->assertSame(1, $inboxMetrics['inbox_snapshot']['open_conversations']);
        $this->assertSame(1, $inboxMetrics['inbox_snapshot']['needs_human_attention_count']);
        $this->assertSame(1, $inboxMetrics['inbox_snapshot']['unread_conversations_count']);
        $this->assertSame(4, $inboxMetrics['inbox_snapshot']['total_unread_messages']);
        $this->assertSame(1, $inboxMetrics['inbox_snapshot']['pending_ai_drafts_count']);
        $this->assertSame(1, $inboxMetrics['activity_summary']['outcome_won_count']);
        $this->assertSame(1, $inboxMetrics['activity_summary']['customer_messages_count']);
        $this->assertSame(1, $inboxMetrics['activity_summary']['ai_auto_messages_count']);

        $taskMetrics = $all['sections']['task_center']['metrics'];
        $this->assertSame(1, $taskMetrics['tasks_snapshot']['active_jobs_count']);
        $this->assertSame(1, $taskMetrics['tasks_snapshot']['failed_jobs_count']);
        $this->assertSame(1, $taskMetrics['unread_alerts']['critical']);
        $this->assertSame(0.02, $taskMetrics['ai_usage']['total_cost_usd']);
        $this->assertSame(2, $taskMetrics['ai_usage']['calls_count']);

        $custMetrics = $all['sections']['customer']['metrics'];
        $this->assertSame(1, $custMetrics['total_customers']);
        $this->assertSame(1, $custMetrics['active_customers']);

        // B. Lọc theo ngày hôm nay -> chỉ lấy $todayOrder (5.000.000), backlog vẫn giữ đầy đủ.
        $todayStr = now()->toDateString();
        $todayOnly = $executor->execute([
            'domains' => ['order'],
            'from'    => $todayStr,
            'to'      => $todayStr,
        ], $ctx);
        $this->assertTrue($todayOnly['ok']);
        $this->assertSame(5000000.0, $todayOnly['sections']['order']['metrics']['orders_summary']['gross_revenue']);
    }

    public function test_executor_enforces_per_module_permissions_and_validates_dates(): void
    {
        $orderOnlyUser = $this->makeAdmin(['order.view']);
        $ctx = new AgentExecutionContext(userId: $orderOnlyUser->id);

        /** @var ExecutiveSummaryExecutor $executor */
        $executor = app(ExecutiveSummaryExecutor::class);

        $res = $executor->execute([], $ctx);
        $this->assertTrue($res['ok']);
        $this->assertTrue($res['sections']['order']['ok']);
        $this->assertFalse($res['sections']['omni_inbox']['ok']);
        $this->assertSame('permission_denied', $res['sections']['omni_inbox']['error']);
        $this->assertFalse($res['sections']['task_center']['ok']);
        $this->assertSame('permission_denied', $res['sections']['task_center']['error']);

        // Sai định dạng ngày -> ok: false.
        $badDate = $executor->execute(['from' => '14-12-2026'], $ctx);
        $this->assertFalse($badDate['ok']);
        $this->assertSame('invalid_from_date', $badDate['error']);

        $swappedRange = $executor->execute(['from' => '2026-12-15', 'to' => '2026-12-10'], $ctx);
        $this->assertFalse($swappedRange['ok']);
        $this->assertSame('invalid_date_range', $swappedRange['error']);
    }
}
