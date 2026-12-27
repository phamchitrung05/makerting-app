<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Modules\AiAgentStudio\Contracts\ScenarioMatcherContract;
use Modules\AiAgentStudio\Enums\EpisodeStatus;
use Modules\AiAgentStudio\Enums\ScenarioStatus;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\AiAgentStudio\Models\AiClusterMember;
use Modules\AiAgentStudio\Models\AiClusterRun;
use Modules\AiAgentStudio\Models\AiLearningEpisode;
use Modules\AiAgentStudio\Models\AiLearningVector;
use Modules\AiAgentStudio\Models\AiScenario;
use Modules\AiAgentStudio\Services\Learning\EpisodeIngestionService;
use Modules\AiAgentStudio\Services\Learning\ScenarioDiscoveryService;
use Modules\AiAgentStudio\Services\Learning\ScenarioLifecycleService;
use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\CoreAi\DTOs\AiEmbeddingRequest;
use Modules\CoreAi\DTOs\AiEmbeddingResponse;
use Modules\CoreAi\DTOs\AiUsageDto;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature Test cho toàn bộ Pha 2 AI Learning (Tình huống):
 * - Trích xuất & nạp Episode ẩn danh PII, chống lặp `episode_hash` và
 *   Zero Data Leakage (vector chỉ mã hóa bối cảnh trước quyết định).
 * - Khám phá cụm HDBSCAN qua Python Engine, lưu `AiClusterRun` / `AiClusterMember`,
 *   lọc ngưỡng `min_distinct_boxes`, không tự ghi đè Scenario đã duyệt và
 *   tách biệt hoàn toàn khỏi bảng Q&A `ai_agent_knowledge_items`.
 * - Bộ khớp `ScenarioMatcherService`: chỉ chạy khi `scenarios_enabled = true`,
 *   tôn trọng binding theo Agent, lọc điều kiện loại trừ, tối đa 2 gợi ý mềm.
 * - Vòng đời HTTP API (CRUD, duyệt, tắt, versioning & rollback) + lệnh Artisan.
 * =====================================================================
 */
class AiLearningScenarioPipelineTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => 'Scenario Admin',
            'email'    => 'scenario-admin-' . uniqid('', true) . '@example.test',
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

    /**
     * Cài đặt fake Embedding gateway có ghi log tất cả chuỗi được đưa vào embed
     * để kiểm chứng nguyên tắc Zero Data Leakage.
     *
     * @param  list<string>  $capturedTexts
     */
    private function bindDeterministicEmbedding(array &$capturedTexts): void
    {
        $this->app->instance(CoreAiEmbeddingContract::class, new class($capturedTexts) implements CoreAiEmbeddingContract
        {
            /** @param list<string> $captured */
            public function __construct(private array &$captured) {}

            public function embed(AiEmbeddingRequest $req): AiEmbeddingResponse
            {
                $vectors = [];
                foreach ($req->texts as $t) {
                    $this->captured[] = $t;
                    $low = mb_strtolower($t, 'UTF-8');
                    if (str_contains($low, 'gấp') || str_contains($low, 'giao liền') || str_contains($low, 'hôm nay')) {
                        $vec = [0.98, 0.15, 0.0, 0.0];
                    } elseif (str_contains($low, 'phàn nàn') || str_contains($low, 'lệch màu')) {
                        $vec = [0.0, 0.98, 0.15, 0.0];
                    } else {
                        $vec = [0.0, 0.0, 0.1, 0.99];
                    }
                    $vectors[] = AiEmbeddingResponse::l2Normalize($vec);
                }

                return new AiEmbeddingResponse(
                    vectors: $vectors,
                    dimensions: 4,
                    usage: new AiUsageDto(inputUnits: 12, outputUnits: 0, capability: 'embedding'),
                    providerKey: 'fake',
                    modelId: 'fake-embed-4d',
                );
            }
        });
    }

    public function test_episode_ingestion_anonymizes_pii_deduplicates_and_embeds_only_pre_decision_context(): void
    {
        $capturedEmbedTexts = [];
        $this->bindDeterministicEmbedding($capturedEmbedTexts);

        /** @var EpisodeIngestionService $ingestion */
        $ingestion = app(EpisodeIngestionService::class);

        $first = $ingestion->ingestEpisode([
            'knowledge_domain'       => 'chuyen_mon_tu_van',
            'conversation_id'        => 301,
            'source_message_ids'     => [1001, 1002],
            'context_before'         => 'Khách 0912345678 (test@shop.vn) nhắn cần in gấp 500 tem tròn lấy trong hôm nay.',
            'signals'                => ['khách cần gấp', 'lấy trong ngày'],
            'observed_action'        => 'SECRET_OBSERVED_ACTION_DO_NOT_EMBED',
            'staff_response_excerpt' => 'SECRET_STAFF_EXCERPT_DO_NOT_EMBED',
            'outcome'                => 'positive',
            'actor_type'             => 'staff',
            'was_staff_corrected'    => false,
        ]);

        $this->assertSame('created_episode', $first['action']);
        $ep = $first['episode'];
        $this->assertNotNull($ep);
        $this->assertStringNotContainsString('0912345678', $ep->context_before);
        $this->assertStringNotContainsString('test@shop.vn', $ep->context_before);

        // Kiểm chứng Zero Data Leakage: văn bản đi qua Embedding tuyệt đối không chứa observed_action / excerpt / outcome
        $this->assertNotEmpty($capturedEmbedTexts);
        $embeddedText = implode("\n", $capturedEmbedTexts);
        $this->assertStringContainsString('in gấp 500 tem tròn', $embeddedText);
        $this->assertStringContainsString('khách cần gấp', $embeddedText);
        $this->assertStringNotContainsString('SECRET_OBSERVED_ACTION_DO_NOT_EMBED', $embeddedText);
        $this->assertStringNotContainsString('SECRET_STAFF_EXCERPT_DO_NOT_EMBED', $embeddedText);

        // Vector nhận diện đã được lưu vào bảng ai_learning_vectors với entity_type = episode
        $this->assertSame(
            1,
            AiLearningVector::query()
                ->where('entity_type', AiLearningVector::TYPE_EPISODE)
                ->where('entity_id', $ep->id)
                ->count(),
        );

        // Chạy lại cửa sổ cuốn chiếu trùng bối cảnh -> chỉ gộp message ID & đánh dấu staff_corrected, không nhân bản
        $dup = $ingestion->ingestEpisode([
            'knowledge_domain'    => 'chuyen_mon_tu_van',
            'conversation_id'     => 301,
            'source_message_ids'  => [1002, 1003],
            'context_before'      => 'Khách 0912345678 (test@shop.vn) nhắn cần in gấp 500 tem tròn lấy trong hôm nay.',
            'signals'             => ['khách cần gấp'],
            'was_staff_corrected' => true,
            'outcome'             => 'positive',
        ]);

        $this->assertSame('updated_existing', $dup['action']);
        $this->assertSame(1, AiLearningEpisode::query()->count());
        $this->assertTrue((bool) $dup['episode']?->was_staff_corrected);
        $this->assertEqualsCanonicalizing([1001, 1002, 1003], $dup['episode']?->source_message_ids_json);
    }

    public function test_scenario_discovery_runs_hdbscan_respects_distinct_boxes_and_never_overwrites_approved(): void
    {
        $captured = [];
        $this->bindDeterministicEmbedding($captured);

        /** @var ScenarioLifecycleService $lifecycle */
        $lifecycle = app(ScenarioLifecycleService::class);
        /** @var EpisodeIngestionService $ingestion */
        $ingestion = app(EpisodeIngestionService::class);

        // Tạo sẵn 1 Scenario đã duyệt để xác nhận chạy discovery tuyệt đối không đè lên nó
        $existingApproved = $lifecycle->createScenario([
            'title'           => 'Kịch bản đã duyệt chuẩn',
            'trigger_summary' => 'Khách hỏi tiến độ đơn hàng đang in.',
            'do_guidelines'   => 'Kiểm tra mã đơn và báo giờ giao dự kiến rõ ràng.',
            'status'          => ScenarioStatus::Approved->value,
        ]);

        // Nạp 5 Episode thuộc 4 box khác nhau + 1 nhiễu
        $epIds = [];
        foreach ([401, 402, 403] as $convId) {
            $res = $ingestion->ingestEpisode([
                'conversation_id'        => $convId,
                'context_before'         => "Khách box {$convId} cần in gấp tem decal để kịp giao liền hôm nay.",
                'signals'                => ['khách cần gấp', 'hôm nay'],
                'observed_action'        => 'Hỏi kích thước + file in sẵn trước khi chốt mốc giờ giao.',
                'staff_response_excerpt' => 'Anh gửi giúp em kích thước và file sẵn để xưởng ưu tiên ca in gấp ạ.',
                'outcome'                => 'positive',
                'was_staff_corrected'    => $convId === 402,
            ]);
            $epIds[] = (int) $res['episode']->id;
        }
        $singleBoxEp = $ingestion->ingestEpisode([
            'conversation_id' => 404,
            'context_before'  => 'Khách box 404 phàn nàn màu tem bị lệch nhẹ so với màn hình điện thoại.',
            'signals'         => ['phàn nàn', 'lệch màu'],
            'observed_action' => 'Xin ảnh thực tế dưới ánh sáng tự nhiên và kiểm tra file in.',
            'outcome'         => 'neutral',
        ])['episode'];
        $noiseEp = $ingestion->ingestEpisode([
            'conversation_id' => 405,
            'context_before'  => 'Khách nhắn một câu hỏi vu vơ không thuộc nhóm nào.',
            'signals'         => ['khác'],
            'observed_action' => 'Hỏi lại nhu cầu cụ thể.',
            'outcome'         => 'unknown',
        ])['episode'];

        // Fake Python Engine `/api/learning/cluster` qua Http::fake để test không phụ thuộc tiến trình Python đang chạy
        Http::fake([
            '*/api/learning/cluster' => Http::response([
                'algorithm' => 'hdbscan',
                'clusters'  => [
                    [
                        'cluster_label'               => 0,
                        'size'                        => count($epIds),
                        'distinct_conversation_count' => 3,
                        'representative_episode_ids'  => $epIds,
                    ],
                    [
                        'cluster_label'               => 1,
                        'size'                        => 1,
                        'distinct_conversation_count' => 1,
                        'representative_episode_ids'  => [(int) $singleBoxEp->id],
                    ],
                ],
                'members' => [
                    ['episode_id' => $epIds[0], 'cluster_label' => 0, 'is_noise' => false, 'membership_prob' => 0.95, 'is_representative' => true, 'representative_role' => 'centroid'],
                    ['episode_id' => $epIds[1], 'cluster_label' => 0, 'is_noise' => false, 'membership_prob' => 0.91, 'is_representative' => true, 'representative_role' => 'staff_corrected'],
                    ['episode_id' => $epIds[2], 'cluster_label' => 0, 'is_noise' => false, 'membership_prob' => 0.88, 'is_representative' => true, 'representative_role' => 'boundary'],
                    ['episode_id' => (int) $singleBoxEp->id, 'cluster_label' => 1, 'is_noise' => false, 'membership_prob' => 0.80, 'is_representative' => true, 'representative_role' => 'centroid'],
                    ['episode_id' => (int) $noiseEp->id, 'cluster_label' => -1, 'is_noise' => true, 'membership_prob' => 0.0, 'is_representative' => false, 'representative_role' => null],
                ],
                'noise_count' => 1,
                'elapsed_ms'  => 4.2,
            ], 200),
            '*/api/learning/normalize' => Http::response([
                'items' => [
                    [
                        'normalized_question' => '',
                        'normalized_answer'   => '',
                        'dynamic_price_risk'  => false,
                        'price_risk_reasons'  => [],
                    ],
                ],
            ], 200),
        ]);

        /** @var ScenarioDiscoveryService $discovery */
        $discovery = app(ScenarioDiscoveryService::class);
        $result = $discovery->discover([
            'knowledge_domain'   => 'chuyen_mon_tu_van',
            'min_cluster_size'   => 3,
            'min_distinct_boxes' => 3,
        ]);

        // Chỉ cụm 0 đạt >= 3 box độc lập nên tạo đúng 1 Scenario nháp
        $this->assertCount(1, $result['scenarios']);
        $draft = $result['scenarios'][0];
        $this->assertSame(ScenarioStatus::Draft, $draft->status);
        $this->assertSame(3, $draft->distinct_box_count);
        $this->assertSame(1, $draft->versions()->count());

        // Kiểm chứng lưu dấu vết ClusterRun & ClusterMember đầy đủ
        $this->assertSame(1, AiClusterRun::query()->count());
        $this->assertSame(5, AiClusterMember::query()->count());
        $this->assertSame(
            3,
            AiLearningEpisode::query()
                ->where('assigned_scenario_id', $draft->id)
                ->where('status', EpisodeStatus::Clustered->value)
                ->count(),
        );

        // Tuyệt đối KHÔNG ghi đè Scenario đã duyệt và KHÔNG đổ sang bảng Q&A chung
        $this->assertSame('Kịch bản đã duyệt chuẩn', $existingApproved->fresh()->title);
        $this->assertSame(ScenarioStatus::Approved, $existingApproved->fresh()->status);
        $this->assertSame(0, AiAgentKnowledgeItem::query()->count());
    }

    public function test_scenario_matcher_respects_opt_in_binding_exclusions_cap_and_prompt_hierarchy(): void
    {
        $captured = [];
        $this->bindDeterministicEmbedding($captured);

        $agentOff = AiAgent::query()->create([
            'code'                           => 'agent_off',
            'name'                           => 'Agent Tắt Scenario',
            'module_scope'                   => 'omni_inbox',
            'system_prompt'                  => 'Tư vấn viên.',
            'allowed_knowledge_domains_json' => ['chuyen_mon_tu_van'],
            'is_active'                      => true,
            'scenarios_enabled'              => false,
        ]);

        $agentOn = AiAgent::query()->create([
            'code'                           => 'agent_on',
            'name'                           => 'Agent Bật Scenario',
            'module_scope'                   => 'omni_inbox',
            'system_prompt'                  => 'Tư vấn viên.',
            'allowed_knowledge_domains_json' => ['chuyen_mon_tu_van'],
            'is_active'                      => true,
            'scenarios_enabled'              => true,
        ]);

        /** @var ScenarioLifecycleService $lifecycle */
        $lifecycle = app(ScenarioLifecycleService::class);

        // 1. Scenario chỉ gắn cho Agent Off -> Agent On không được thấy
        $lifecycle->createScenario([
            'title'           => 'Riêng cho Agent Off',
            'trigger_summary' => 'Khách cần in gấp lấy trong hôm nay.',
            'signals'         => ['cần gấp', 'hôm nay'],
            'do_guidelines'   => 'Chỉ dành cho Agent Off.',
            'status'          => ScenarioStatus::Approved->value,
            'agent_ids'       => [(int) $agentOff->id],
        ]);

        // 2. Scenario nháp -> KHÔNG bao giờ được khớp lúc runtime
        $lifecycle->createScenario([
            'title'           => 'Nháp chưa duyệt',
            'trigger_summary' => 'Khách cần in gấp lấy trong hôm nay.',
            'signals'         => ['cần gấp', 'hôm nay'],
            'do_guidelines'   => 'Không được xuất hiện.',
            'status'          => ScenarioStatus::Draft->value,
        ]);

        // 3. Scenario đã duyệt gắn cho Agent On nhưng có điều kiện loại trừ "đã cọc"
        $scWithExclusion = $lifecycle->createScenario([
            'title'           => 'Xử lý đơn in gấp chưa chốt',
            'trigger_summary' => 'Khách giục in gấp giao liền hôm nay trước khi chốt file.',
            'signals'         => ['in gấp', 'giao liền', 'hôm nay'],
            'exclusions'      => ['đã cọc'],
            'do_guidelines'   => 'Xin ngay kích thước và kiểm tra xem khách đã có file thiết kế sẵn chưa.',
            'dont_guidelines' => 'Không hứa giờ giao cứng khi chưa xem file in.',
            'status'          => ScenarioStatus::Approved->value,
            'agent_ids'       => [(int) $agentOn->id],
        ]);

        // 4 & 5. Thêm 2 Scenario global đã duyệt nữa để kiểm chứng giới hạn tối đa 2 gợi ý
        $lifecycle->createScenario([
            'title'           => 'Trấn an khách cần gấp #1',
            'trigger_summary' => 'Khách hối lấy gấp hôm nay vì sắp khai trương.',
            'signals'         => ['in gấp', 'hôm nay'],
            'do_guidelines'   => 'Báo rõ quy trình ưu tiên in nhanh của xưởng.',
            'status'          => ScenarioStatus::Approved->value,
        ]);
        $lifecycle->createScenario([
            'title'           => 'Trấn an khách cần gấp #2',
            'trigger_summary' => 'Khách cần gấp trong hôm nay và lo trễ hẹn.',
            'signals'         => ['in gấp', 'hôm nay'],
            'do_guidelines'   => 'Chủ động hỏi thời điểm trễ nhất khách cần nhận hàng.',
            'status'          => ScenarioStatus::Approved->value,
        ]);

        /** @var ScenarioMatcherContract $matcher */
        $matcher = app(ScenarioMatcherContract::class);

        // Agent tắt scenarios_enabled -> luôn trả rỗng
        $this->assertSame([], $matcher->matchForAgent((int) $agentOff->id, 'Em cần in gấp giao liền hôm nay ạ'));

        // Agent bật scenarios_enabled -> tối đa 2 Scenario, không có nháp và không có cái riêng của Agent Off
        $matched = $matcher->matchForAgent((int) $agentOn->id, 'Em cần in gấp giao liền hôm nay ạ', ['chuyen_mon_tu_van'], 5);
        $this->assertCount(2, $matched);
        $titles = array_column($matched, 'title');
        $this->assertNotContains('Nháp chưa duyệt', $titles);
        $this->assertNotContains('Riêng cho Agent Off', $titles);

        // Khi ngữ cảnh rơi vào điều kiện loại trừ "đã cọc" -> Scenario có exclusion bị loại bỏ
        $matchedExcluded = $matcher->matchForAgent((int) $agentOn->id, 'Em đã cọc rồi, cần in gấp giao liền hôm nay ạ');
        $excludedIds = array_column($matchedExcluded, 'id');
        $this->assertNotContains((int) $scWithExclusion->id, $excludedIds);

        // Format prompt phải có rõ phân tầng ưu tiên (không ghi đè Skill / Product / thỏa thuận riêng)
        $section = $matcher->formatPromptSection($matched);
        $this->assertNotNull($section);
        $this->assertStringContainsString('KINH NGHIỆM ỨNG XỬ THEO TÌNH HUỐNG', $section);
        $this->assertStringContainsString('TUYỆT ĐỐI KHÔNG ghi đè quy định của Skill', $section);
    }

    public function test_http_scenario_crud_approve_versioning_rollback_and_artisan_command(): void
    {
        $admin = $this->makeAdmin();
        $headers = $this->authHeaders($admin);

        // 1. Tạo mới Scenario nháp qua HTTP
        $createRes = $this->withHeaders($headers)->postJson('/api/v1/admin/ai-agent-studio/scenarios', [
            'title'           => 'Khách chê giá cao hơn chỗ cũ',
            'trigger_summary' => 'Khách so sánh giá decal với xưởng cũ và chần chừ chưa đặt.',
            'signals'         => ['giá cao', 'chỗ cũ rẻ hơn'],
            'exclusions'      => ['đơn sỉ trên 1000 tờ'],
            'do_guidelines'   => 'Giải thích chất liệu mực in sắc nét và hỗ trợ bế chuẩn form, sau đó gợi ý số lượng tối ưu tờ.',
            'dont_guidelines' => 'Không tự ý hạ giá niêm yết hoặc chê bai đối thủ.',
        ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.active_version_number', 1);
        $scenarioId = (int) $createRes->json('data.id');

        // 2. Cập nhật -> sinh Version 2
        $updateRes = $this->withHeaders($headers)->patchJson("/api/v1/admin/ai-agent-studio/scenarios/{$scenarioId}", [
            'title'           => 'Khách so sánh giá với nơi khác (v2)',
            'trigger_summary' => 'Khách bảo chỗ khác báo rẻ hơn.',
            'do_guidelines'   => 'Hỏi kỹ quy cách chất liệu khách so sánh rồi mời xem bảng giá chuẩn.',
            'change_note'     => 'Chỉnh giọng điệu mềm hơn',
        ]);
        $updateRes->assertStatus(200)
            ->assertJsonPath('data.active_version_number', 2)
            ->assertJsonPath('data.title', 'Khách so sánh giá với nơi khác (v2)');

        // 3. Duyệt & tắt
        $this->withHeaders($headers)
            ->postJson("/api/v1/admin/ai-agent-studio/scenarios/{$scenarioId}/approve")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'approved');

        // 4. Rollback về Version 1 -> khôi phục nội dung v1 và tạo lịch sử Version 3
        $rollbackRes = $this->withHeaders($headers)
            ->postJson("/api/v1/admin/ai-agent-studio/scenarios/{$scenarioId}/rollback/1");
        $rollbackRes->assertStatus(200)
            ->assertJsonPath('data.active_version_number', 3)
            ->assertJsonPath('data.title', 'Khách chê giá cao hơn chỗ cũ');

        // 5. Danh sách HTTP trả summary & agents
        $this->withHeaders($headers)
            ->getJson('/api/v1/admin/ai-agent-studio/scenarios')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.approved', 1);

        // 6. Tạm tắt & xóa
        $this->withHeaders($headers)
            ->postJson("/api/v1/admin/ai-agent-studio/scenarios/{$scenarioId}/disable")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'disabled');

        $this->withHeaders($headers)
            ->deleteJson("/api/v1/admin/ai-agent-studio/scenarios/{$scenarioId}")
            ->assertStatus(200);
        $this->assertSame(0, AiScenario::query()->count());

        // 7. Chạy Artisan command khám phá tình huống (chưa có episode -> skipped an toàn, exit 0)
        $this->artisan('ai-learning:discover-scenarios', ['--min-cluster' => 3, '--min-boxes' => 3])
            ->assertExitCode(0);
    }
}
