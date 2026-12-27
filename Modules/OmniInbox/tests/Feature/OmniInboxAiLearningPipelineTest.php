<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Contracts\Queue\Job as QueueJobContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Adapters\InboxLearningTaskCenterAdapter;
use Modules\OmniInbox\Ai\Learning\ConversationLearningService;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Events\OutboundMessageSent;
use Modules\OmniInbox\Jobs\DistillConversationLearningJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\TaskCenter\Contracts\TaskRunAdapterContract;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test trọn luồng Bước 2B — LLM tự học Q&A,
 * ẩn danh PII trước khi gọi LLM, auto-retry giãn cách không chặn job sau,
 * giữ lỗi trên tab AI Tự Học, bấm Retry tay thành công thì tự biến mất,
 * và kích hoạt tự động qua Event Listener.
 * =====================================================================
 */
class OmniInboxAiLearningPipelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['task-center.view', 'task-center.manage'] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    /**
     * @return array{channel: InboxChannel, contact: InboxContact, conversation: InboxConversation}
     */
    private function seedConversationWithChat(string $suffix = '1'): array
    {
        $channel = InboxChannel::query()->create([
            'code'                => "learn_pipe_{$suffix}",
            'name'                => "Zalo Chủ Shop {$suffix}",
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => "ext_pipe_{$suffix}",
            'status'              => ChannelStatus::Active->value,
            'ai_mode'             => ConversationAiMode::HumanTakeover->value,
            'settings_json'       => [],
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => "u_pipe_{$suffix}",
            'display_name'     => 'Chị Phương',
            'phone'            => '0911222333',
            'address'          => '88 Hai Bà Trưng, Q1, TP.HCM',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
            'ai_mode'          => ConversationAiMode::HumanTakeover->value,
        ]);

        InboxMessage::query()->create([
            'conversation_id'       => $conversation->id,
            'direction'             => MessageDirection::Inbound->value,
            'sender_type'           => MessageSenderType::Customer->value,
            'message_type'          => MessageType::Text->value,
            'content'               => 'Shop ơi Chị Phương 0911222333 muốn in 500 hộp giấy Ivory giao 88 Hai Bà Trưng, Q1, TP.HCM giá sao?',
            'delivery_status'       => MessageDeliveryStatus::Delivered->value,
            'platform_payload_json' => ['sender_role' => 'customer', 'sender_name' => 'Chị Phương'],
            'sent_at'               => now()->subMinutes(5),
        ]);

        InboxMessage::query()->create([
            'conversation_id'       => $conversation->id,
            'direction'             => MessageDirection::Outbound->value,
            'sender_type'           => MessageSenderType::Staff->value,
            'message_type'          => MessageType::Text->value,
            'content'               => 'Dạ 500 hộp Ivory 350gsm cán màng giá 4.500đ/hộp, miễn phí thiết kế, giao trong 4 ngày ạ.',
            'delivery_status'       => MessageDeliveryStatus::Sent->value,
            'platform_payload_json' => ['sender_role' => 'owner', 'sender_name' => 'Chủ shop'],
            'sent_at'               => now()->subMinutes(4),
        ]);

        return compact('channel', 'contact', 'conversation');
    }

    public function test_learning_adapter_is_registered_with_ai_learning_category_and_retryable(): void
    {
        /** @var TaskRunAdapterRegistry $registry */
        $registry = app(TaskRunAdapterRegistry::class);

        $this->assertTrue($registry->has(
            InboxLearningTaskCenterAdapter::MODULE,
            InboxLearningTaskCenterAdapter::TASK_TYPE,
        ));

        $meta = $registry->meta(
            InboxLearningTaskCenterAdapter::MODULE,
            InboxLearningTaskCenterAdapter::TASK_TYPE,
        );

        $this->assertSame(TaskRunAdapterContract::CATEGORY_AI_LEARNING, $meta['category']);
        $this->assertTrue($meta['retryable']);
    }

    public function test_distill_masks_pii_before_llm_saves_pending_qa_and_prevents_duplicates(): void
    {
        ['conversation' => $conv] = $this->seedConversationWithChat('distill');
        Event::fake([ConversationUpdated::class]);

        $capturedPrompt = '';
        $gateway = Mockery::mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')
            ->once()
            ->andReturnUsing(function (AiStructuredRequest $req) use (&$capturedPrompt): AiStructuredResponse {
                $capturedPrompt = (string) ($req->messages[1]['content'] ?? '');

                return new AiStructuredResponse(
                    text: '',
                    data: [
                        'has_valuable_qa' => true,
                        'examples'        => [[
                            'category'          => 'bao_gia',
                            'customer_question' => 'Báo giá in 500 hộp giấy Ivory cán màng',
                            'staff_answer'      => '500 hộp giấy Ivory 350gsm cán màng giá 4.500đ/hộp, miễn phí thiết kế, giao trong 4 ngày.',
                            'tags'              => ['hộp giấy', 'ivory', 'báo giá'],
                        ]],
                    ],
                    remoteModelId: 'gemini-2.5-flash',
                    providerKey: 'gemini',
                );
            });
        $this->app->instance(CoreAiGatewayContract::class, $gateway);

        /** @var ConversationLearningService $service */
        $service = app(ConversationLearningService::class);
        $res = $service->distill($conv->id, QaExampleSourceType::OwnerShadow->value);

        // Kiểm tra PII đã bị ẩn danh TRƯỚC khi gửi lên LLM.
        $this->assertStringNotContainsString('0911222333', $capturedPrompt);
        $this->assertStringNotContainsString('Chị Phương', $capturedPrompt);
        $this->assertStringNotContainsString('88 Hai Bà Trưng', $capturedPrompt);
        $this->assertStringContainsString('500 hộp', $capturedPrompt);

        $this->assertSame('extracted', $res['status']);
        $this->assertSame(1, $res['created_count']);
        $this->assertNotNull($conv->fresh()->last_learned_message_id);

        // Pha 1: Q&A rút từ Zalo đi vào Phòng chờ (`ai_knowledge_candidates`), KHÔNG đổ thẳng vào Kho Tri thức chung!
        $candidate = \Modules\AiAgentStudio\Models\AiKnowledgeCandidate::query()->firstOrFail();
        $this->assertSame('pending', $candidate->status->value);
        $this->assertSame(QaExampleSourceType::OwnerShadow->value, $candidate->source_type);
        $this->assertSame('bao_gia', $candidate->category);
        $this->assertTrue($candidate->dynamic_price_risk);
        $this->assertSame(0, AiAgentKnowledgeItem::query()->count());

        Event::assertDispatched(ConversationUpdated::class, static fn (ConversationUpdated $e): bool => $e->reason === 'ai_learning_updated');
    }

    public function test_job_auto_retries_then_fails_on_popup_and_manual_retry_clears_it_on_success(): void
    {
        ['conversation' => $conv] = $this->seedConversationWithChat('retry');

        $admin = User::query()->create([
            'name'     => 'Retry Admin',
            'email'    => 'retry-admin@example.test',
            'password' => Hash::make('secret123'),
        ]);
        $admin->givePermissionTo(['task-center.view', 'task-center.manage']);
        $headers = ['Authorization' => 'Bearer ' . $admin->createToken('t')->plainTextToken];

        Queue::fake();
        /** @var ConversationLearningService $service */
        $service = app(ConversationLearningService::class);
        $taskRun = $service->enqueue($conv, QaExampleSourceType::Manual->value, initiatedBy: $admin->id, forceFullWindow: true);
        $this->assertNotNull($taskRun);

        // 1. Lần thử 1 gặp lỗi mạng tạm thời -> tự release(10) và đưa SystemTaskRun về queued (không chặn job khác).
        $failingGateway = Mockery::mock(CoreAiGatewayContract::class);
        $failingGateway->shouldReceive('executeStructured')
            ->andThrow(AiGatewayException::withCode('timeout', 'Mất kết nối mạng tạm thời'));
        $this->app->instance(CoreAiGatewayContract::class, $failingGateway);

        $jobAttempt1 = new DistillConversationLearningJob(
            taskRunId: $taskRun->id,
            conversationId: $conv->id,
            sourceType: QaExampleSourceType::Manual->value,
        );
        $mockQueueJob1 = Mockery::mock(QueueJobContract::class);
        $mockQueueJob1->shouldReceive('attempts')->andReturn(1);
        $mockQueueJob1->shouldReceive('release')->once()->with(10);
        $jobAttempt1->setJob($mockQueueJob1);
        $jobAttempt1->handle(app(ConversationLearningService::class), app(TaskTrackerContract::class));

        $afterAttempt1 = $taskRun->fresh();
        $this->assertSame(SystemTaskRun::STATUS_QUEUED, $afterAttempt1->status);
        $this->assertStringContainsString('thử lại lần 2/4', (string) ($afterAttempt1->meta_json['last_message'] ?? ''));

        // 2. Lần thử cuối (4/4) vẫn lỗi -> chuyển failed và GIỮ NGUYÊN trên popup AI Tự Học.
        $jobAttempt4 = new DistillConversationLearningJob(
            taskRunId: $taskRun->id,
            conversationId: $conv->id,
            sourceType: QaExampleSourceType::Manual->value,
        );
        $mockQueueJob4 = Mockery::mock(QueueJobContract::class);
        $mockQueueJob4->shouldReceive('attempts')->andReturn(4);
        $mockQueueJob4->shouldNotReceive('release');
        $jobAttempt4->setJob($mockQueueJob4);
        $jobAttempt4->handle(app(ConversationLearningService::class), app(TaskTrackerContract::class));

        $this->assertSame(SystemTaskRun::STATUS_FAILED, $taskRun->fresh()->status);

        $activeBeforeRetry = $this->getJson('/api/v1/admin/task-center/tasks/active', $headers)->assertOk();
        $this->assertSame(1, $activeBeforeRetry->json('data.failed_learning_count'));
        $this->assertContains($taskRun->id, collect($activeBeforeRetry->json('data.items'))->pluck('id')->all());

        // 3. Người dùng bấm Retry tay trên popup -> requeue và đẩy lại Job.
        Queue::fake();
        $this->postJson("/api/v1/admin/task-center/tasks/{$taskRun->id}/retry", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.status', SystemTaskRun::STATUS_QUEUED);
        Queue::assertPushed(DistillConversationLearningJob::class, static fn (DistillConversationLearningJob $j): bool => $j->taskRunId === $taskRun->id);

        // 4. Mạng ổn lại, lần chạy sau thành công -> completed & TỰ BIẾN MẤT khỏi popup AI Tự Học!
        $okGateway = Mockery::mock(CoreAiGatewayContract::class);
        $okGateway->shouldReceive('executeStructured')
            ->once()
            ->andReturn(new AiStructuredResponse(
                text: '',
                data: [
                    'has_valuable_qa' => true,
                    'examples'        => [[
                        'category'          => 'bao_gia',
                        'customer_question' => 'Báo giá 500 hộp giấy Ivory',
                        'staff_answer'      => 'Giá 4.500đ/hộp, miễn phí thiết kế.',
                        'tags'              => ['hộp ivory', 'báo giá'],
                    ]],
                ],
                remoteModelId: 'gemini-2.5-flash',
                providerKey: 'gemini',
            ));
        $this->app->instance(CoreAiGatewayContract::class, $okGateway);

        $jobSuccess = new DistillConversationLearningJob(
            taskRunId: $taskRun->id,
            conversationId: $conv->id,
            sourceType: QaExampleSourceType::Manual->value,
        );
        $jobSuccess->handle(app(ConversationLearningService::class), app(TaskTrackerContract::class));

        $this->assertSame(SystemTaskRun::STATUS_COMPLETED, $taskRun->fresh()->status);
        $this->assertSame(1, \Modules\AiAgentStudio\Models\AiKnowledgeCandidate::query()->where('source_conversation_id', $conv->id)->count());

        $activeAfterSuccess = $this->getJson('/api/v1/admin/task-center/tasks/active', $headers)->assertOk();
        $this->assertSame(0, $activeAfterSuccess->json('data.failed_learning_count'));
        $this->assertNotContains($taskRun->id, collect($activeAfterSuccess->json('data.items'))->pluck('id')->all());
    }

    public function test_event_listeners_enqueue_draft_edit_owner_shadow_debounce_and_won_outcome(): void
    {
        ['conversation' => $conv] = $this->seedConversationWithChat('events');
        Queue::fake();

        // 1. Sửa nháp AI -> xếp hàng ngay source_type = draft_edit.
        $editedMsg = InboxMessage::query()->create([
            'conversation_id'      => $conv->id,
            'direction'            => MessageDirection::Outbound->value,
            'sender_type'          => MessageSenderType::Staff->value,
            'message_type'         => MessageType::Text->value,
            'content'              => 'Dạ 500 hộp giá 4.200đ/hộp (đã giảm cho khách sỉ).',
            'ai_suggested_content' => 'Dạ 500 hộp giá 4.500đ/hộp.',
            'was_ai_edited'        => true,
            'delivery_status'      => MessageDeliveryStatus::Sent->value,
            'sent_at'              => now(),
        ]);

        OutboundMessageSent::dispatch($conv, $editedMsg);
        Queue::assertPushed(DistillConversationLearningJob::class, static fn (DistillConversationLearningJob $j): bool => $j->sourceType === QaExampleSourceType::DraftEdit->value
            && $j->sourceMessageId === $editedMsg->id
            && $j->delay === null);

        // 2. Chủ shop nhắn 2 tin liên tiếp -> không tạo SystemTaskRun `queued` trong lúc chờ 15 phút,
        // chỉ đẩy delayed DistillConversationLearningJob với taskRunId = null.
        $ownerMsg1 = InboxMessage::query()->create([
            'conversation_id'       => $conv->id,
            'direction'             => MessageDirection::Outbound->value,
            'sender_type'           => MessageSenderType::Staff->value,
            'message_type'          => MessageType::Text->value,
            'content'               => 'Bên mình giao nội thành miễn phí nhé.',
            'delivery_status'       => MessageDeliveryStatus::Sent->value,
            'platform_payload_json' => ['sender_role' => 'owner'],
            'sent_at'               => now(),
        ]);
        OutboundMessageSent::dispatch($conv, $ownerMsg1);

        $ownerMsg2 = InboxMessage::query()->create([
            'conversation_id'       => $conv->id,
            'direction'             => MessageDirection::Outbound->value,
            'sender_type'           => MessageSenderType::Staff->value,
            'message_type'          => MessageType::Text->value,
            'content'               => 'Đơn từ 1 triệu tặng thêm 50 tem nhãn ạ.',
            'delivery_status'       => MessageDeliveryStatus::Sent->value,
            'platform_payload_json' => ['sender_role' => 'owner'],
            'sent_at'               => now(),
        ]);
        OutboundMessageSent::dispatch($conv, $ownerMsg2);

        $queuedShadows = SystemTaskRun::query()
            ->where('task_type', InboxLearningTaskCenterAdapter::TASK_TYPE)
            ->where('status', SystemTaskRun::STATUS_QUEUED)
            ->get()
            ->filter(static fn (SystemTaskRun $t): bool => ($t->meta_json['source_type'] ?? null) === QaExampleSourceType::OwnerShadow->value);
        $this->assertCount(0, $queuedShadows);
        Queue::assertPushed(DistillConversationLearningJob::class, static fn (DistillConversationLearningJob $j): bool => $j->sourceType === QaExampleSourceType::OwnerShadow->value
            && $j->taskRunId === null
            && $j->delay !== null);

        // 3. Chuyển outcome = won -> xếp hàng ngay source_type = won_conversation.
        $conv->forceFill(['outcome' => ConversationOutcome::Won->value])->save();
        ConversationUpdated::dispatch($conv, null, 'staff_updated');

        Queue::assertPushed(DistillConversationLearningJob::class, static fn (DistillConversationLearningJob $j): bool => $j->sourceType === QaExampleSourceType::WonConversation->value
            && $j->delay === null);
    }

    public function test_qa_example_controller_crud_approve_unapprove_and_manual_distill_api(): void
    {
        ['conversation' => $conv] = $this->seedConversationWithChat('api');

        $admin = User::query()->create([
            'name'     => 'QA API Admin',
            'email'    => 'qa-api-admin@example.test',
            'password' => Hash::make('secret123'),
        ]);
        $headers = ['Authorization' => 'Bearer ' . $admin->createToken('t')->plainTextToken];

        // 1. Bấm "Lọc bài học ngay" -> 202 Accepted + đẩy Job vào hàng đợi TaskCenter.
        Queue::fake();
        $distillRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/qa-examples/distill", [], $headers);
        $distillRes->assertStatus(202)
            ->assertJsonPath('data.conversation_id', $conv->id)
            ->assertJsonPath('data.status', SystemTaskRun::STATUS_QUEUED);
        Queue::assertPushed(DistillConversationLearningJob::class, static fn (DistillConversationLearningJob $j): bool => $j->conversationId === $conv->id
            && $j->sourceType === QaExampleSourceType::Manual->value);

        // 2. Thêm mẫu thủ công (kèm SĐT để kiểm tra tự ẩn danh PII).
        $createRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/qa-examples", [
            'customer_question' => 'Gọi Chị Phương 0911222333 báo giá 500 hộp Ivory',
            'staff_answer'      => '500 hộp Ivory giá 4.500đ/hộp.',
            'category'          => 'bao_gia',
            'tags'              => ['hộp ivory', 'báo giá'],
            'is_approved'       => false,
        ], $headers);
        $createRes->assertStatus(201)
            ->assertJsonPath('data.is_approved', false)
            ->assertJsonPath('data.category', 'bao_gia');

        $exampleId = (int) $createRes->json('data.id');
        $this->assertStringNotContainsString('0911222333', (string) $createRes->json('data.customer_question'));

        // 3. Lấy danh sách theo hội thoại (counts pending = 1).
        $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/qa-examples", $headers)
            ->assertOk()
            ->assertJsonPath('data.counts.all', 1)
            ->assertJsonPath('data.counts.pending', 1)
            ->assertJsonPath('data.counts.approved', 0);

        // 4. Sửa nhanh + Duyệt + Bỏ duyệt + Xóa.
        $this->patchJson("/api/v1/admin/omni-inbox/qa-examples/{$exampleId}", [
            'staff_answer' => '500 hộp Ivory 350gsm giá 4.500đ/hộp, miễn phí thiết kế.',
            'tags'         => ['ivory', 'hộp giấy'],
        ], $headers)->assertOk()
            ->assertJsonPath('data.staff_answer', '500 hộp Ivory 350gsm giá 4.500đ/hộp, miễn phí thiết kế.');

        $this->postJson("/api/v1/admin/omni-inbox/qa-examples/{$exampleId}/approve", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.is_approved', true);

        $this->postJson("/api/v1/admin/omni-inbox/qa-examples/{$exampleId}/unapprove", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.is_approved', false);

        $this->deleteJson("/api/v1/admin/omni-inbox/qa-examples/{$exampleId}", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.id', $exampleId);

        $this->assertSame(0, AiAgentKnowledgeItem::query()->forSourceRef('omni_inbox', 'inbox_conversation', $conv->id)->count());
    }

    /**
     * CHỨC NĂNG: `OwnerShadow` không tạo `SystemTaskRun` khi đang chờ 15 phút; bỏ qua im lặng nếu
     * nhân viên đã bấm "Lọc bài học ngay" nâng `last_learned_message_id` lên trước đó; và chỉ tạo
     * `SystemTaskRun` đúng lúc bắt đầu chạy khi thực sự còn tin mới chưa học.
     */
    public function test_deferred_owner_shadow_skips_when_already_learned_and_creates_task_only_on_wakeup(): void
    {
        ['conversation' => $conv] = $this->seedConversationWithChat('deferred-shadow');
        $service = app(ConversationLearningService::class);
        $tracker = app(\Modules\TaskCenter\Contracts\TaskTrackerContract::class);

        $maxMsgId = (int) $conv->messages()->max('id');
        $token1 = 'shadow-tok-1';
        $service->storeShadowDebounceToken($conv->id, $token1, 900);

        Queue::fake();
        $returned = $service->enqueue(
            conversation: $conv,
            sourceType: QaExampleSourceType::OwnerShadow->value,
            delaySeconds: 900,
            debounceToken: $token1,
        );
        $this->assertNull($returned);
        $this->assertSame(0, SystemTaskRun::query()->where('task_type', InboxLearningTaskCenterAdapter::TASK_TYPE)->count());

        // Giả lập nhân viên bấm "Lọc bài học ngay" trong 15 phút đó -> nâng `last_learned_message_id` lên >= maxMsgId.
        $conv->forceFill(['last_learned_message_id' => $maxMsgId])->save();

        $gatewayMock = $this->mock(CoreAiGatewayContract::class);
        $gatewayMock->shouldReceive('executeStructured')->never();

        $staleShadowJob = new DistillConversationLearningJob(
            taskRunId: null,
            conversationId: $conv->id,
            sourceType: QaExampleSourceType::OwnerShadow->value,
            fromMessageId: null,
            toMessageId: $maxMsgId,
            expectedDebounceToken: $token1,
        );
        $staleShadowJob->handle($service, $tracker);
        $this->assertSame(0, SystemTaskRun::query()->where('task_type', InboxLearningTaskCenterAdapter::TASK_TYPE)->count());

        // Có thêm cặp tin mới chưa học -> khi job thức dậy sẽ tạo SystemTaskRun & chạy complete sạch sẽ.
        InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'In tem decal vỡ 1000 con giá bao nhiêu vậy shop?',
            'delivery_status' => MessageDeliveryStatus::Delivered->value,
            'sent_at'         => now()->subSecond(),
        ]);
        $newMsg = InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Outbound->value,
            'sender_type'     => MessageSenderType::Staff->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'In tem decal vỡ 1000 con giá 450đ/con nhé anh.',
            'delivery_status' => MessageDeliveryStatus::Sent->value,
            'sent_at'         => now(),
        ]);

        $token2 = 'shadow-tok-2';
        $service->storeShadowDebounceToken($conv->id, $token2, 900);

        $gatewayMock2 = $this->mock(CoreAiGatewayContract::class);
        $gatewayMock2->shouldReceive('executeStructured')
            ->once()
            ->andReturn(new AiStructuredResponse(
                text: '{"examples":[]}',
                data: ['examples' => []],
                providerKey: 'test-ai',
                remoteModelId: 'test-model',
            ));

        $freshShadowJob = new DistillConversationLearningJob(
            taskRunId: null,
            conversationId: $conv->id,
            sourceType: QaExampleSourceType::OwnerShadow->value,
            fromMessageId: $maxMsgId,
            toMessageId: $newMsg->id,
            expectedDebounceToken: $token2,
        );
        $freshShadowJob->handle(app(ConversationLearningService::class), $tracker);

        $createdRun = SystemTaskRun::query()->where('task_type', InboxLearningTaskCenterAdapter::TASK_TYPE)->first();
        $this->assertNotNull($createdRun);
        $this->assertSame(SystemTaskRun::STATUS_COMPLETED, $createdRun->status);
    }

    public function test_chat_learning_tab_returns_waiting_room_candidates_episodes_and_reviews_in_place(): void
    {
        ['conversation' => $conv] = $this->seedConversationWithChat('sync-tab');
        $admin = User::query()->create([
            'name'     => 'Chat Sync Admin',
            'email'    => 'chat-sync-admin@example.test',
            'password' => Hash::make('secret123'),
        ]);
        $headers = ['Authorization' => 'Bearer ' . $admin->createToken('t')->plainTextToken];

        // Nạp 1 Q&A bền vững và 1 Q&A giá động vào Phòng chờ + 1 Episode cho đúng hội thoại này
        $analyzer = app(\Modules\AiAgentStudio\Services\Learning\QaCandidateAnalyzerService::class);
        $cleanCand = $analyzer->ingestCandidate([
            'question'               => 'Decal nhựa PVC dán ly trà sữa có bị bong không?',
            'answer'                 => 'Decal nhựa PVC chống nước 100%, dán ly đá lạnh không bong tróc.',
            'source_conversation_id' => $conv->id,
            'source_module'          => 'omni_inbox',
            'answer_actor'           => 'staff',
        ])['candidate'];

        $priceCand = $analyzer->ingestCandidate([
            'question'               => 'Tem này giảm còn bao nhiêu?',
            'answer'                 => 'Anh giảm riêng còn 22k và miễn phí thiết kế cho đơn này nhé.',
            'source_conversation_id' => $conv->id,
            'source_module'          => 'omni_inbox',
            'answer_actor'           => 'staff',
        ])['candidate'];

        app(\Modules\AiAgentStudio\Services\Learning\EpisodeIngestionService::class)->ingestEpisode([
            'conversation_id'     => $conv->id,
            'context_before'      => 'Khách hỏi cần in gấp 300 tem tròn lấy ngay trong buổi chiều.',
            'signals'             => ['in gấp', 'lấy chiều nay'],
            'observed_action'     => 'Hỏi kích thước và xác nhận file thiết kế sẵn trước khi nhận ca gấp.',
            'was_staff_corrected' => true,
        ]);

        // 1. API của Tab "AI Học" trong ô chat phải trả đủ candidates (kèm cờ giá động), episodes & counts
        $indexRes = $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/qa-examples", $headers)
            ->assertOk()
            ->assertJsonPath('data.counts.candidates', 2)
            ->assertJsonPath('data.counts.pending', 2)
            ->assertJsonPath('data.counts.episodes', 1);

        $cands = collect($indexRes->json('data.candidates'));
        $this->assertTrue((bool) $cands->firstWhere('id', $priceCand->id)['dynamic_price_risk']);
        $this->assertFalse((bool) $cands->firstWhere('id', $cleanCand->id)['dynamic_price_risk']);
        $this->assertCount(1, $indexRes->json('data.episodes'));

        // 2. Từ chối ứng viên giá động ngay trong ô chat
        $this->postJson("/api/v1/admin/omni-inbox/qa-candidates/{$priceCand->id}/review", [
            'action' => 'reject',
        ], $headers)->assertOk();

        // 3. Duyệt ứng viên sạch ngay trong ô chat -> tự động chuyển sang mục Đã duyệt của chính hội thoại đó!
        $this->postJson("/api/v1/admin/omni-inbox/qa-candidates/{$cleanCand->id}/review", [
            'action' => 'approve_new',
        ], $headers)->assertOk();

        $afterRes = $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/qa-examples", $headers)
            ->assertOk()
            ->assertJsonPath('data.counts.candidates', 0)
            ->assertJsonPath('data.counts.pending', 0)
            ->assertJsonPath('data.counts.approved', 1)
            ->assertJsonPath('data.counts.episodes', 1);

        $this->assertCount(1, $afterRes->json('data.items'));
    }
}
