<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Modules\AiAgentStudio\Agents\DynamicStudioAgent;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Registries\WorkflowChannelResponderRegistry;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\Core\Contracts\WorkflowChannelResponderContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\Identity\Models\User;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử cơ chế không nuốt lỗi AI tạm thời
 * (`provider_error` / `overloaded` / `timeout` / `rate_limit`) trong
 * `AiWorkflow` để `ProcessInboundDebounceJob` tự động retry mà vẫn bảo
 * toàn trạng thái neo của phiên Workflow.
 * =====================================================================
 */
class AiWorkflowTransientRetryTest extends TestCase
{
    use RefreshDatabase;

    private function seedOwnerAndAgent(): array
    {
        $owner = User::query()->create([
            'name'     => 'Retry Owner',
            'email'    => 'wf-retry-owner@example.test',
            'password' => Hash::make('secret123'),
        ]);

        $vault = app(CredentialVault::class);
        $provider = AiProvider::query()->create([
            'key'               => 'openai_retry_test',
            'name'              => 'OpenAI Retry Test',
            'driver'            => AiProvider::DRIVER_OPENAI,
            'base_url'          => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-retry-test-key'),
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

        $agent = AiAgent::query()->create([
            'code'              => 'omni_inbox.sales_consultant',
            'name'              => 'Hoa Tư Vấn',
            'module_scope'      => 'omni_inbox',
            'system_prompt'     => 'Bạn là Hoa.',
            'ai_provider_id'    => $provider->id,
            'ai_model_id'       => $model->id,
            'temperature'       => 0.2,
            'max_steps'         => 3,
            'max_tokens'        => 512,
            'enabled_tools_json' => [],
            'is_active'         => true,
        ]);

        return [$owner, $agent];
    }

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
                $this->sentReplies[] = compact('correlationId', 'text');

                return ['status' => 'auto_sent'];
            }

            public function saveDraftForApproval(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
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
     * Tái hiện đúng lỗi OM BISTRO (#16):
     * - Phiên đang `waiting_input` tại `a_quote_and_confirm`.
     * - Khách hỏi câu phụ -> lần gọi 1 provider ném `provider_error` (overloaded).
     * - Kỳ vọng: `dispatch()` ném tiếp `AiGatewayException` để queue retry, và `AiWorkflowRun`
     *   VẪN giữ nguyên `waiting_input` tại `a_quote_and_confirm` (KHÔNG bị chốt `failed`).
     * - Lần retry 2 khi provider hồi phục -> nối tiếp đúng run cũ và gửi câu trả lời cho khách!
     */
    public function test_live_agent_step_followup_propagates_transient_ai_error_and_preserves_waiting_input_for_retry(): void
    {
        [$owner, $agent] = $this->seedOwnerAndAgent();
        $sentReplies = [];
        $this->registerCapturingResponder($sentReplies);

        $wf = app(AiWorkflowService::class)->create([
            'name'         => 'Workflow Báo Giá Retry Test',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'graph_json'   => [
                'nodes' => [
                    ['id' => 'n_trigger', 'type' => 'trigger', 'data' => []],
                    [
                        'id'   => 'a_quote_and_confirm',
                        'type' => 'agent_step',
                        'data' => [
                            'agent_source'    => 'fixed',
                            'agent_code'      => 'omni_inbox.sales_consultant',
                            'wait_for_reply'  => true,
                            'timeout_seconds' => 7200,
                            'prompt_template' => 'Trả lời khách: {{ message }}',
                            'response_routes' => [
                                ['key' => 'confirm', 'label' => 'Chốt đơn', 'keywords' => ['chốt đơn']],
                                ['key' => 'ask_more', 'label' => 'Hỏi thêm', 'keywords' => ['phí in', 'bao gồm'], 'stay_on_node' => true],
                            ],
                        ],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'n_trigger', 'sourceHandle' => 'out', 'target' => 'a_quote_and_confirm'],
                ],
            ],
        ], $owner->id);
        app(AiWorkflowService::class)->publish($wf, $owner->id, 'v1');

        // Lượt 1: Khởi tạo phiên thành công và neo ở `waiting_input` tại `a_quote_and_confirm`.
        DynamicStudioAgent::fake(['Dạ tổng tạm tính là 1.880.000đ gồm ly, nắp và phí in ạ.']);
        $dispatcher = app(WorkflowDispatcherContract::class);
        $turn1 = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 16,
            workflowId: $wf->id,
            userId: $owner->id,
            messageText: 'Em lên lại phiếu tạm tính 2000 ly nhé',
            isSandbox: false,
        ));
        $this->assertSame(WorkflowRunStatus::WaitingInput->value, $turn1['status']);
        $runId = (int) $turn1['run_id'];
        $this->assertCount(1, $sentReplies);

        // Lượt 2 (lần thử 1): Khách hỏi câu phụ, upstream báo ProviderOverloadedException giống hệt vụ OM BISTRO (#16).
        DynamicStudioAgent::fake([
            static function (): never {
                throw new ProviderOverloadedException('AI provider [coreai_XPIKI-GPT] is overloaded.');
            },
        ]);

        $retryInput = new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 16,
            workflowId: $wf->id,
            userId: $owner->id,
            messageText: 'Giá ly là có bao gồm phí in rồi chứ nhỉ?',
            isSandbox: false,
        );

        try {
            $dispatcher->dispatch($retryInput);
            $this->fail('Kỳ vọng AiGatewayException tạm thời được đẩy ngược ra để queue retry.');
        } catch (AiGatewayException $e) {
            $this->assertTrue($e->isTransient());
            $this->assertSame('provider_error', $e->errorCode());
        }

        // Phiên Workflow phải vẫn nguyên `waiting_input` ở `a_quote_and_confirm` (KHÔNG bị chốt `failed`).
        $runAfterError = AiWorkflowRun::query()->findOrFail($runId);
        $this->assertSame(WorkflowRunStatus::WaitingInput->value, $runAfterError->status);
        $this->assertSame('a_quote_and_confirm', $runAfterError->current_node_id);
        $this->assertNull($runAfterError->completed_at);

        // Lượt 2 (retry lần 2): Provider hồi phục -> nối tiếp ĐÚNG run cũ và trả lời được cho khách!
        DynamicStudioAgent::fake(['Dạ giá ly 560đ chưa gồm phí in ạ, phí in tách riêng 360.000đ cho 2.000 ly chị nhé.']);

        $turn2Retry = $dispatcher->dispatch($retryInput);
        $this->assertSame($runId, (int) $turn2Retry['run_id']);
        $this->assertSame(WorkflowRunStatus::WaitingInput->value, $turn2Retry['status']);
        $this->assertCount(2, $sentReplies);
        $this->assertStringContainsString('phí in tách riêng', $sentReplies[1]['text']);
    }

    /**
     * Phiên mới tinh gặp lỗi tạm thời ở `collect_brief`:
     * - Đẩy tiếp `AiGatewayException` để queue retry.
     * - Dọn bản ghi run tạm sang `cancelled` (không để zombie `running`).
     * - Sandbox giữ nguyên cơ chế trả `failed` gọn gàng không ném 500.
     */
    public function test_fresh_run_cancels_cleanly_on_transient_error_while_sandbox_returns_failed(): void
    {
        [$owner] = $this->seedOwnerAndAgent();
        $sentReplies = [];
        $this->registerCapturingResponder($sentReplies);

        // Bind mock TRƯỚC khi AiWorkflowService khởi tạo WorkflowNodeRegistry lần đầu.
        $gatewayMock = Mockery::mock(CoreAiGatewayContract::class);
        $gatewayMock->shouldReceive('executeStructured')
            ->twice()
            ->andThrow(AiGatewayException::providerError('Upstream overloaded'));
        $this->app->instance(CoreAiGatewayContract::class, $gatewayMock);

        $wf = app(AiWorkflowService::class)->create([
            'name'         => 'Workflow CollectBrief Retry Test',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'graph_json'   => [
                'nodes' => [
                    ['id' => 'n_trigger', 'type' => 'trigger', 'data' => []],
                    [
                        'id'   => 'n_collect',
                        'type' => 'collect_brief',
                        'data' => [
                            'slots' => [
                                ['key' => 'size', 'label' => 'Kích thước', 'type' => 'string', 'required' => true],
                            ],
                        ],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'n_trigger', 'sourceHandle' => 'out', 'target' => 'n_collect'],
                ],
            ],
        ], $owner->id);
        app(AiWorkflowService::class)->publish($wf, $owner->id, 'v1');

        $dispatcher = app(WorkflowDispatcherContract::class);

        // 1. Luồng live -> ném tiếp AiGatewayException và không để lại zombie `running`.
        try {
            $dispatcher->dispatch(new WorkflowDispatchInputDto(
                triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
                correlationType: 'inbox_conversation',
                correlationId: 99,
                workflowId: $wf->id,
                userId: $owner->id,
                messageText: 'Báo giá in tem nhãn giúp em',
                isSandbox: false,
            ));
            $this->fail('Kỳ vọng ném AiGatewayException ở luồng live.');
        } catch (AiGatewayException $e) {
            $this->assertSame('provider_error', $e->errorCode());
        }

        $this->assertFalse($dispatcher->hasActiveRun('inbox_conversation', 99));
        $this->assertSame(
            WorkflowRunStatus::Cancelled->value,
            AiWorkflowRun::query()->where('correlation_id', 99)->latest('id')->value('status'),
        );

        // 2. Luồng sandbox -> KHÔNG ném exception, trả về summary `status = failed`.
        $sandboxOut = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'sandbox',
            correlationId: 1001,
            workflowId: $wf->id,
            userId: $owner->id,
            messageText: 'Mình muốn in tem',
            isSandbox: true,
        ));
        $this->assertSame(WorkflowRunStatus::Failed->value, $sandboxOut['status']);
        $this->assertStringContainsString('Upstream overloaded', (string) ($sandboxOut['last_error'] ?? ''));
    }
}
