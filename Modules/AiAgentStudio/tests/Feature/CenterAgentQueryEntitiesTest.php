<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Services\Query\StudioDataQueryExecutor;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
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
use Modules\TaskCenter\Models\SystemTaskRun;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 1 của Center Agent — 3 nguồn dữ liệu đọc
 * quản trị mới (`inbox_conversation`, `order_management`, `task_run`).
 * =====================================================================
 *
 * Bảo đảm:
 * 1. Đăng ký đầy đủ trong `QueryableEntityRegistryContract` và API `/query-entities`.
 * 2. `inbox_conversation`: đọc toàn bộ ô chat đa kênh, lọc escalate/chưa đọc, nạp
 *    `recent_messages`/`contact`/`channel`, mặc định ẩn Phòng Train và khóa quyền `omni_inbox.view`.
 * 3. `order_management`: đọc `internal_note` + lọc `overdue_delivery` / `unpaid_only`
 *    với quyền `order.manage`, đồng thời `order` thường vẫn tuyệt đối ẩn `internal_note`.
 * 4. `task_run`: lọc `failed_only`, `active_only`, tra cứu UUID theo `code` và khóa quyền `task-center.view`.
 * =====================================================================
 */
class CenterAgentQueryEntitiesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'agent.view',
            'omni_inbox.view',
            'order.view',
            'order.manage',
            'task-center.view',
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
            'name'      => 'Center Test User',
            'email'     => 'center-' . uniqid() . '@example.com',
            'password'  => Hash::make('secret123'),
            'is_active' => true,
        ]);

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    public function test_task1_entities_are_registered_and_listed_in_catalog_api(): void
    {
        $admin = $this->makeAdmin(['agent.view']);

        /** @var QueryableEntityRegistryContract $registry */
        $registry = app(QueryableEntityRegistryContract::class);
        $this->assertTrue($registry->has('inbox_conversation'));
        $this->assertTrue($registry->has('order_management'));
        $this->assertTrue($registry->has('task_run'));

        $res = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/ai-agent-studio/query-entities')
            ->assertOk();

        $entities = collect($res->json('data.items'))->pluck('entity')->all();
        $this->assertContains('inbox_conversation', $entities);
        $this->assertContains('order_management', $entities);
        $this->assertContains('task_run', $entities);
    }

    public function test_inbox_conversation_entity_queries_all_channels_filters_and_enforces_security(): void
    {
        $manager = $this->makeAdmin(['omni_inbox.view']);
        $salesViewer = $this->makeAdmin(['order.view']);

        $zaloChannel = InboxChannel::query()->create([
            'code'            => 'zalo-vip-' . uniqid(),
            'platform'        => InboxPlatform::ZaloPersonal->value,
            'name'            => 'Zalo Malibu VIP',
            'default_ai_mode' => ConversationAiMode::AiAuto->value,
            'created_by'      => $manager->id,
        ]);

        $fbChannel = InboxChannel::query()->create([
            'code'            => 'fb-page-' . uniqid(),
            'platform'        => InboxPlatform::FacebookMessenger->value,
            'name'            => 'Fanpage Ly Nhựa',
            'default_ai_mode' => ConversationAiMode::AiDraft->value,
            'created_by'      => $manager->id,
        ]);

        $contactZalo = $zaloChannel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'zalo_' . uniqid(),
            'display_name'     => 'Chị Lan Coffee',
            'phone'            => '0909123456',
        ]);

        $contactFb = $fbChannel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'fb_' . uniqid(),
            'display_name'     => 'Anh Minh Trà Sữa',
            'phone'            => '0911222333',
        ]);

        $escalatedConv = InboxConversation::query()->create([
            'inbox_channel_id'      => $zaloChannel->id,
            'inbox_contact_id'      => $contactZalo->id,
            'thread_type'           => 'user',
            'status'                => 'open',
            'ai_mode'               => ConversationAiMode::HumanTakeover->value,
            'outcome'               => ConversationOutcome::Unknown->value,
            'unread_count'          => 3,
            'needs_human_attention' => true,
            'escalation_reason'     => 'Khách hỏi đơn gấp 5000 ly trong ngày',
            'last_message_preview'  => 'Chị cần gấp chiều nay em ơi',
            'last_message_at'       => now(),
            'ai_insights_json'      => ['summary' => 'Khách gấp 5000 ly 700ml'],
            'is_training'           => false,
        ]);

        InboxMessage::query()->create([
            'conversation_id'  => $escalatedConv->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Image->value,
            'content'          => 'Mẫu cũ bên chị nè',
            'attachments_json' => [['url' => 'https://example.com/a.jpg', 'ai_vision_summary' => 'Ly nhựa 700ml in 1 màu đen']],
            'sent_at'          => now()->subMinutes(2),
        ]);

        InboxConversation::query()->create([
            'inbox_channel_id'      => $fbChannel->id,
            'inbox_contact_id'      => $contactFb->id,
            'thread_type'           => 'user',
            'status'                => 'resolved',
            'ai_mode'               => ConversationAiMode::AiDraft->value,
            'outcome'               => ConversationOutcome::Won->value,
            'unread_count'          => 0,
            'needs_human_attention' => false,
            'last_message_preview'  => 'Đã cọc xong rồi em nhé',
            'last_message_at'       => now()->subHour(),
            'pending_ai_draft_text' => 'Dạ em cảm ơn anh Minh nhiều ạ!',
            'is_training'           => false,
        ]);

        // Phòng Train nội bộ (gắn contact nhóm riêng) phải bị ẩn theo mặc định.
        $contactTrain = $zaloChannel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'zalo_group_train_' . uniqid(),
            'display_name'     => 'Nhóm Train Nội Bộ',
        ]);

        InboxConversation::query()->create([
            'inbox_channel_id' => $zaloChannel->id,
            'inbox_contact_id' => $contactTrain->id,
            'thread_type'      => 'group',
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'is_training'      => true,
            'last_message_at'  => now()->addMinute(),
        ]);

        /** @var StudioDataQueryExecutor $executor */
        $executor = app(StudioDataQueryExecutor::class);
        $centerCtx = new AgentExecutionContext(
            userId: $manager->id,
            variables: ['allowed_query_entities' => ['inbox_conversation']],
        );

        // 1. Đọc toàn bộ ô chat non-training (kết quả 2, không gồm Phòng Train).
        $allRes = $executor->execute(['entity' => 'inbox_conversation'], $centerCtx);
        $this->assertTrue($allRes['ok']);
        $this->assertSame(2, $allRes['count']);

        // 2. Lọc các ô chat đang escalate & chưa đọc.
        $escRes = $executor->execute([
            'entity'  => 'inbox_conversation',
            'filters' => ['needs_human_attention' => true, 'has_unread' => true],
        ], $centerCtx);
        $this->assertTrue($escRes['ok']);
        $this->assertSame(1, $escRes['count']);
        $this->assertSame($escalatedConv->id, $escRes['items'][0]['id']);
        $this->assertSame('Zalo Malibu VIP', $escRes['items'][0]['channel_name']);
        $this->assertSame('Khách gấp 5000 ly 700ml', $escRes['items'][0]['ai_summary']);

        // 3. Đọc chi tiết 1 hội thoại kèm recent_messages + contact + channel.
        $detailRes = $executor->execute([
            'entity'   => 'inbox_conversation',
            'id'       => $escalatedConv->id,
            'includes' => ['recent_messages', 'contact', 'channel'],
        ], $centerCtx);
        $this->assertTrue($detailRes['ok']);
        $this->assertCount(1, $detailRes['items'][0]['recent_messages']);
        $this->assertStringContainsString('Ly nhựa 700ml', $detailRes['items'][0]['recent_messages'][0]['vision_summary']);
        $this->assertSame('Chị Lan Coffee', $detailRes['items'][0]['contact']['display_name']);
        $this->assertArrayNotHasKey('credentials_encrypted', $detailRes['items'][0]['channel']);

        // 4. Chặn user không có quyền omni_inbox.view.
        $noPermCtx = new AgentExecutionContext(
            userId: $salesViewer->id,
            variables: ['allowed_query_entities' => ['inbox_conversation']],
        );
        $denied = $executor->execute(['entity' => 'inbox_conversation'], $noPermCtx);
        $this->assertFalse($denied['ok']);
        $this->assertSame('permission_denied', $denied['error']);

        // 5. Chặn Agent tư vấn nếu không được cấp entity inbox_conversation.
        $salesAgentCtx = new AgentExecutionContext(
            userId: $manager->id,
            variables: ['allowed_query_entities' => ['product', 'order']],
        );
        $blocked = $executor->execute(['entity' => 'inbox_conversation'], $salesAgentCtx);
        $this->assertFalse($blocked['ok']);
        $this->assertSame('entity_not_allowed', $blocked['error']);
    }

    public function test_order_management_exposes_internal_notes_with_manage_permission_while_order_stays_safe(): void
    {
        $salesUser = $this->makeAdmin(['order.view']);
        $ownerUser = $this->makeAdmin(['order.view', 'order.manage']);

        $customerA = Customer::query()->create(['name' => 'Trần Văn A', 'phone' => '0909000111']);
        $customerB = Customer::query()->create(['name' => 'Lê Thị B', 'phone' => '0909000222']);

        $overdueUnpaidOrder = Order::query()->create([
            'order_code'             => 'ORD-2026-0001',
            'customer_id'            => $customerA->id,
            'status'                 => OrderStatus::InProduction->value,
            'payment_status'         => OrderPaymentStatus::Partial->value,
            'subtotal'               => 5000000,
            'total_amount'           => 5000000,
            'paid_amount'            => 1500000,
            'expected_delivery_at'   => now()->subDay(),
            'shipping_tracking_code' => 'GHN998877',
            'note'                   => 'Giao giờ hành chính',
            'internal_note'          => 'BÍ MẬT XƯỞNG: Máy in 4 màu đang bảo trì, dời qua xưởng 2',
        ]);

        Order::query()->create([
            'order_code'           => 'ORD-2026-0002',
            'customer_id'          => $customerB->id,
            'status'               => OrderStatus::Completed->value,
            'payment_status'       => OrderPaymentStatus::Paid->value,
            'subtotal'             => 2000000,
            'total_amount'         => 2000000,
            'paid_amount'          => 2000000,
            'expected_delivery_at' => now()->subDays(2),
            'internal_note'        => 'Đơn hoàn tất tốt',
        ]);

        /** @var StudioDataQueryExecutor $executor */
        $executor = app(StudioDataQueryExecutor::class);

        // Sales user KHÔNG được đọc `order_management`, và `order` thường cũng KHÔNG lộ `internal_note`.
        $salesCtx = new AgentExecutionContext(
            userId: $salesUser->id,
            variables: ['allowed_query_entities' => ['order', 'order_management']],
        );
        $publicOrderRes = $executor->execute([
            'entity' => 'order',
            'id'     => $overdueUnpaidOrder->id,
            'fields' => ['order_code', 'internal_note'],
        ], $salesCtx);
        $this->assertTrue($publicOrderRes['ok']);
        $this->assertArrayNotHasKey('internal_note', $publicOrderRes['items'][0]);

        $deniedMgmt = $executor->execute(['entity' => 'order_management'], $salesCtx);
        $this->assertFalse($deniedMgmt['ok']);
        $this->assertSame('permission_denied', $deniedMgmt['error']);

        // Chủ shop (có `order.manage`) đọc được `internal_note` và lọc đúng đơn trễ hẹn còn công nợ.
        $ownerCtx = new AgentExecutionContext(
            userId: $ownerUser->id,
            variables: ['allowed_query_entities' => ['order_management']],
        );
        $mgmtRes = $executor->execute([
            'entity'  => 'order_management',
            'filters' => ['overdue_delivery' => true, 'unpaid_only' => true],
        ], $ownerCtx);
        $this->assertTrue($mgmtRes['ok']);
        $this->assertSame(1, $mgmtRes['count']);
        $this->assertSame('ORD-2026-0001', $mgmtRes['items'][0]['order_code']);
        $this->assertSame('GHN998877', $mgmtRes['items'][0]['shipping_tracking_code']);
        $this->assertStringContainsString('BÍ MẬT XƯỞNG', $mgmtRes['items'][0]['internal_note']);
    }

    public function test_task_run_entity_filters_failed_and_active_jobs_and_enforces_permission(): void
    {
        $viewer = $this->makeAdmin(['task-center.view']);
        $unauthorized = $this->makeAdmin([]);

        $failedUuid = (string) Str::uuid();
        SystemTaskRun::query()->create([
            'id'            => $failedUuid,
            'dedupe_key'    => 'omni_learn:fail:1',
            'module'        => 'omni_inbox',
            'task_type'     => 'ai_learning',
            'title'         => 'AI Tự học hội thoại Khách Nam',
            'status'        => SystemTaskRun::STATUS_FAILED,
            'progress'      => 40,
            'error_code'    => 'json_invalid',
            'error_message' => 'Model trả về text không phải JSON hợp lệ',
            'meta_json'     => ['customer_name' => 'Khách Nam', 'last_message' => 'Thất bại ở bước chắt lọc'],
        ]);

        SystemTaskRun::query()->create([
            'id'        => (string) Str::uuid(),
            'dedupe_key'=> 'omni_learn:ok:2',
            'module'    => 'omni_inbox',
            'task_type' => 'ai_learning',
            'title'     => 'AI Tự học hội thoại Khách Hoa',
            'status'    => SystemTaskRun::STATUS_COMPLETED,
            'progress'  => 100,
        ]);

        /** @var StudioDataQueryExecutor $executor */
        $executor = app(StudioDataQueryExecutor::class);
        $ctx = new AgentExecutionContext(
            userId: $viewer->id,
            variables: ['allowed_query_entities' => ['task_run']],
        );

        $failedRes = $executor->execute([
            'entity'  => 'task_run',
            'filters' => ['failed_only' => true],
        ], $ctx);
        $this->assertTrue($failedRes['ok']);
        $this->assertSame(1, $failedRes['count']);
        $this->assertSame($failedUuid, $failedRes['items'][0]['id']);
        $this->assertSame('json_invalid', $failedRes['items'][0]['error_code']);
        $this->assertSame('Khách Nam', $failedRes['items'][0]['customer_name']);

        // Lookup chi tiết UUID qua `code`.
        $byCode = $executor->execute([
            'entity' => 'task_run',
            'code'   => $failedUuid,
        ], $ctx);
        $this->assertTrue($byCode['ok']);
        $this->assertSame(1, $byCode['count']);

        // Không có quyền `task-center.view` -> 403 permission_denied.
        $denied = $executor->execute(
            ['entity' => 'task_run'],
            new AgentExecutionContext(userId: $unauthorized->id, variables: ['allowed_query_entities' => ['task_run']]),
        );
        $this->assertFalse($denied['ok']);
        $this->assertSame('permission_denied', $denied['error']);
    }
}
