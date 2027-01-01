<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Enums\WorkflowStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Models\AiWorkflowVersion;
use Modules\AiWorkflow\Services\Expression\SafeExpressionEvaluator;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphValidator;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AiWorkflowApiAndValidatorTest extends TestCase
{
    use RefreshDatabase;

    private function admin(array $perms = ['workflow.view', 'workflow.create', 'workflow.update', 'workflow.publish', 'workflow.manage']): User
    {
        static $seq = 0;
        $seq++;

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => "Workflow Admin {$seq}",
            'email'    => "workflow-admin-{$seq}@example.test",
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
     * @return array<string, mixed>
     */
    private function validGraph(): array
    {
        return [
            'nodes' => [
                ['id' => 'n1', 'type' => 'trigger', 'data' => ['label' => 'Tin nhắn mới']],
                [
                    'id'   => 'n2',
                    'type' => 'collect_brief',
                    'data' => [
                        'label' => 'Gom thông số tem',
                        'slots' => [
                            ['key' => 'surface', 'label' => 'Bề mặt', 'required' => true],
                            ['key' => 'qty', 'label' => 'Số lượng', 'required' => true],
                        ],
                    ],
                ],
                [
                    'id'   => 'n3',
                    'type' => 'tool_action',
                    'data' => ['label' => 'Tra kho', 'tool_key' => 'studio.query_data', 'arguments' => ['entity' => 'product']],
                ],
                [
                    'id'   => 'n4',
                    'type' => 'condition',
                    'data' => ['label' => 'Giá > 0?', 'expression' => 'state.price > 0 and slots.qty >= 500'],
                ],
                ['id' => 'n5', 'type' => 'handoff_escalate', 'data' => ['label' => 'Chuyển nhân viên']],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 'n1', 'sourceHandle' => 'out', 'target' => 'n2'],
                ['id' => 'e2', 'source' => 'n2', 'sourceHandle' => 'complete', 'target' => 'n3'],
                ['id' => 'e3', 'source' => 'n3', 'sourceHandle' => 'success', 'target' => 'n4'],
                ['id' => 'e4', 'source' => 'n4', 'sourceHandle' => 'false', 'target' => 'n5'],
                ['id' => 'e5', 'source' => 'n4', 'sourceHandle' => 'true', 'target' => 'n2'], // Loop qua node có pause -> HỢP LỆ
            ],
        ];
    }

    public function test_safe_expression_evaluator_blocks_dangerous_syntax_and_objects(): void
    {
        $evaluator = app(SafeExpressionEvaluator::class);

        $this->assertTrue($evaluator->evaluateBoolean('state.price > 0 and slots.qty >= 500', [
            'state' => ['price' => 350000],
            'slots' => ['qty' => 500],
        ]));
        $this->assertTrue($evaluator->evaluateBoolean('str_contains(message, "tem") and in_array(slots.shape, ["tron", "vuong"])', [
            'message' => 'Cho em hỏi in TEM tròn',
            'slots'   => ['shape' => 'tron'],
        ]));
        $this->assertTrue($evaluator->evaluateBoolean('is_empty(slots.size)', ['slots' => ['size' => '']]));

        // Object PHP bị lọc thành null -> không bao giờ gọi được method object.
        $this->assertNull($evaluator->evaluate('state.obj', ['state' => ['obj' => new \stdClass()]]));

        // Chặn cú pháp nguy hiểm.
        foreach (['state.user->delete()', 'App\\Models\\User::all()', 'new stdClass()', 'constant("APP_KEY")', '`ls`'] as $bad) {
            $this->assertNotNull($evaluator->validate($bad), "Expected invalid expression: {$bad}");
        }
    }

    public function test_graph_validator_catches_orphans_handles_expressions_and_instant_loops(): void
    {
        $validator = app(WorkflowGraphValidator::class);

        $this->assertSame([], $validator->validateForPublish($this->validGraph()));

        // Vòng lặp kín không đi qua node tạm dừng + node mồ côi + biểu thức sai.
        $badGraph = [
            'nodes' => [
                ['id' => 't1', 'type' => 'trigger', 'data' => []],
                ['id' => 'c1', 'type' => 'condition', 'data' => ['expression' => 'state.price > 0']],
                ['id' => 'c2', 'type' => 'condition', 'data' => ['expression' => 'state.price ==']],
                ['id' => 'orphan', 'type' => 'handoff_escalate', 'data' => []],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'c1'],
                ['id' => 'e2', 'source' => 'c1', 'sourceHandle' => 'true', 'target' => 'c2'],
                ['id' => 'e3', 'source' => 'c2', 'sourceHandle' => 'true', 'target' => 'c1'],
                ['id' => 'e4', 'source' => 'c1', 'sourceHandle' => 'bad_port', 'target' => 'c2'],
            ],
        ];

        $errors = $validator->validateForPublish($badGraph);
        $codes = array_column($errors, 'code');

        $this->assertContains('infinite_loop', $codes);
        $this->assertContains('orphan_node', $codes);
        $this->assertContains('invalid_expression', $codes);
        $this->assertContains('invalid_source_handle', $codes);
    }

    public function test_workflow_crud_publish_versioning_rollback_and_delete_guard(): void
    {
        $admin = $this->admin();
        $headers = $this->token($admin);

        // Catalog trả đủ 9 node types + triggers + tools.
        $this->getJson('/api/v1/admin/ai-workflow/catalog', $headers)
            ->assertOk()
            ->assertJsonCount(9, 'data.node_types')
            ->assertJsonPath('data.expression_roots.0', 'slots');

        // Tạo draft với sơ đồ rỗng -> OK.
        $createRes = $this->postJson('/api/v1/admin/ai-workflow/workflows', [
            'name'         => 'Tư vấn Tem Nhãn',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'graph_json'   => ['nodes' => [], 'edges' => []],
        ], $headers)->assertCreated();

        $workflowId = (int) $createRes->json('data.id');

        // Publish khi sơ đồ rỗng -> 422 kèm validation_errors.
        $this->postJson("/api/v1/admin/ai-workflow/workflows/{$workflowId}/publish", [], $headers)
            ->assertStatus(422)
            ->assertJsonPath('errors.validation_errors.0.code', 'empty_nodes');

        // Cập nhật sơ đồ hợp lệ & Publish v1.
        $this->putJson("/api/v1/admin/ai-workflow/workflows/{$workflowId}", [
            'graph_json' => $this->validGraph(),
        ], $headers)->assertOk();

        $this->postJson("/api/v1/admin/ai-workflow/workflows/{$workflowId}/publish", [
            'change_note' => 'Phát hành đầu tiên',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.version.version', 1)
            ->assertJsonPath('data.workflow.status', WorkflowStatus::Published->value)
            ->assertJsonPath('data.workflow.published_version', 1);

        // Sửa tên bản nháp không làm thay đổi snapshot v1.
        $this->putJson("/api/v1/admin/ai-workflow/workflows/{$workflowId}", [
            'name' => 'Tư vấn Tem Nhãn V2',
        ], $headers)->assertOk();

        $v1 = AiWorkflowVersion::query()->where('workflow_id', $workflowId)->where('version', 1)->firstOrFail();
        $this->assertSame('Tư vấn Tem Nhãn', $v1->name);

        // Publish v2 -> rollback về v1 sẽ tạo v3 (append-only).
        $this->postJson("/api/v1/admin/ai-workflow/workflows/{$workflowId}/publish", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.version.version', 2);

        $this->postJson("/api/v1/admin/ai-workflow/workflows/{$workflowId}/versions/1/rollback", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.name', 'Tư vấn Tem Nhãn')
            ->assertJsonPath('data.published_version', 3);

        $this->getJson("/api/v1/admin/ai-workflow/workflows/{$workflowId}/versions", $headers)
            ->assertOk()
            ->assertJsonCount(3, 'data.items');

        // Duplicate tạo bản sao draft mới.
        $dupRes = $this->postJson("/api/v1/admin/ai-workflow/workflows/{$workflowId}/duplicate", [], $headers)
            ->assertCreated()
            ->assertJsonPath('data.status', WorkflowStatus::Draft->value);
        $dupId = (int) $dupRes->json('data.id');

        // Chặn xóa nếu có phiên chạy đang hoạt động.
        AiWorkflowRun::query()->create([
            'workflow_id'      => $workflowId,
            'workflow_version' => 3,
            'correlation_type' => 'inbox_conversation',
            'correlation_id'   => 99,
            'status'           => WorkflowRunStatus::WaitingInput->value,
            'current_node_id'  => 'n2',
            'is_sandbox'       => false,
        ]);

        $this->deleteJson("/api/v1/admin/ai-workflow/workflows/{$workflowId}", [], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['workflow']);

        // Xóa bản sao không có phiên chạy -> 204.
        $this->deleteJson("/api/v1/admin/ai-workflow/workflows/{$dupId}", [], $headers)->assertNoContent();

        // Kiểm tra phân quyền: user chỉ có `workflow.view` không được tạo/publish.
        $this->app['auth']->forgetGuards();
        $viewer = $this->admin(['workflow.view']);
        $this->postJson('/api/v1/admin/ai-workflow/workflows', ['name' => 'No Perm'], $this->token($viewer))
            ->assertForbidden();
        $this->postJson("/api/v1/admin/ai-workflow/workflows/{$workflowId}/publish", [], $this->token($viewer))
            ->assertForbidden();
    }

    public function test_validate_graph_endpoint_returns_node_errors(): void
    {
        $admin = $this->admin(['workflow.view']);

        $this->postJson('/api/v1/admin/ai-workflow/workflows/validate-graph', [
            'graph_json' => [
                'nodes' => [['id' => 'bad_node', 'type' => 'condition', 'data' => ['expression' => 'state.x >']]],
                'edges' => [],
            ],
        ], $this->token($admin))
            ->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.errors.0.node_id', 'bad_node');

        $this->assertInstanceOf(AiWorkflow::class, AiWorkflow::query()->make());
    }

    public function test_table_schema_is_registered_and_list_filters_work(): void
    {
        $viewer = $this->admin(['workflow.view', 'workflow.create']);
        $headers = $this->token($viewer);

        $this->getJson('/api/v1/admin/core/tables/ai_workflow', $headers)
            ->assertOk()
            ->assertJsonPath('data.scope', 'ai_workflow')
            ->assertJsonStructure([
                'data' => [
                    'scope',
                    'filters',
                    'columns',
                    'bulk_actions',
                ],
            ]);

        $this->postJson('/api/v1/admin/ai-workflow/workflows', [
            'name'         => 'Quy trình Tem Nhãn',
            'code'         => 'wf_sticker_1',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'is_active'    => true,
        ], $headers)->assertCreated();

        $this->postJson('/api/v1/admin/ai-workflow/workflows', [
            'name'         => 'Quy trình Công Nợ Định Kỳ',
            'code'         => 'wf_debt_cron',
            'module_scope' => 'order',
            'trigger_type' => 'schedule_cron',
            'is_active'    => false,
        ], $headers)->assertCreated();

        $this->getJson('/api/v1/admin/ai-workflow/workflows?module_scope=omni_inbox&is_active=1', $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.code', 'wf_sticker_1')
            ->assertJsonPath('data.status_counts.all', 2);
    }

    public function test_malibu_starter_template_expressions_catalog_sync_and_task_center_adapter(): void
    {
        $validator = app(WorkflowGraphValidator::class);
        $evaluator = app(SafeExpressionEvaluator::class);

        // 1. Biểu thức mẫu trong starter templates an toàn cả khi chưa có kết quả hoặc null hoặc price = 0
        $stickerExpr = 'state.catalog_match_first != null and (state.catalog_match_first.price ?? 0) > 0';
        $this->assertNull($evaluator->validate($stickerExpr));
        $this->assertFalse($evaluator->evaluateBoolean($stickerExpr, ['state' => []]));
        $this->assertFalse($evaluator->evaluateBoolean($stickerExpr, ['state' => ['catalog_match_first' => null]]));
        $this->assertFalse($evaluator->evaluateBoolean($stickerExpr, ['state' => ['catalog_match_first' => ['price' => 0]]]));
        $this->assertTrue($evaluator->evaluateBoolean($stickerExpr, ['state' => ['catalog_match_first' => ['price' => 350000]]]));

        $cupExpr = '(slots.qty ?? 0) >= 500 and state.cup_product_first != null and (state.cup_product_first.price ?? 0) > 0';
        $this->assertNull($evaluator->validate($cupExpr));
        $this->assertFalse($evaluator->evaluateBoolean($cupExpr, ['slots' => ['qty' => 300], 'state' => ['cup_product_first' => ['price' => 1200]]]));
        $this->assertTrue($evaluator->evaluateBoolean($cupExpr, ['slots' => ['qty' => 500], 'state' => ['cup_product_first' => ['price' => 1200]]]));

        // 2. Ngay trên DB mới (chưa gọi syncAll), đồ thị dùng preset omni_inbox.sales_consultant vẫn pass validateForPublish
        $templateGraph = [
            'nodes' => [
                ['id' => 't1', 'type' => 'trigger', 'data' => ['trigger_type' => 'inbox_message']],
                [
                    'id'   => 'b1',
                    'type' => 'collect_brief',
                    'data' => ['slots' => [['key' => 'qty', 'label' => 'Số lượng', 'type' => 'number', 'required' => true]]],
                ],
                [
                    'id'   => 'q1',
                    'type' => 'tool_action',
                    'data' => [
                        'tool_key'           => 'studio.query_data',
                        'output_key'         => 'catalog_match',
                        'extract_first_item' => true,
                        'arguments'          => ['entity' => 'product', 'keyword' => 'tem decal'],
                    ],
                ],
                ['id' => 'c1', 'type' => 'condition', 'data' => ['expression' => $stickerExpr]],
                [
                    'id'   => 'a1',
                    'type' => 'agent_step',
                    'data' => [
                        'agent_code'      => 'omni_inbox.sales_consultant',
                        'skill_codes'     => [
                            'writing_style.vietnamese_voice_craft',
                            'omni_inbox.sales_consultation',
                            'product.catalog_lookup',
                            'order.chat_draft_and_quote',
                        ],
                        'tool_keys'       => ['studio.query_data', 'order.upsert_draft_from_chat', 'order.render_quote_image'],
                        'prompt_template' => 'Báo giá {{ slots.qty }} tem.',
                    ],
                ],
                ['id' => 'h1', 'type' => 'handoff_escalate', 'data' => ['mode' => 'escalate']],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'b1'],
                ['id' => 'e2', 'source' => 'b1', 'sourceHandle' => 'complete', 'target' => 'q1'],
                ['id' => 'e3', 'source' => 'q1', 'sourceHandle' => 'success', 'target' => 'c1'],
                ['id' => 'e4', 'source' => 'c1', 'sourceHandle' => 'true', 'target' => 'a1'],
                ['id' => 'e5', 'source' => 'c1', 'sourceHandle' => 'false', 'target' => 'h1'],
            ],
        ];
        $this->assertSame([], $validator->validateForPublish($templateGraph));

        // 3. Catalog endpoint tự đồng bộ System Agent & Skills lên DB mới
        $admin = $this->admin();
        $catRes = $this->getJson('/api/v1/admin/ai-workflow/catalog', $this->token($admin))->assertOk();
        $agentCodes = collect($catRes->json('data.agents'))->pluck('code')->all();
        $this->assertContains('omni_inbox.sales_consultant', $agentCodes);

        // 4. TaskCenter adapter được đăng ký đầy đủ
        if (class_exists(\Modules\TaskCenter\Registries\TaskRunAdapterRegistry::class)) {
            $this->assertTrue(app(\Modules\TaskCenter\Registries\TaskRunAdapterRegistry::class)->has('aiworkflow', 'workflow.run_failed'));
        }
    }
}
