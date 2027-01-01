<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Mockery;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentToolRegistry;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiWorkflow\Http\Requests\SimulateAiWorkflowRequest;
use Modules\AiWorkflow\Http\Resources\AiWorkflowRunStepResource;
use Modules\AiWorkflow\Jobs\TriggerWorkflowTimeoutJob;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Models\AiWorkflowRunStep;
use Modules\AiWorkflow\Models\AiWorkflowVersion;
use Modules\AiWorkflow\Registries\WorkflowChannelResponderRegistry;
use Modules\AiWorkflow\Services\AiWorkflowRunService;
use Modules\AiWorkflow\Services\AiWorkflowVersionService;
use Modules\AiWorkflow\Services\Engine\WorkflowDispatcherService;
use Modules\AiWorkflow\Services\Engine\WorkflowEntryGuardEvaluator;
use Modules\AiWorkflow\Services\Engine\WorkflowGraphRunner;
use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphValidator;
use Modules\AiWorkflow\Services\Nodes\AgentStepNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\AiRouterNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\AiToolActionNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\Support\AgentStepResumeClassifier;
use Modules\AiWorkflow\Services\Nodes\Support\ReadOnlyToolPolicy;
use Modules\AiWorkflow\Services\Nodes\Support\WorkflowToolInvocationRunner;
use Modules\AiWorkflow\Services\Nodes\ToolActionNodeExecutor;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Contracts\WorkflowChannelResponderContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\Contracts\WorkflowNodeExecutorContract;
use Modules\Core\Contracts\WorkflowNodeRegistryContract;
use Modules\Core\Contracts\WorkflowTurnClassifierContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\Identity\Models\User;
use Modules\Media\Support\MediaMetadataHelper;
use Modules\OmniInbox\Ai\Memory\AgentMemoryAssembler;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\OmniInbox\Services\Orchestrator\ConfirmedOrderSignalResolver;
use Modules\OmniInbox\Services\Orchestrator\TypingIndicatorCoordinator;
use Modules\OmniInbox\Services\Orchestrator\WorkflowDispatchBridge;
use Modules\Order\Ai\Tools\UpsertChatDraftOrderTool;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\VisualStyle\Ai\Tools\ProposeVisualExplorationPackTool;
use Modules\VisualStyle\Ai\Tools\SearchVisualStyleTool;
use Modules\VisualStyle\Services\Governance\VisualStyleAutoSelectPolicyService;
use Modules\VisualStyle\Services\Matching\VisualBriefSignalParser;
use Modules\VisualStyle\Services\Matching\VisualIngredientMatcherService;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchScorer;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchService;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử hồi quy bản vá runtime, cô lập chế độ, quyền Tool và cầu nối Inbox.
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(), registerTool(), allowToolCall(), toolNode(), graph(): dựng Tool/đồ thị giả lập.
 * - makeWorkflow(), makeRun(), registerNode(), responder(), expectLock(): fixture phiên và khóa.
 * - agentExecutor(), bridgeFixture(), dispatchBridge(): fixture Agent và cầu nối kênh.
 * - test_tool_permissions_fail_closed_without_effective_user().
 * - test_tool_permission_uses_authorized_owner_only_when_user_is_absent().
 * - test_all_internal_metadata_tools_are_blocked_at_publish_and_execution().
 * - test_execution_kind_is_checked_without_changing_executor_signatures().
 * - test_isolation_uses_impact_metadata_instead_of_tool_names().
 * - test_read_tools_receive_trusted_mode_flags_and_knowledge_domains().
 * - test_debt_alert_keeps_its_sandbox_dry_run_exception().
 * - test_flat_images_and_proof_images_are_queued_for_channel_handoff().
 * - test_visual_search_does_not_persist_matches_in_shadow_or_sandbox().
 * - test_step_resource_preserves_execution_identifiers().
 * - test_simulation_accepts_entry_guard_and_returns_empty_run_when_declined().
 * - test_unexpected_node_exception_closes_run_and_records_failure_once().
 * - test_unexpected_reply_exception_also_closes_run().
 * - test_debounce_skip_preserves_pending_attachments_for_the_next_turn().
 * - test_shadow_approval_and_escalation_never_call_channel_responder().
 * - test_shadow_timeout_is_ignored_and_timeout_jobs_are_unique().
 * - test_timeout_command_excludes_isolated_runs_and_deduplicates_jobs().
 * - test_manual_run_controls_lock_and_recheck_fresh_status().
 * - test_dispatch_and_bulk_cancellation_only_consider_live_runs().
 * - test_agent_suppresses_text_and_images_when_reply_is_disabled().
 * - test_background_agent_does_not_pause_and_collaboration_mode_is_validated().
 * - test_agent_tools_and_context_remain_isolated_in_shadow_and_sandbox().
 * - test_unwired_slot_change_keeps_stay_and_escalation_behavior().
 * - test_inbox_bridge_forwards_conversation_and_image_preferences().
 * - test_inbox_owner_role_is_consistent_and_human_pause_broadcasts().
 * - test_domain_tool_schemas_use_valid_contact_and_aspect_ratio_fields().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): fixture SQLite :memory: → assertion hành vi.
 * SIDE EFFECT: Chỉ ghi DB kiểm thử; mock toàn bộ AI/HTTP và responder bên ngoài.
 * =====================================================================
 */
class AiWorkflowAuditRuntimeFixesTest extends TestCase
{
    use RefreshDatabase;

    private array $registeredTools;

    /** INPUT: Container kiểm thử. OUTPUT: Registry riêng và chặn mọi HTTP/AI ngoài. */
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->registeredTools = app(AgentToolRegistryContract::class)->all();
        $this->app->instance(AgentToolRegistryContract::class, new AgentToolRegistry());
        $this->app->instance(CoreAiGatewayContract::class, Mockery::mock(CoreAiGatewayContract::class));
        $this->app->instance(TaskTrackerContract::class, Mockery::mock(TaskTrackerContract::class));
        foreach ([WorkflowGraphRunner::class, WorkflowDispatcherService::class, AiWorkflowRunService::class] as $service) {
            $this->app->forgetInstance($service);
        }
    }

    /** INPUT: Không có. OUTPUT: Thiếu user/quyền luôn bị từ chối, kể cả cổng error được nối. */
    public function test_tool_permissions_fail_closed_without_effective_user(): void
    {
        $this->registerTool('audit.protected', permission: 'audit.required');
        $runner = app(WorkflowToolInvocationRunner::class);
        foreach ([[], ['wired_handles' => ['error']], ['workflow_owner_id' => 999999]] as $context) {
            $result = $runner->execute($this->toolNode('audit.protected'), [], new WorkflowDispatchInputDto('manual', 'audit'), $context);
            $this->assertSame('permission_denied', $result->output['error']);
            $this->assertSame(isset($context['wired_handles']) ? 'succeeded' : 'failed', $result->status);
            $this->assertSame('error', $result->nextHandle);
        }
    }

    /** INPUT: Chủ Workflow có quyền và user đầu vào không có quyền. OUTPUT: Fallback owner hợp lệ; không vượt quyền user tường minh. */
    public function test_tool_permission_uses_authorized_owner_only_when_user_is_absent(): void
    {
        Permission::firstOrCreate(['name' => 'audit.required', 'guard_name' => 'admin']);
        $owner = User::query()->create(['name' => 'Chủ kiểm thử', 'email' => 'audit-owner@example.test', 'password' => 'test-only']);
        $owner->givePermissionTo('audit.required');
        $tool = $this->registerTool('audit.authorized', permission: 'audit.required');
        $this->allowToolCall($tool, ['ok' => true], static fn (AgentExecutionContextContract $context): bool => $context->userId() === $owner->id);
        $runner = app(WorkflowToolInvocationRunner::class);
        $node = $this->toolNode('audit.authorized');
        $this->assertSame('succeeded', $runner->execute($node, [], new WorkflowDispatchInputDto('manual', 'audit'), ['workflow_owner_id' => $owner->id])->status);
        $denied = $runner->execute($node, [], new WorkflowDispatchInputDto('manual', 'audit', userId: 999999), ['workflow_owner_id' => $owner->id]);
        $this->assertSame('permission_denied', $denied->output['error']);
    }

    /** INPUT: Tool nội bộ thực tế trong registry. OUTPUT: Không thể publish hoặc gọi runtime trực tiếp. */
    public function test_all_internal_metadata_tools_are_blocked_at_publish_and_execution(): void
    {
        $internal = array_filter($this->registeredTools, static fn ($tool): bool => $tool instanceof HasToolMetadataContract && ! ($tool instanceof WorkflowCallableToolContract));
        $this->assertNotEmpty($internal);
        foreach ($internal as $tool) {
            app(AgentToolRegistryContract::class)->register($tool);
            foreach (['tool_action', 'ai_tool_action'] as $type) {
                $node = $this->toolNode($tool->key(), $type);
                $errors = app(WorkflowGraphValidator::class)->validateForPublish($this->graph($node));
                $this->assertContains('TOOL_NOT_WORKFLOW_CALLABLE', array_column($errors, 'code'), $tool->key());
                foreach ([[], ['wired_handles' => ['error']]] as $context) {
                    $result = app(WorkflowToolInvocationRunner::class)->execute($node, [], new WorkflowDispatchInputDto('manual', 'audit'), $context);
                    $this->assertSame('tool_not_workflow_callable', $result->output['error'], $tool->key());
                }
            }
        }
    }

    /** INPUT: Tool PHP/AI đặt sai node. OUTPUT: Validator và cả hai executor chặn sai loại. */
    public function test_execution_kind_is_checked_without_changing_executor_signatures(): void
    {
        foreach (['php' => 'ai_tool_action', 'ai' => 'tool_action'] as $kind => $type) {
            $key = 'audit.kind_' . $kind;
            $this->registerTool($key, kind: $kind);
            $node = $this->toolNode($key, $type);
            $errors = app(WorkflowGraphValidator::class)->validateForPublish($this->graph($node));
            $this->assertContains('mismatched_tool_kind', array_column($errors, 'code'));
            $executor = app($type === 'ai_tool_action' ? AiToolActionNodeExecutor::class : ToolActionNodeExecutor::class);
            $result = $executor->execute($node, [], new WorkflowDispatchInputDto('manual', 'audit'));
            $this->assertSame('failed', $result->status);
            $this->assertSame('mismatched_tool_kind', $result->output['error']);
        }
    }

    /** INPUT: Các Tool write/external/thiếu metadata. OUTPUT: Shadow/Sandbox giả lập, không chạm SDK. */
    public function test_isolation_uses_impact_metadata_instead_of_tool_names(): void
    {
        foreach (['studio.search_web' => 'external', 'studio.search_web_images' => 'external', 'audit.write' => 'write', 'audit.search_legacy' => null] as $key => $impact) {
            $kind = $impact === 'external' ? 'ai' : 'php';
            $this->registerTool($key, impact: $impact, kind: $kind);
            foreach (['shadow', 'sandbox'] as $mode) {
                $input = new WorkflowDispatchInputDto('manual', 'audit', isSandbox: $mode === 'sandbox', isShadow: $mode === 'shadow');
                $node = $this->toolNode($key, $kind === 'ai' ? 'ai_tool_action' : 'tool_action', ['arguments' => ['qty' => '{{ slots.qty }}']]);
                $result = app(WorkflowToolInvocationRunner::class)->execute($node, ['slots' => ['qty' => 500]], $input);
                $this->assertSame('succeeded', $result->status);
                $this->assertTrue($result->statePatch['last_tool'][$mode === 'shadow' ? 'shadow_skipped' : 'sandbox_simulated']);
                $this->assertSame(['qty' => 500], $result->output['arguments']);
                $this->assertSame([], $result->attachments);
            }
        }
        $this->registerTool('audit.read', impact: 'read');
        $keys = ['studio.search_web', 'studio.search_web_images', 'audit.write', 'audit.search_legacy', 'audit.missing', 'audit.read'];
        $this->assertSame(['audit.read'], ReadOnlyToolPolicy::forShadow($keys));
        $this->assertSame(['audit.read'], ReadOnlyToolPolicy::forSchedule($keys));
        $this->assertSame([], app(WorkflowGraphValidator::class)->validateForPublish($this->graph($this->toolNode('audit.search_legacy'))));
    }

    /** INPUT: Context cố ghi đè cờ cô lập. OUTPUT: Tool đọc nhận cờ DTO và đúng miền tri thức. */
    public function test_read_tools_receive_trusted_mode_flags_and_knowledge_domains(): void
    {
        foreach ([true, false] as $shadow) {
            $key = 'audit.read_context_' . (int) $shadow;
            $tool = $this->registerTool($key);
            $this->allowToolCall($tool, ['ok' => true], function (AgentExecutionContextContract $context) use ($shadow): bool {
                $this->assertSame($shadow, $context->variable('shadow_mode'));
                $this->assertSame(! $shadow, $context->variable('sandbox_mode'));
                $this->assertSame([$shadow ? 'node_domain' : 'payload_domain'], $context->variable('allowed_knowledge_domains'));
                return true;
            });
            $input = new WorkflowDispatchInputDto('manual', 'audit', payload: [
                'allowed_knowledge_domains' => ['payload_domain'],
                'context_variables' => ['shadow_mode' => ! $shadow, 'sandbox_mode' => $shadow],
            ], isSandbox: ! $shadow, isShadow: $shadow);
            $node = $this->toolNode($key, data: $shadow ? ['allowed_knowledge_domains' => ['node_domain']] : []);
            $this->assertSame('succeeded', app(WorkflowToolInvocationRunner::class)->execute($node, [], $input)->status);
        }
    }

    /** INPUT: Tool nhắc nợ tự hỗ trợ dry-run. OUTPUT: Sandbox vẫn gọi nhánh sandbox_mode, Shadow bỏ qua. */
    public function test_debt_alert_keeps_its_sandbox_dry_run_exception(): void
    {
        $tool = $this->registerTool('order.send_debt_alert', impact: 'write');
        $this->allowToolCall($tool, ['ok' => true, 'sandbox_mode' => true], static fn (AgentExecutionContextContract $ctx): bool => $ctx->variable('sandbox_mode') === true);
        $runner = app(WorkflowToolInvocationRunner::class);
        $node = $this->toolNode('order.send_debt_alert');
        $this->assertTrue($runner->execute($node, [], new WorkflowDispatchInputDto('manual', 'audit', isSandbox: true))->statePatch['last_tool']['sandbox_mode']);
        $this->assertTrue($runner->execute($node, [], new WorkflowDispatchInputDto('manual', 'audit', isShadow: true))->statePatch['last_tool']['shadow_skipped']);
    }

    /** INPUT: Các dạng ảnh Tool đang dùng. OUTPUT: Gom đúng khay bàn giao, không gửi trực tiếp khi bật queue. */
    public function test_flat_images_and_proof_images_are_queued_for_channel_handoff(): void
    {
        $image = ['type' => 'image', 'url' => 'https://example.test/a.png'];
        $cases = [
            'media.generate_image' => ['ok' => true, 'media_asset_id' => 21, 'url' => $image['url'], 'name' => 'Mẫu', 'mime_type' => 'image/webp'],
            'order.render_quote_image' => ['ok' => true, 'url' => $image['url']],
            'media.attach_library_image' => ['ok' => true, 'media_asset_id' => 22],
            'imposition.analyze_and_quote_image' => ['ok' => true, 'proof_images' => ['client_preview_url' => $image['url'], 'print_url' => 'https://example.test/private.png']],
            'audit.proofs' => ['proof_images' => [['client_preview_url' => $image['url']], ['client_preview_url' => null], 'invalid']],
            'audit.attachment' => ['attachment' => $image],
            'audit.attachments' => ['attachments' => [$image]],
        ];
        foreach ($cases as $key => $payload) {
            $tool = $this->registerTool($key);
            $this->allowToolCall($tool, $payload);
            $node = $this->toolNode($key, data: ['queue_attachments_for_channel' => true]);
            $result = app(WorkflowToolInvocationRunner::class)->execute($node, [], new WorkflowDispatchInputDto('manual', 'audit'));
            $this->assertSame('succeeded', $result->status, $key);
            $state = app(WorkflowRunStateManager::class)->mergePatch([], $result->statePatch);
            $this->assertCount(1, $state[WorkflowRunStateManager::KEY_PENDING_ATTACHMENTS], $key);
            $attachment = $state[WorkflowRunStateManager::KEY_PENDING_ATTACHMENTS][0];
            $this->assertSame('image', $attachment['type']);
            $this->assertSame([], $result->attachments);
            if ($key === 'media.generate_image') {
                $this->assertSame(21, $attachment['media_asset_id']);
                $this->assertSame('Mẫu', $attachment['title']);
                $this->assertSame('image/webp', $attachment['mime']);
            }
            if (isset($payload['proof_images'])) {
                $this->assertSame($image['url'], $attachment['url']);
            }
        }
    }

    /** INPUT: SearchVisualStyleTool ở ba chế độ. OUTPUT: Matcher thật chỉ ghi visual_matches cho live. */
    public function test_visual_search_does_not_persist_matches_in_shadow_or_sandbox(): void
    {
        $parser = Mockery::mock(VisualBriefSignalParser::class);
        $parser->shouldReceive('parse')->andReturn(['raw_text' => '', 'conflicts' => [], 'clarification_questions' => []]);
        $this->app->instance(VisualStyleMatchService::class, new VisualStyleMatchService($parser, Mockery::mock(VisualStyleMatchScorer::class)));
        $policy = Mockery::mock(VisualStyleAutoSelectPolicyService::class);
        $policy->shouldReceive('evaluateAutoSelect')->andReturn([]);
        $this->app->instance(VisualStyleAutoSelectPolicyService::class, $policy);
        $ingredients = Mockery::mock(VisualIngredientMatcherService::class);
        $ingredients->shouldReceive('matchCandidatesBySection')->andReturn([]);
        $ingredients->shouldReceive('extractTopPerSection')->andReturn([]);
        $this->app->instance(VisualIngredientMatcherService::class, $ingredients);
        foreach (['shadow_mode', 'sandbox_mode'] as $mode) {
            $result = json_decode((new SearchVisualStyleTool())->executeSearch(['case_id' => 'audit'], new AgentExecutionContext(variables: [$mode => true])), true);
            $this->assertTrue($result['ok']);
            $this->assertNull($result['match_id']);
            $this->assertDatabaseCount('visual_matches', 0);
        }
        (new SearchVisualStyleTool())->executeSearch(['case_id' => 'audit'], new AgentExecutionContext());
        $this->assertDatabaseCount('visual_matches', 1);
    }

    /** INPUT: UUID, chuỗi số và giá trị trống. OUTPUT: Resource không ép mã lượt AI sang int. */
    public function test_step_resource_preserves_execution_identifiers(): void
    {
        foreach (['a7c314aa-4bc8-4d6e-a109-47dcaa331245', '42', '0', null, ''] as $id) {
            $resource = new AiWorkflowRunStepResource(new AiWorkflowRunStep(['ai_execution_id' => $id]));
            $this->assertSame($id === '' ? null : $id, $resource->toArray(new Request())['ai_execution_id']);
        }
    }

    /** INPUT: respect_entry_guard và quyết định từ chối. OUTPUT: Trả run=null, không query run số 0. */
    public function test_simulation_accepts_entry_guard_and_returns_empty_run_when_declined(): void
    {
        $rules = (new SimulateAiWorkflowRequest())->rules();
        $validated = Validator::make(['respect_entry_guard' => true, 'message' => 'Xin chào'], $rules)->validate();
        $this->assertTrue($validated['respect_entry_guard']);
        $this->assertTrue(Validator::make(['respect_entry_guard' => 'invalid'], $rules)->fails());
        $guard = Mockery::mock(WorkflowEntryGuardEvaluator::class);
        $guard->shouldReceive('evaluate')->once()->withArgs(function ($workflow, $version, WorkflowDispatchInputDto $input): bool {
            return $input->isSandbox && $input->payload['bypass_entry_guard'] === false;
        })->andReturn(['allow' => false, 'reason' => 'audit_declined']);
        $runner = app(WorkflowGraphRunner::class);
        $dispatcher = new WorkflowDispatcherService($runner, app(AiWorkflowVersionService::class), entryGuard: $guard);
        $service = new AiWorkflowRunService($dispatcher, $runner, app(WorkflowChannelResponderRegistry::class));
        $workflow = $this->makeWorkflow();
        $result = $service->simulateTurn($workflow, $validated);
        $this->assertNull($result['run']);
        $this->assertSame('declined_entry_guard', $result['result']['status']);
        $this->assertTrue($result['new_steps']->isEmpty());
        $this->assertDatabaseCount('ai_workflow_runs', 0);

        $missingIdDispatcher = Mockery::mock(WorkflowDispatcherService::class);
        $missingIdDispatcher->shouldReceive('dispatch')->once()->andReturn(['status' => 'skipped']);
        $service = new AiWorkflowRunService($missingIdDispatcher, $runner, app(WorkflowChannelResponderRegistry::class));
        $this->assertNull($service->simulateTurn($workflow, [])['run']);
    }

    /** INPUT: Node ném lỗi bất ngờ hoặc trả failed. OUTPUT: Run đóng failed và chỉ có một bước lỗi. */
    public function test_unexpected_node_exception_closes_run_and_records_failure_once(): void
    {
        foreach ([true, false] as $throws) {
            $type = 'audit_failure_' . (int) $throws;
            $this->registerNode($type, static function () use ($throws): WorkflowStepResultDto {
                if ($throws) {
                    throw new RuntimeException('Lỗi node kiểm thử');
                }
                return WorkflowStepResultDto::failed('Lỗi node kiểm thử');
            });
            $run = $this->makeRun($this->makeWorkflow($type), ['is_sandbox' => true]);
            $summary = app(WorkflowGraphRunner::class)->run($run, new WorkflowDispatchInputDto('manual', 'audit', isSandbox: true));
            $this->assertSame('failed', $summary['status']);
            $this->assertSame('failed', $run->fresh()->status);
            $this->assertSame('Lỗi node kiểm thử', $summary['last_error']);
            $this->assertSame(1, $run->steps()->where('status', 'failed')->count());
            $this->assertSame($type, $run->steps()->first()->node_type);
        }
    }

    /** INPUT: Responder lỗi sau khi node đã thành công. OUTPUT: Run vẫn đóng failed, không kẹt running. */
    public function test_unexpected_reply_exception_also_closes_run(): void
    {
        $this->registerNode('audit_reply_error', static fn (): WorkflowStepResultDto => WorkflowStepResultDto::succeeded(replyText: 'Xin chào'));
        $responder = $this->responder();
        $responder->shouldReceive('sendReply')->once()->andThrow(new RuntimeException('Không gửi được'));
        $run = $this->makeRun($this->makeWorkflow('audit_reply_error'));
        $summary = app(WorkflowGraphRunner::class)->run($run, new WorkflowDispatchInputDto('manual', 'inbox_conversation', 900));
        $this->assertSame('failed', $summary['status']);
        $this->assertSame('Không gửi được', $summary['last_error']);
        $this->assertSame(1, $run->steps()->where('status', 'failed')->count());
    }

    /** INPUT: Responder bỏ gửi vì debounce, sau đó gửi thành công. OUTPUT: Khay ảnh chỉ tiêu thụ sau lượt gửi được. */
    public function test_debounce_skip_preserves_pending_attachments_for_the_next_turn(): void
    {
        $image = ['type' => 'image', 'url' => 'https://example.test/pending.png'];
        $this->registerNode('audit_debounce', static fn (): WorkflowStepResultDto => WorkflowStepResultDto::paused(
            statePatch: [WorkflowRunStateManager::PATCH_CONSUME_ATTACHMENTS => true], replyText: 'Mẫu đã xong', attachments: [$image],
        ));
        $responder = $this->responder();
        $responder->shouldReceive('sendReply')->twice()->andReturn(
            ['status' => 'skipped', 'reason' => 'debounce_superseded_after_llm'], ['status' => 'auto_sent'],
        );
        $run = $this->makeRun($this->makeWorkflow('audit_debounce'), ['state_json' => [WorkflowRunStateManager::KEY_PENDING_ATTACHMENTS => [$image]]]);
        $input = new WorkflowDispatchInputDto('inbox_message', 'inbox_conversation', 900);
        $first = app(WorkflowGraphRunner::class)->run($run, $input);
        $this->assertSame('skipped', $first['replies'][0]['mode']);
        $this->assertSame([$image], $first['state'][WorkflowRunStateManager::KEY_PENDING_ATTACHMENTS]);
        $second = app(WorkflowGraphRunner::class)->run($run->fresh(), $input);
        $this->assertSame('sent', $second['replies'][0]['mode']);
        $this->assertSame([], $second['state'][WorkflowRunStateManager::KEY_PENDING_ATTACHMENTS]);
    }

    /** INPUT: Phiên Shadow được duyệt và chuyển nhân viên. OUTPUT: Cờ Shadow/khóa đúng, không gọi responder thật. */
    public function test_shadow_approval_and_escalation_never_call_channel_responder(): void
    {
        $this->responder()->shouldNotReceive('sendReply', 'saveDraftForApproval', 'escalate', 'isPausedForHuman');
        $this->registerNode('audit_shadow', function ($node, $state, WorkflowDispatchInputDto $input): WorkflowStepResultDto {
            $this->assertTrue($input->isShadow);
            return WorkflowStepResultDto::paused(replyText: 'Chỉ hiển thị trong Shadow', timeoutSeconds: 60);
        });
        $run = $this->makeRun($this->makeWorkflow('audit_shadow'), ['status' => 'waiting_approval', 'is_shadow' => true]);
        $this->expectLock('shd', times: 2);
        $service = app(AiWorkflowRunService::class);
        $approved = $service->approveRun($run, 'approved');
        $this->assertTrue($approved['run']->is_shadow);
        $this->assertNull($approved['run']->timeout_at);
        $this->assertSame('shadow', $approved['result']['replies'][0]['mode']);
        $escalated = $service->escalateRun($approved['run']);
        $this->assertTrue($escalated->is_shadow);
        $this->assertSame('escalated', $escalated->status);
    }

    /** INPUT: Timeout Shadow. OUTPUT: Shadow bỏ qua, job có định danh chống trùng. */
    public function test_shadow_timeout_is_ignored_and_timeout_jobs_are_unique(): void
    {
        $run = $this->makeRun($this->makeWorkflow(), ['is_shadow' => true, 'timeout_at' => now()->subMinute()]);
        $runner = Mockery::mock(WorkflowGraphRunner::class);
        $runner->shouldNotReceive('run');
        $this->responder()->shouldNotReceive('sendReply', 'escalate', 'isPausedForHuman');
        $this->expectLock('shd');
        $job = new TriggerWorkflowTimeoutJob($run->id);
        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame(120, $job->uniqueFor);
        $this->assertSame('ai_wf_timeout:' . $run->id, $job->uniqueId());
        $this->assertNull($job->handle($runner, app(WorkflowChannelResponderRegistry::class)));
        $this->assertTrue($run->fresh()->is_shadow);
        $this->assertSame('waiting_input', $run->fresh()->status);
    }

    /** INPUT: Phiên quá hạn live/Shadow/Sandbox và hai lượt quét. OUTPUT: Chỉ một job duy nhất cho phiên live. */
    public function test_timeout_command_excludes_isolated_runs_and_deduplicates_jobs(): void
    {
        Queue::fake();
        $workflow = $this->makeWorkflow();
        $live = $this->makeRun($workflow, ['timeout_at' => now()->subMinute()]);
        $this->makeRun($workflow, ['timeout_at' => now()->subMinute(), 'is_shadow' => true]);
        $this->makeRun($workflow, ['timeout_at' => now()->subMinute(), 'is_sandbox' => true]);
        $this->artisan('ai-workflow:process-timeouts')->assertExitCode(0);
        $this->artisan('ai-workflow:process-timeouts')->assertExitCode(0);
        Queue::assertPushed(TriggerWorkflowTimeoutJob::class, 1);
        Queue::assertPushed(TriggerWorkflowTimeoutJob::class, static fn ($job): bool => $job->runId === $live->id);
    }

    /** INPUT: Phiên live/Shadow/Sandbox. OUTPUT: Hủy đúng khóa 180 giây; dữ liệu stale không ghi đè phiên đã kết thúc. */
    public function test_manual_run_controls_lock_and_recheck_fresh_status(): void
    {
        $workflow = $this->makeWorkflow();
        foreach (['live', 'shd', 'sbx'] as $mode) {
            $run = $this->makeRun($workflow, ['is_shadow' => $mode === 'shd', 'is_sandbox' => $mode === 'sbx']);
            $this->expectLock($mode);
            $this->assertSame('cancelled', app(AiWorkflowRunService::class)->cancelRun($run)->status);
        }
        foreach (['cancelRun', 'escalateRun'] as $method) {
            $run = $this->makeRun($workflow);
            $this->expectLock('live', before: static function () use ($run): void {
                AiWorkflowRun::query()->whereKey($run->id)->update(['status' => 'completed']);
            });
            try {
                app(AiWorkflowRunService::class)->{$method}($run);
                $this->fail('Phải kiểm lại trạng thái sau khi lấy khóa.');
            } catch (InvalidArgumentException) {
                $this->assertSame('completed', $run->fresh()->status);
            }
        }
    }

    /** INPUT: Chỉ có Shadow/Sandbox đang mở. OUTPUT: Trigger vẫn tạo live; hủy live không đụng hai chế độ thử. */
    public function test_dispatch_and_bulk_cancellation_only_consider_live_runs(): void
    {
        $this->registerNode('audit_dispatch', static fn (): WorkflowStepResultDto => WorkflowStepResultDto::paused());
        $workflow = $this->makeWorkflow('audit_dispatch');
        $shadow = $this->makeRun($workflow, ['is_shadow' => true]);
        $sandbox = $this->makeRun($workflow, ['is_sandbox' => true]);
        $this->expectLock('live');
        $dispatcher = app(WorkflowDispatcherService::class);
        $summaries = $dispatcher->dispatchByTrigger('manual', 'inbox_conversation', 900);
        $this->assertCount(1, $summaries);
        $this->assertSame('waiting_input', $summaries[0]['status']);
        $this->assertSame(1, $dispatcher->cancelActiveRuns('inbox_conversation', 900));
        $this->assertSame('waiting_input', $shadow->fresh()->status);
        $this->assertSame('waiting_input', $sandbox->fresh()->status);
    }

    /** INPUT: Agent trả should_reply=false và có ảnh. OUTPUT: Không nhắn/không gửi ảnh, giữ khay đang chờ. */
    public function test_agent_suppresses_text_and_images_when_reply_is_disabled(): void
    {
        [$executor, $node] = $this->agentExecutor();
        $image = ['type' => 'image', 'url' => 'https://example.test/pending.png'];
        $state = [WorkflowRunStateManager::KEY_PENDING_ATTACHMENTS => [$image]];
        $result = $executor->execute($node, $state, new WorkflowDispatchInputDto('manual', 'audit'));
        $this->assertNull($result->replyText);
        $this->assertSame([], $result->attachments);
        $this->assertSame([$image], app(WorkflowRunStateManager::class)->mergePatch($state, $result->statePatch)[WorkflowRunStateManager::KEY_PENDING_ATTACHMENTS]);
    }

    /** INPUT: Chế độ hậu trường có wait_for_reply=true. OUTPUT: Không pause và validator chặn chế độ gõ sai. */
    public function test_background_agent_does_not_pause_and_collaboration_mode_is_validated(): void
    {
        [$executor, $node] = $this->agentExecutor();
        $node['data']['collaboration_mode'] = ' BACKGROUND_RETURN ';
        $node['data']['wait_for_reply'] = true;
        $this->assertFalse($executor->pausesExecution($node['data']));
        $result = $executor->execute($node, [], new WorkflowDispatchInputDto('manual', 'audit'));
        $this->assertSame('succeeded', $result->status);
        $this->assertSame('next', $result->nextHandle);
        $this->assertSame([], $result->attachments);
        $this->assertCount(1, $result->statePatch[WorkflowRunStateManager::PATCH_APPEND_ATTACHMENTS]);
        foreach ([true, false] as $strict) {
            $errors = $executor->validateData(['collaboration_mode' => 'background_retun'], $strict);
            $this->assertContains('invalid_collaboration_mode', array_column($errors, 'code'));
        }
        $this->assertTrue($executor->pausesExecution(['wait_for_reply' => true]));
    }

    /** INPUT: Agent có Tool đọc/ghi/external trong Shadow/Sandbox. OUTPUT: Chỉ Tool đọc còn được gọi, payload không hạ cờ cô lập. */
    public function test_agent_tools_and_context_remain_isolated_in_shadow_and_sandbox(): void
    {
        foreach (['read', 'write', 'external'] as $impact) {
            $this->registerTool('audit.agent_' . $impact, impact: $impact);
        }
        foreach ([true, false] as $shadow) {
            [$executor, $node] = $this->agentExecutor(inspectRun: function (AgentRunInputDto $input, AiAgent $scoped) use ($shadow): void {
                $this->assertSame(['audit.agent_read'], $scoped->enabledTools());
                $this->assertSame($shadow, $input->context->variable('shadow_mode'));
                $this->assertSame(! $shadow, $input->context->variable('sandbox_mode'));
            }, toolKeys: ['audit.agent_read', 'audit.agent_write', 'audit.agent_external']);
            $result = $executor->execute($node, [], new WorkflowDispatchInputDto('manual', 'audit', payload: [
                'context_variables' => ['shadow_mode' => ! $shadow, 'sandbox_mode' => $shadow],
            ], isShadow: $shadow, isSandbox: ! $shadow));
            $this->assertSame('succeeded', $result->status);
        }
    }

    /** INPUT: Slot đổi nhưng không nối cổng slot_changed. OUTPUT: Vẫn stay/escalate, giữ patch và không rò ảnh khi im lặng. */
    public function test_unwired_slot_change_keeps_stay_and_escalation_behavior(): void
    {
        foreach (['question', 'escalate'] as $branch) {
            $patch = ['slots' => ['qty' => 1000], WorkflowRunStateManager::PATCH_BUMP_BRIEF_VERSION => true];
            [$executor, $node] = $this->agentExecutor([
                'is_slot_changed' => true, 'branch' => $branch, 'state_patch' => $patch, 'ai_run_id' => null,
            ]);
            $node['data']['wait_for_reply'] = true;
            $node['data']['response_routes'] = [['key' => 'question', 'stay_on_node' => true]];
            $result = $executor->execute($node, ['slots' => ['qty' => 500]], new WorkflowDispatchInputDto('inbox_message', 'audit'), [
                'is_resuming_current_node' => true, 'wired_handles' => ['next'],
            ]);
            $this->assertSame(1000, $result->statePatch['slots']['qty']);
            $this->assertNull($result->replyText);
            $this->assertSame([], $result->attachments);
            if ($branch === 'question') {
                $this->assertSame('paused', $result->status);
            } else {
                $this->assertSame('escalated', $result->statePatch['_terminal_status']);
                $this->assertNull($result->nextHandle);
            }
        }
    }

    /** INPUT: Lượt live có cấu hình ảnh. OUTPUT: Payload gốc và context giữ ID hội thoại, provider/model/folder. */
    public function test_inbox_bridge_forwards_conversation_and_image_preferences(): void
    {
        [$bridge, $channel, $conversation, $config, $memory, $typing] = $this->bridgeFixture();
        $config->shouldReceive('agentPresetKey')->andReturn('audit.agent');
        $config->shouldReceive('aiPersonaName')->andReturn('Hoa');
        $config->shouldReceive('resolveImageAiModelTarget')->once()->andReturn(['provider_key' => 'audit_provider', 'model_id' => 'audit_image']);
        $config->shouldReceive('doubleCheckAfterLlm')->andReturn(true);
        $config->shouldReceive('aiTimeoutSeconds')->andReturn(120);
        $memory->shouldReceive('buildWorkflowCompactContext', 'buildWorkflowContextSection')->andReturn('Ngữ cảnh kiểm thử');
        $typing->shouldReceive('stop')->once();
        $signal = Mockery::mock(ConfirmedOrderSignalResolver::class);
        $signal->shouldReceive('hasConfirmedOrder')->andReturn(false);
        $this->app->instance(ConfirmedOrderSignalResolver::class, $signal);
        $dispatcher = Mockery::mock(WorkflowDispatcherContract::class);
        $dispatcher->shouldReceive('dispatch')->once()->withArgs(function (WorkflowDispatchInputDto $input): bool {
            $this->assertSame(900, $input->payload['inbox_conversation_id']);
            $vars = $input->payload['context_variables'];
            $this->assertSame('omni-inbox', $vars['preferred_image_folder']);
            $this->assertSame('audit_provider', $vars['preferred_image_provider']);
            $this->assertSame('audit_image', $vars['preferred_image_model']);
            return true;
        })->andReturn(['status' => 'waiting_input', 'replies' => []]);
        $this->app->instance(WorkflowDispatcherContract::class, $dispatcher);
        $this->dispatchBridge($bridge, $channel, $conversation);
        Event::assertDispatched(ConversationUpdated::class, static fn ($event): bool => $event->reason === 'workflow_updated' && $event->conversation->id === 900);
    }

    /** INPUT: Tin owner được nền tảng gắn inbound/customer. OUTPUT: Nhận vai trò đúng, pause và phát event cập nhật. */
    public function test_inbox_owner_role_is_consistent_and_human_pause_broadcasts(): void
    {
        $classifier = Mockery::mock(WorkflowTurnClassifierContract::class);
        $classifier->shouldReceive('classifyOwnerSummonDirective')->once()->andReturn([
            'decision' => WorkflowTurnClassifierContract::DECISION_PAUSE_FOR_HUMAN, 'reason' => 'audit',
        ]);
        [$bridge, $channel, $conversation, $config] = $this->bridgeFixture($classifier);
        $owner = (object) ['id' => 1, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'Để anh xử lý', 'platform_payload_json' => ['sender_role' => 'owner']];
        $bundle = ['all' => collect([$owner]), 'unseen' => collect([$owner])];
        $this->assertTrue($bridge->collectWorkflowTurnMessages($bundle)->isEmpty());
        $this->assertStringContainsString('[Chủ shop / Nhân viên', $bridge->extractLatestCustomerMessageText($bundle, true));
        $config->shouldReceive('humanPauseMinutes')->once()->andReturn(15);
        $conversation->shouldReceive('update')->once()->withArgs(fn (array $data): bool => isset($data['ai_paused_until']))->andReturn(true);
        $dispatcher = Mockery::mock(WorkflowDispatcherContract::class);
        $dispatcher->shouldReceive('findActiveRunSummary')->andReturn(null);
        $dispatcher->shouldReceive('listSelectableWorkflows')->andReturn([]);
        $dispatcher->shouldReceive('cancelActiveRuns')->once()->andReturn(1);
        $dispatcher->shouldNotReceive('dispatch');
        $this->app->instance(WorkflowDispatcherContract::class, $dispatcher);
        $result = $this->dispatchBridge($bridge, $channel, $conversation, $bundle, true);
        $this->assertSame('owner_requested_human_pause', $result['reason']);
        Event::assertDispatched(ConversationUpdated::class, static fn ($event): bool => $event->reason === 'workflow_updated' && $event->conversation->id === 900);
    }

    /** INPUT: Schema công cụ đơn hàng/thiết kế. OUTPUT: Placeholder contact và tỷ lệ đúng danh mục Media. */
    public function test_domain_tool_schemas_use_valid_contact_and_aspect_ratio_fields(): void
    {
        $order = collect((new UpsertChatDraftOrderTool())->workflowFieldsSchema())->keyBy('key');
        $this->assertSame('{{ contact.name }}', $order['customer_name']['placeholder']);
        $visual = collect((new ProposeVisualExplorationPackTool())->workflowFieldsSchema())->keyBy('key');
        $this->assertSame('select', $visual['aspect_ratio']['type']);
        $this->assertSame(MediaMetadataHelper::aspectRatioValues(), array_column($visual['aspect_ratio']['options'], 'value'));
    }

    /** INPUT: Key, mức tác động, loại và quyền. OUTPUT: Mock Tool đã đăng ký; không cho chạy SDK nếu chưa khai báo. */
    private function registerTool(string $key, ?string $impact = 'read', string $kind = 'php', ?string $permission = null): StudioToolContract
    {
        $contracts = [StudioToolContract::class];
        if ($impact !== null) {
            $contracts[] = HasToolMetadataContract::class;
            $contracts[] = WorkflowCallableToolContract::class;
        }
        $tool = Mockery::mock(implode(', ', $contracts));
        $tool->shouldReceive('key')->andReturn($key);
        $tool->shouldReceive('requiredPermission')->andReturn($permission);
        if ($impact !== null) {
            $tool->shouldReceive('impactLevel')->andReturn($impact);
            $tool->shouldReceive('workflowExecutionKind')->andReturn($kind);
            $tool->shouldReceive('workflowFieldsSchema')->andReturn([]);
        }
        app(AgentToolRegistryContract::class)->register($tool);
        return $tool;
    }

    /** INPUT: Mock Tool, kết quả JSON và bộ kiểm context. OUTPUT: Cho phép đúng một lần gọi SDK giả. */
    private function allowToolCall(StudioToolContract $tool, array $result, ?callable $checkContext = null): void
    {
        $sdk = Mockery::mock(Tool::class);
        $sdk->shouldReceive('handle')->once()->andReturn(json_encode($result, JSON_UNESCAPED_UNICODE));
        $expectation = $tool->shouldReceive('toSdkTool')->once();
        if ($checkContext !== null) {
            $expectation->with(Mockery::on($checkContext));
        }
        $expectation->andReturn($sdk);
    }

    /** INPUT: Key, loại node và dữ liệu bổ sung. OUTPUT: Node Tool có ID target. */
    private function toolNode(string $key, string $type = 'tool_action', array $data = []): array
    {
        return ['id' => 'target', 'type' => $type, 'data' => array_merge(['tool_key' => $key], $data)];
    }

    /** INPUT: Node đích. OUTPUT: Graph tối thiểu trigger → target. */
    private function graph(array $node): array
    {
        return ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'data' => ['trigger_type' => 'manual']], $node],
            'edges' => [['id' => 'edge', 'source' => 'trigger', 'sourceHandle' => 'out', 'target' => 'target']]];
    }

    /** INPUT: Loại node đích. OUTPUT: Workflow published và snapshot, chỉ ghi DB kiểm thử. */
    private function makeWorkflow(string $type = 'handoff_escalate'): AiWorkflow
    {
        $graph = $this->graph(['id' => 'target', 'type' => $type, 'data' => ['mode' => 'approval']]);
        $workflow = AiWorkflow::query()->create([
            'code' => 'audit_' . uniqid(), 'name' => 'Kiểm thử runtime', 'trigger_type' => 'manual',
            'module_scope' => 'omni_inbox', 'status' => 'published', 'published_version' => 1,
            'is_active' => true, 'graph_json' => $graph,
        ]);
        AiWorkflowVersion::query()->create([
            'workflow_id' => $workflow->id, 'version' => 1, 'name' => $workflow->name,
            'trigger_type' => 'manual', 'graph_json' => $graph, 'checksum' => hash('sha256', json_encode($graph)), 'published_at' => now(),
        ]);
        return $workflow;
    }

    /** INPUT: Workflow và thuộc tính ghi đè. OUTPUT: Run giả lập đang neo target. */
    private function makeRun(AiWorkflow $workflow, array $attributes = []): AiWorkflowRun
    {
        return AiWorkflowRun::query()->create(array_merge([
            'workflow_id' => $workflow->id, 'workflow_version' => 1, 'correlation_type' => 'inbox_conversation',
            'correlation_id' => 900, 'status' => 'waiting_input', 'current_node_id' => 'target',
            'state_json' => [], 'is_sandbox' => false, 'is_shadow' => false, 'started_at' => now(),
        ], $attributes));
    }

    /** INPUT: Loại node và callback. OUTPUT: Executor giả đăng ký qua contract. */
    private function registerNode(string $type, callable $execute): void
    {
        $node = Mockery::mock(WorkflowNodeExecutorContract::class);
        $node->shouldReceive('type')->andReturn($type);
        $node->shouldReceive('executionMode')->andReturn('php');
        $node->shouldReceive('execute')->andReturnUsing($execute);
        app(WorkflowNodeRegistryContract::class)->register($node);
    }

    /** INPUT: Không có. OUTPUT: Registry mới với responder mock, ngăn mọi gửi thật. */
    private function responder(): WorkflowChannelResponderContract
    {
        $registry = new WorkflowChannelResponderRegistry();
        $responder = Mockery::mock(WorkflowChannelResponderContract::class);
        $responder->shouldReceive('channelType')->andReturn('inbox_conversation');
        $registry->register($responder);
        $this->app->instance(WorkflowChannelResponderRegistry::class, $registry);
        return $responder;
    }

    /** INPUT: Chế độ, số lần và callback cạnh tranh. OUTPUT: Mock khóa kiểm key/TTL, vẫn chạy callback nghiệp vụ. */
    private function expectLock(string $mode, int $times = 1, ?callable $before = null): void
    {
        $lock = Mockery::mock();
        $lock->shouldReceive('block')->times($times)->with(10, Mockery::type('callable'))->andReturnUsing(static function ($seconds, $callback) use ($before) {
            if ($before !== null) {
                $before();
            }
            return $callback();
        });
        Cache::shouldReceive('lock')->with('ai_wf_run:inbox_conversation:900:' . $mode, 180)->times($times)->andReturn($lock);
    }

    /** INPUT: Phân loại, callback kiểm ngữ cảnh và bộ Tool. OUTPUT: Executor Agent giả có ảnh, should_reply=false. */
    private function agentExecutor(?array $classified = null, ?callable $inspectRun = null, array $toolKeys = []): array
    {
        $agent = AiAgent::query()->create(['code' => 'audit.agent_' . uniqid(), 'name' => 'Agent kiểm thử', 'module_scope' => 'omni_inbox', 'system_prompt' => 'Kiểm thử', 'is_active' => true, 'enabled_tools_json' => $toolKeys]);
        $runner = Mockery::mock(AgentStudioRunner::class);
        $runner->shouldReceive('resolveAgent')->andReturn($agent);
        $runner->shouldReceive('executePrepared')->andReturnUsing(function ($execution, AgentRunInputDto $input, AiAgent $scoped) use ($agent, $classified, $inspectRun): AgentRunResultDto {
            if ($inspectRun !== null) {
                $inspectRun($input, $scoped);
            }
            if ($classified !== null) {
                $this->assertSame(1000, $input->context->variable('workflow_slots')['qty']);
            }
            return new AgentRunResultDto(
                executionId: $execution->id, agentId: $agent->id, agentCode: $agent->code, conversationId: null,
                text: 'Không gửi', structuredData: ['should_reply' => false, 'reply_text' => 'Không gửi'],
                toolTraces: [['tool_key' => 'media.generate_image', 'status' => 'ok', 'result_data' => [
                    'ok' => true, 'media_asset_id' => 321, 'url' => 'https://example.test/generated.png', 'mime_type' => 'image/png',
                ]]],
            );
        });
        $classifier = Mockery::mock(AgentStepResumeClassifier::class);
        if ($classified !== null) {
            $classifier->shouldReceive('classify')->once()->andReturn($classified);
        }
        $executor = new AgentStepNodeExecutor($runner, app(AiRouterNodeExecutor::class), app(WorkflowStateInterpolator::class), resumeClassifier: $classifier);
        return [$executor, ['id' => 'agent', 'type' => 'agent_step', 'data' => ['agent_source' => 'fixed', 'agent_code' => $agent->code]]];
    }

    /** INPUT: Classifier tùy chọn. OUTPUT: Bridge và ngữ cảnh kênh giả, event được giữ lại cho assertion. */
    private function bridgeFixture(?WorkflowTurnClassifierContract $classifier = null): array
    {
        Event::fake([ConversationUpdated::class]);
        $config = Mockery::mock(OmniInboxConfigService::class);
        $memory = Mockery::mock(AgentMemoryAssembler::class);
        $typing = Mockery::mock(TypingIndicatorCoordinator::class);
        $channel = new InboxChannel(['name' => 'Kênh kiểm thử', 'platform' => 'zalo_personal']);
        $channel->id = 90;
        $conversation = Mockery::mock(InboxConversation::class)->makePartial();
        $conversation->id = 900;
        $conversation->ai_mode = 'ai_auto';
        $conversation->setRelation('contact', null);
        $conversation->shouldReceive('fresh')->andReturnSelf();
        return [new WorkflowDispatchBridge($config, $memory, $typing, $classifier), $channel, $conversation, $config, $memory, $typing];
    }

    /** INPUT: Bridge, kênh, hội thoại và cụm tin. OUTPUT: Kết quả live, mọi dịch vụ ngoài đã mock. */
    private function dispatchBridge(WorkflowDispatchBridge $bridge, InboxChannel $channel, InboxConversation $conversation, array $bundle = [], bool $owner = false): array
    {
        return $bridge->dispatchLive(
            workflowId: 1, channel: $channel, conversation: $conversation, driver: null, windowBundle: $bundle,
            writingProfile: null, writingSnapshot: null, visualStyle: null, autoImageAllowed: true,
            actingUserId: null, forceDraftOnly: false, replyWindowOpen: true, replyWindowReason: null, hasPendingOwnerSummon: $owner,
        );
    }
}
