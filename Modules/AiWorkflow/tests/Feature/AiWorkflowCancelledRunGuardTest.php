<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiAgentStudio\Agents\DynamicStudioAgent;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Registries\WorkflowChannelResponderRegistry;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\AiWorkflow\Services\Engine\WorkflowGraphRunner;
use Modules\Core\Contracts\WorkflowChannelResponderContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\Identity\Models\User;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử chốt gác `WorkflowRunCancellationGuard` đảm bảo
 * phiên `AiWorkflowRun` bị `cancelActiveRuns` giữa lúc node AI đang thực thi
 * không tự sống lại sau khi AI chạy xong.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_customer_turn_cancelled_mid_execution_still_sends_reply_and_stays_cancelled():
 *   lượt tin khách vẫn gửi câu trả lời đang chờ, giữ trạng thái `cancelled` và `timeout_at = null`.
 * - test_timeout_turn_cancelled_mid_execution_sends_no_reply_and_stays_cancelled():
 *   lượt `timeout` không gửi tin nhắn nhắc hẹn và giữ trạng thái `cancelled`.
 * =====================================================================
 */
class AiWorkflowCancelledRunGuardTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Khởi tạo User, Provider, Model và Agent mẫu phục vụ node `agent_step`.
     */
    private function seedOwnerAndAgent(): User
    {
        $owner = User::query()->create([
            'name'     => 'Cancel Guard Owner',
            'email'    => 'wf-cancel-guard-' . uniqid() . '@example.test',
            'password' => Hash::make('secret123'),
        ]);

        $vault = app(CredentialVault::class);
        $provider = AiProvider::query()->create([
            'key'               => 'openai_cancel_guard_test',
            'name'              => 'OpenAI Cancel Guard Test',
            'driver'            => AiProvider::DRIVER_OPENAI,
            'base_url'          => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-cancel-guard-test-key'),
            'is_active'         => true,
        ]);

        $model = AiModel::query()->create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'gpt-4o-mini',
            'label'             => 'GPT-4o Mini',
            'capabilities_json' => [
                AiModel::CAP_TEXT_GENERATION,
                AiModel::CAP_TOOL_CALLING,
                AiModel::CAP_STRUCTURED_OUTPUT,
            ],
            'is_enabled'   => true,
            'is_available' => true,
        ]);

        AiAgent::query()->create([
            'code'               => 'omni_inbox.sales_consultant',
            'name'               => 'Hoa Tư Vấn',
            'module_scope'       => 'omni_inbox',
            'system_prompt'      => 'Bạn là Hoa.',
            'ai_provider_id'     => $provider->id,
            'ai_model_id'        => $model->id,
            'temperature'        => 0.2,
            'max_steps'          => 3,
            'max_tokens'         => 512,
            'enabled_tools_json' => [],
            'is_active'          => true,
        ]);

        return $owner;
    }

    /**
     * CHỨC NĂNG: Đăng ký responder giả lập để thu thập danh sách tin nhắn đã gửi ra kênh.
     *
     * @param  list<array<string, mixed>>  $sentReplies
     */
    private function registerCapturingResponder(array &$sentReplies): void
    {
        app(WorkflowChannelResponderRegistry::class)->register(new class($sentReplies) implements WorkflowChannelResponderContract
        {
            public function __construct(private array &$sentReplies) {}

            public function channelType(): string
            {
                return 'inbox_conversation';
            }

            public function sendReply(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                $this->sentReplies[] = compact('correlationId', 'text', 'meta');

                return ['status' => 'auto_sent'];
            }

            public function saveDraftForApproval(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                $this->sentReplies[] = compact('correlationId', 'text', 'meta');

                return ['status' => 'draft_saved'];
            }

            public function escalate(int $correlationId, string $reason, array $meta = []): void {}

            public function isPausedForHuman(int $correlationId): bool
            {
                return false;
            }
        });
    }

    /**
     * CHỨC NĂNG: Tạo và xuất bản quy trình tư vấn có nhánh chờ phản hồi kèm nhánh `timeout`.
     */
    private function makePublishedConsultWorkflow(User $owner): AiWorkflow
    {
        /** @var AiWorkflowService $service */
        $service = app(AiWorkflowService::class);

        $wf = $service->create([
            'name'         => 'Workflow Cancel Guard Test',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'graph_json'   => [
                'nodes' => [
                    ['id' => 'n_trigger', 'type' => 'trigger', 'data' => []],
                    [
                        'id'   => 'a_consult',
                        'type' => 'agent_step',
                        'data' => [
                            'agent_source'    => 'fixed',
                            'agent_code'      => 'omni_inbox.sales_consultant',
                            'wait_for_reply'  => true,
                            'timeout_seconds' => 7200,
                            'prompt_template' => 'Tư vấn khách: {{ message }}',
                            'response_routes' => [
                                ['key' => 'ask_more', 'label' => 'Hỏi thêm', 'keywords' => ['kích thước', '5x5'], 'stay_on_node' => true],
                            ],
                        ],
                    ],
                    [
                        'id'   => 'a_followup',
                        'type' => 'agent_step',
                        'data' => [
                            'agent_source'    => 'fixed',
                            'agent_code'      => 'omni_inbox.sales_consultant',
                            'wait_for_reply'  => true,
                            'timeout_seconds' => 7200,
                            'prompt_template' => 'Nhắc khách xem báo giá.',
                        ],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'n_trigger', 'sourceHandle' => 'out', 'target' => 'a_consult'],
                    ['id' => 'e_timeout', 'source' => 'a_consult', 'sourceHandle' => 'timeout', 'target' => 'a_followup'],
                ],
            ],
        ], $owner->id);

        $service->publish($wf, $owner->id, 'v1');

        return $wf->fresh();
    }

    public function test_customer_turn_cancelled_mid_execution_still_sends_reply_and_stays_cancelled(): void
    {
        $owner = $this->seedOwnerAndAgent();
        $sentReplies = [];
        $this->registerCapturingResponder($sentReplies);
        $wf = $this->makePublishedConsultWorkflow($owner);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);

        // Lượt 1: Mở phiên chờ khách phản hồi (có đặt timeout_at)
        DynamicStudioAgent::fake(['Dạ chị cần in kích thước bao nhiêu ạ?']);
        $turn1 = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 810,
            workflowId: $wf->id,
            userId: $owner->id,
            messageText: 'Báo giá giúp chị 500 tem decal sữa',
            isSandbox: false,
        ));

        $runId = (int) $turn1['run_id'];
        $this->assertSame(WorkflowRunStatus::WaitingInput->value, $turn1['status']);
        $this->assertNotNull(AiWorkflowRun::query()->findOrFail($runId)->timeout_at);
        $this->assertCount(1, $sentReplies);

        // Lượt 2: Khách trả lời kích thước; ngay lúc AI đang chạy thì phiên bị cancelActiveRuns
        DynamicStudioAgent::fake([
            static function () use ($dispatcher): string {
                $dispatcher->cancelActiveRuns(
                    'inbox_conversation',
                    810,
                    'Chủ shop can thiệp chốt đơn trực tiếp khi AI đang chạy.',
                );

                return 'Dạ kích thước 5x5cm số lượng 500 tem là 250.000đ ạ.';
            },
        ]);

        $turn2 = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 810,
            workflowId: $wf->id,
            userId: $owner->id,
            messageText: 'Kích thước 5x5cm nhé em',
            isSandbox: false,
        ));

        // Câu trả lời cho tin khách vẫn được gửi, nhưng trạng thái cuối giữ nguyên cancelled và timeout_at = null
        $this->assertCount(2, $sentReplies);
        $this->assertStringContainsString('250.000đ', $sentReplies[1]['text']);
        $this->assertSame(WorkflowRunStatus::Cancelled->value, $turn2['status']);

        $finalRun = AiWorkflowRun::query()->findOrFail($runId);
        $this->assertSame(WorkflowRunStatus::Cancelled->value, $finalRun->status);
        $this->assertNull($finalRun->timeout_at);
        $this->assertFalse($dispatcher->hasActiveRun('inbox_conversation', 810));
    }

    public function test_timeout_turn_cancelled_mid_execution_sends_no_reply_and_stays_cancelled(): void
    {
        $owner = $this->seedOwnerAndAgent();
        $sentReplies = [];
        $this->registerCapturingResponder($sentReplies);
        $wf = $this->makePublishedConsultWorkflow($owner);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);

        // Lượt 1: Mở phiên chờ phản hồi
        DynamicStudioAgent::fake(['Dạ tổng 1.000 ly nhựa là 950.000đ ạ.']);
        $turn1 = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 811,
            workflowId: $wf->id,
            userId: $owner->id,
            messageText: 'Báo giá 1000 ly nhựa giúp mình',
            isSandbox: false,
        ));

        $run = AiWorkflowRun::query()->findOrFail((int) $turn1['run_id']);
        $this->assertSame(WorkflowRunStatus::WaitingInput->value, $run->status);
        $sentReplies = [];

        // Lượt timeout: AI đang sinh câu nhắc hẹn thì phiên bị cancelActiveRuns
        DynamicStudioAgent::fake([
            static function () use ($dispatcher): string {
                $dispatcher->cancelActiveRuns(
                    'inbox_conversation',
                    811,
                    'Hủy phiên ngay giữa lúc job nhắc hẹn đang gọi AI.',
                );

                return 'Dạ mình xem giúp em báo giá trên nhé ạ!';
            },
        ]);

        /** @var WorkflowGraphRunner $runner */
        $runner = app(WorkflowGraphRunner::class);
        $timeoutSummary = $runner->run($run, new WorkflowDispatchInputDto(
            triggerType: 'timeout',
            correlationType: 'inbox_conversation',
            correlationId: 811,
            workflowId: $wf->id,
            userId: $owner->id,
            payload: ['force_edge_handle' => 'timeout'],
            isSandbox: false,
        ));

        $this->assertCount(0, $sentReplies);
        $this->assertSame([], $timeoutSummary['replies']);
        $this->assertSame(WorkflowRunStatus::Cancelled->value, $timeoutSummary['status']);

        $finalRun = $run->fresh();
        $this->assertSame(WorkflowRunStatus::Cancelled->value, $finalRun->status);
        $this->assertNull($finalRun->timeout_at);
    }
}
