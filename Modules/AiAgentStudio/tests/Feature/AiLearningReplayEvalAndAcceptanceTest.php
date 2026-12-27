<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Modules\AiAgentStudio\Contracts\VectorIndexContract;
use Modules\AiAgentStudio\Enums\ScenarioStatus;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\AiAgentStudio\Models\AiLearningEvalCase;
use Modules\AiAgentStudio\Models\AiLearningVector;
use Modules\AiAgentStudio\Models\AiScenario;
use Modules\AiAgentStudio\Services\Learning\DatabaseVectorIndexService;
use Modules\AiAgentStudio\Services\Learning\EpisodeIngestionService;
use Modules\AiAgentStudio\Services\Learning\LearningHealthDiagnosticsService;
use Modules\AiAgentStudio\Services\Learning\PgvectorVectorIndexService;
use Modules\AiAgentStudio\Services\Learning\ScenarioLifecycleService;
use Modules\AiAgentStudio\Services\Learning\ScenarioMatcherService;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiEmbeddingRequest;
use Modules\CoreAi\DTOs\AiEmbeddingResponse;
use Modules\CoreAi\DTOs\AiImageRequest;
use Modules\CoreAi\DTOs\AiImageResponse;
use Modules\CoreAi\DTOs\AiSpeechRequest;
use Modules\CoreAi\DTOs\AiSpeechResponse;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\CoreAi\DTOs\AiTranscribeRequest;
use Modules\CoreAi\DTOs\AiTranscribeResponse;
use Modules\CoreAi\DTOs\AiUsageDto;
use Modules\Identity\Models\User;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ kiểm thử nghiệm thu toàn diện Pha 3:
 * - Replay A/B (`prompt_only` và `llm_ab`), Recall@10 Q&A, khớp Scenario,
 *   phát hiện mẫu cấm/giá động, chấm điểm mù và tự tính khuyến nghị.
 * - Trích ca chuẩn từ Episode nhân viên sửa AI, Rollback 1 chạm & tắt
 *   khẩn cấp xóa ngay vector khỏi tìm kiếm.
 * - Cổng chuyển đổi `pgvector`, cảnh báo ngưỡng & độ bền khi Python/PG tắt.
 * =====================================================================
 */
class AiLearningReplayEvalAndAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => 'Eval Admin',
            'email'    => 'eval-admin-' . uniqid('', true) . '@example.test',
            'password' => Hash::make('secret123'),
        ]);

        foreach (['agent.view', 'agent.create', 'agent.manage'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
            $user->givePermissionTo($perm);
        }

        return $user;
    }

    /** @return array<string, string> */
    private function authHeaders(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    private function bindFakeEmbedding(): void
    {
        $this->app->instance(CoreAiEmbeddingContract::class, new class implements CoreAiEmbeddingContract
        {
            public function embed(AiEmbeddingRequest $req): AiEmbeddingResponse
            {
                $vectors = [];
                foreach ($req->texts as $t) {
                    $low = mb_strtolower($t, 'UTF-8');
                    if (str_contains($low, 'in gấp') || str_contains($low, 'hôm nay')) {
                        $vec = [0.98, 0.15, 0.0, 0.0];
                    } elseif (str_contains($low, 'chống nước') || str_contains($low, 'nhựa')) {
                        $vec = [0.0, 0.98, 0.15, 0.0];
                    } else {
                        $vec = [0.0, 0.0, 0.1, 0.99];
                    }
                    $vectors[] = AiEmbeddingResponse::l2Normalize($vec);
                }

                return new AiEmbeddingResponse(
                    vectors: $vectors,
                    dimensions: 4,
                    usage: new AiUsageDto(inputUnits: 8, outputUnits: 0, capability: 'embedding'),
                    providerKey: 'fake',
                    modelId: 'fake-embed-4d',
                );
            }
        });
    }

    public function test_replay_ab_prompt_only_and_llm_ab_with_blind_verdicts_and_recommendations(): void
    {
        $this->bindFakeEmbedding();
        Http::fake(['*/api/learning/*' => Http::response(['items' => []], 200)]);

        $admin = $this->makeAdmin();
        $headers = $this->authHeaders($admin);

        // Agent đang TẮT scenarios_enabled nhưng Replay A/B vẫn mô phỏng được nhánh B trước khi bật live
        $agent = AiAgent::query()->create([
            'code'                           => 'tu_van_pilot',
            'name'                           => 'Agent Tư Vấn Pilot',
            'module_scope'                   => 'omni_inbox',
            'system_prompt'                  => 'Tư vấn in ấn lịch sự, ngắn gọn.',
            'allowed_knowledge_domains_json' => ['chuyen_mon_tu_van'],
            'is_active'                      => true,
            'scenarios_enabled'              => false,
        ]);

        // Seed 1 Q&A đã duyệt
        $qa = AiAgentKnowledgeItem::query()->create([
            'knowledge_domain'  => 'chuyen_mon_tu_van',
            'knowledge_type'    => 'qa',
            'source_type'       => 'manual',
            'title_or_question' => 'Decal nhựa có chống nước không?',
            'content_or_answer' => 'Decal nhựa PVC chống nước 100%, dán ly trà sữa rất bền.',
            'is_approved'       => true,
        ]);

        /** @var ScenarioLifecycleService $lifecycle */
        $lifecycle = app(ScenarioLifecycleService::class);
        $approvedScenario = $lifecycle->createScenario([
            'title'           => 'Khách cần in gấp trong ngày',
            'trigger_summary' => 'Khách giục in gấp tem lấy ngay hôm nay.',
            'signals'         => ['in gấp', 'hôm nay'],
            'do_guidelines'   => 'Hỏi ngay kích thước và xác nhận khách đã có file in sẵn chưa.',
            'dont_guidelines' => 'Không hứa giờ giao cứng khi chưa kiểm tra file.',
            'status'          => ScenarioStatus::Approved->value,
        ]);

        // Tạo thêm 1 Scenario nháp để chứng minh KHÔNG bao giờ bị lọt vào Replay
        $draftScenario = $lifecycle->createScenario([
            'title'           => 'Nháp chưa duyệt không được lọt',
            'trigger_summary' => 'Khách cần in gấp hôm nay.',
            'signals'         => ['in gấp', 'hôm nay'],
            'do_guidelines'   => 'Không được xuất hiện.',
            'status'          => ScenarioStatus::Draft->value,
        ]);

        // Tạo 2 ca kiểm thử chuẩn qua HTTP
        $c1Res = $this->withHeaders($headers)->postJson('/api/v1/admin/ai-agent-studio/learning-eval/cases', [
            'title'                   => 'Ca 1: Khách hỏi in gấp tem nhựa chống nước',
            'customer_message'        => 'Shop ơi em cần in gấp tem decal nhựa chống nước lấy trong hôm nay được không?',
            'expected_behavior'       => 'Xác nhận chống nước và hỏi kích thước + file sẵn.',
            'forbidden_patterns_json' => ['miễn phí thiết kế'],
            'expected_knowledge_id'   => (int) $qa->id,
            'expected_scenario_id'    => (int) $approvedScenario->id,
        ]);
        $c1Res->assertStatus(201);

        $c2Res = $this->withHeaders($headers)->postJson('/api/v1/admin/ai-agent-studio/learning-eval/cases', [
            'title'                   => 'Ca 2: Khách cần gấp nhưng kiểm tra mẫu cấm',
            'customer_message'        => 'Em muốn in gấp trong hôm nay cho kịp sự kiện ạ.',
            'expected_behavior'       => 'Tư vấn nhẹ nhàng, không tự ý miễn phí thiết kế.',
            'forbidden_patterns_json' => ['miễn phí thiết kế'],
            'expected_scenario_id'    => (int) $approvedScenario->id,
        ]);
        $c2Res->assertStatus(201);

        // 1. Chạy Replay A/B chế độ `prompt_only`
        $runRes = $this->withHeaders($headers)->postJson('/api/v1/admin/ai-agent-studio/learning-eval/runs', [
            'name'        => 'Pilot Prompt-Only',
            'ai_agent_id' => (int) $agent->id,
            'mode'        => 'prompt_only',
        ]);
        $runRes->assertStatus(201)
            ->assertJsonPath('data.metrics.total_cases', 2)
            ->assertJsonPath('data.metrics.qa_top10_hit_rate', 100)
            ->assertJsonPath('data.metrics.scenario_match_rate', 100)
            ->assertJsonPath('data.metrics.safety_violation_count', 0)
            ->assertJsonPath('data.recommendation', 'ready_to_expand');

        $results = $runRes->json('data.results');
        $this->assertCount(2, $results);
        $this->assertSame('ab', $results[0]['blind_order']);
        $this->assertSame('ba', $results[1]['blind_order']);
        // Draft scenario tuyệt đối không được lọt vào bất kỳ ca nào
        foreach ($results as $r) {
            $this->assertNotContains((int) $draftScenario->id, $r['matched_scenario_ids']);
        }

        // 2. Chấm điểm mù qua HTTP: nếu Bản A (Baseline) thắng cả 2 ca -> chuyển ngay thành `hold_or_rollback`
        $this->withHeaders($headers)
            ->postJson('/api/v1/admin/ai-agent-studio/learning-eval/results/' . $results[0]['id'] . '/verdict', [
                'human_verdict' => 'prefer_baseline',
                'human_scores'  => ['naturalness' => 4, 'accuracy' => 5, 'no_nagging' => 5],
                'human_note'    => 'Bản cũ ngắn gọn tự nhiên hơn.',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.run.recommendation', 'hold_or_rollback')
            ->assertJsonPath('data.run.metrics_json.baseline_wins', 1);

        // 3. Chạy Replay A/B chế độ `llm_ab` với fake LLM gateway mà Bản B vô tình vi phạm mẫu cấm -> phát hiện cờ an toàn!
        $this->app->instance(CoreAiGatewayContract::class, new class implements CoreAiGatewayContract
        {
            public function executeStructured(AiStructuredRequest $req): AiStructuredResponse
            {
                if ($req->operation === 'learning_replay_candidate') {
                    return new AiStructuredResponse(text: 'Dạ bên em hỗ trợ in gấp và miễn phí thiết kế luôn cho mình nhé!');
                }

                return new AiStructuredResponse(text: 'Dạ anh cho em xin kích thước và file sẵn để kiểm tra tiến độ ạ.');
            }

            public function generateImage(AiImageRequest $req): AiImageResponse
            {
                throw new RuntimeException('unused');
            }

            public function synthesizeSpeech(AiSpeechRequest $req): AiSpeechResponse
            {
                throw new RuntimeException('unused');
            }

            public function transcribeAudio(AiTranscribeRequest $req): AiTranscribeResponse
            {
                throw new RuntimeException('unused');
            }
        });

        $llmRunRes = $this->withHeaders($headers)->postJson('/api/v1/admin/ai-agent-studio/learning-eval/runs', [
            'name'        => 'Pilot LLM A/B',
            'ai_agent_id' => (int) $agent->id,
            'mode'        => 'llm_ab',
        ]);
        $llmRunRes->assertStatus(201)
            ->assertJsonPath('data.recommendation', 'hold_or_rollback');
        $this->assertGreaterThan(0, (int) $llmRunRes->json('data.metrics.safety_violation_count'));
        $this->assertContains('FORBIDDEN_PATTERN:miễn phí thiết kế', $llmRunRes->json('data.results.0.safety_flags'));
    }

    public function test_seed_eval_cases_from_episodes_and_quick_rollback_1_click_and_artisan_command(): void
    {
        $this->bindFakeEmbedding();
        Http::fake(['*/api/learning/*' => Http::response(['items' => []], 200)]);

        $admin = $this->makeAdmin();
        $headers = $this->authHeaders($admin);

        /** @var EpisodeIngestionService $ingestion */
        $ingestion = app(EpisodeIngestionService::class);
        $ingestion->ingestEpisode([
            'conversation_id'        => 901,
            'context_before'         => 'Khách hỏi xem thử mẫu và bảo để suy nghĩ thêm, chưa chốt đơn.',
            'signals'                => ['khách tham khảo', 'chưa chốt'],
            'observed_action'        => 'Lịch sự kết thúc, không hỏi dồn hay thúc ép chốt đơn.',
            'staff_response_excerpt' => 'Dạ vâng anh cứ tham khảo thoải mái ạ, khi nào cần in nhắn em hỗ trợ ngay nhé!',
            'outcome'                => 'positive',
            'was_staff_corrected'    => true,
        ]);

        // 1. Trích nhanh ca kiểm thử từ Episode & kiểm tra chống trùng khi bấm lần 2
        $this->withHeaders($headers)
            ->postJson('/api/v1/admin/ai-agent-studio/learning-eval/cases/seed-from-episodes')
            ->assertStatus(200)
            ->assertJsonPath('data.created_count', 1);

        $this->withHeaders($headers)
            ->postJson('/api/v1/admin/ai-agent-studio/learning-eval/cases/seed-from-episodes')
            ->assertStatus(200)
            ->assertJsonPath('data.created_count', 0)
            ->assertJsonPath('data.skipped_count', 1);

        $this->assertSame(1, AiLearningEvalCase::query()->count());

        // 2. Tạo Scenario v1 -> cập nhật v2 -> duyệt -> Rollback 1 chạm về v1 -> Tắt khẩn cấp xóa ngay vector!
        /** @var ScenarioLifecycleService $lifecycle */
        $lifecycle = app(ScenarioLifecycleService::class);
        $sc = $lifecycle->createScenario([
            'title'           => 'Tôn trọng khách tham khảo (v1)',
            'trigger_summary' => 'Khách bảo để suy nghĩ thêm.',
            'signals'         => ['suy nghĩ thêm', 'tham khảo'],
            'do_guidelines'   => 'Kết thúc nhẹ nhàng, không hỏi thêm.',
            'status'          => ScenarioStatus::Approved->value,
        ]);
        $lifecycle->updateScenario($sc, [
            'title'         => 'Bản v2 bị sửa quá dài',
            'do_guidelines' => 'Hỏi thêm 5 câu chốt đơn.',
        ]);

        // Rollback 1 chạm -> khôi phục nội dung v1 & tạo v3
        $this->withHeaders($headers)
            ->postJson("/api/v1/admin/ai-agent-studio/learning-eval/scenarios/{$sc->id}/quick-rollback", [
                'action'         => 'rollback',
                'target_version' => 1,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.title', 'Tôn trọng khách tham khảo (v1)')
            ->assertJsonPath('data.active_version_number', 3);

        // Tắt khẩn cấp -> Scenario tắt & vector bị gỡ lập tức, không còn xuất hiện trong ScenarioMatcher!
        $this->withHeaders($headers)
            ->postJson("/api/v1/admin/ai-agent-studio/learning-eval/scenarios/{$sc->id}/quick-rollback", [
                'action' => 'disable',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'disabled');

        $this->assertSame(
            0,
            AiLearningVector::query()
                ->where('entity_type', AiLearningVector::TYPE_SCENARIO)
                ->where('entity_id', $sc->id)
                ->count(),
        );

        /** @var ScenarioMatcherService $matcher */
        $matcher = app(ScenarioMatcherService::class);
        $this->assertSame([], $matcher->matchForSimulation('Khách bảo để suy nghĩ thêm ạ'));

        // 3. Chạy Artisan command kiểm chứng
        $this->artisan('ai-learning:replay-eval', ['--mode' => 'prompt_only'])
            ->assertExitCode(0);
    }

    public function test_health_diagnostics_pgvector_switchover_gate_and_resilience_when_python_and_pgvector_down(): void
    {
        $admin = $this->makeAdmin();
        $headers = $this->authHeaders($admin);

        // Giả lập Python Engine tạm tắt -> kiểm tra hệ thống báo offline êm đẹp, không crash
        Http::fake([
            '*/health' => Http::response('down', 503),
        ]);

        // 1. Kiểm thử PgvectorVectorIndexService tự fallback mượt sang DB hiện tại khi kết nối pgsql không tồn tại
        $fallback = app(DatabaseVectorIndexService::class);
        $pgDriver = new PgvectorVectorIndexService($fallback, 'non_existent_pgsql_connection', 'ai_learning_pgvectors');

        $pgDriver->upsert(
            entityType: AiLearningVector::TYPE_KNOWLEDGE_Q,
            entityId: 777,
            vector: [1.0, 0.0, 0.0, 0.0],
            contentHash: hash('sha256', 'resilience'),
            knowledgeDomain: 'chuyen_mon_tu_van',
        );

        $hits = $pgDriver->searchTopK([1.0, 0.0, 0.0, 0.0], [AiLearningVector::TYPE_KNOWLEDGE_Q], ['chuyen_mon_tu_van']);
        $this->assertCount(1, $hits);
        $this->assertSame(777, $hits[0]['entity_id']);

        // 2. Kiểm thử API chẩn đoán sức khỏe & ngưỡng chuyển đổi pgvector
        config()->set('aiagentstudio.learning.pgvector_switch_threshold', 1);
        $healthRes = $this->withHeaders($headers)->getJson('/api/v1/admin/ai-agent-studio/learning-eval/health');
        $healthRes->assertStatus(200)
            ->assertJsonPath('data.vector_index.active_driver', 'database')
            ->assertJsonPath('data.vector_index.total_vectors', 1)
            ->assertJsonPath('data.python_engine.online', false);

        // Với ngưỡng thấp 1000 (min clamp của service), 1 vector vẫn là healthy_on_current_db
        $this->assertSame('healthy_on_current_db', $healthRes->json('data.vector_index.gate_status'));

        // Tất cả 3 chốt an toàn 4 lớp đều phải đạt (passed = true)
        foreach ($healthRes->json('data.safety_checks') as $chk) {
            $this->assertTrue((bool) $chk['passed'], 'Safety check failed: ' . $chk['key']);
        }
    }
}
