<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\Contracts\VectorIndexContract;
use Modules\AiAgentStudio\Enums\CandidateRelationType;
use Modules\AiAgentStudio\Enums\CandidateStatus;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\AiAgentStudio\Models\AiKnowledgeCandidate;
use Modules\AiAgentStudio\Models\AiKnowledgeEvidence;
use Modules\AiAgentStudio\Models\AiKnowledgeVariant;
use Modules\AiAgentStudio\Models\AiLearningVector;
use Modules\AiAgentStudio\Services\Knowledge\StudioKnowledgeScorer;
use Modules\AiAgentStudio\Services\Learning\QaCandidateAnalyzerService;
use Modules\AiAgentStudio\Services\Learning\QaCandidateReviewService;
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
 * CHỨC NĂNG FILE: Feature Test cho toàn bộ Pha 1 AI Learning:
 * - Phòng chờ duyệt Q&A (`ai_knowledge_candidates`), chặn `ai_auto` tự xác minh.
 * - Chuẩn hóa đơn vị (`5 cm` = `50 mm`) & bắt chặt cờ giá động `DYNAMIC_PRICE_RISK` (22k).
 * - Phân loại 6 quan hệ (`NEW`, `DUPLICATE`, `PARAPHRASE`, `CONFLICT`), chống cộng trùng bằng chứng.
 * - Duyệt vào Kho Tri thức chuẩn, gom biến thể `ai_knowledge_variants`, Hybrid Search giữ phủ định.
 * - Quét rà soát kho cũ (chỉ đọc) & gỡ duyệt hàng loạt Q&A giá động.
 * =====================================================================
 */
class AiLearningQaPipelineTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => 'Learning Admin',
            'email'    => 'learning-admin-' . uniqid('', true) . '@example.test',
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

    public function test_scorer_keeps_vietnamese_negation_words_in_tokens(): void
    {
        $scorer = app(StudioKnowledgeScorer::class);
        $tokens = $scorer->tokenize('Decal nhựa có không bị thấm nước ko?');

        $this->assertContains('không', $tokens);
        $this->assertContains('ko', $tokens);
        $this->assertContains('có', $tokens);
        $this->assertContains('nước', $tokens);
    }

    public function test_analyzer_blocks_ai_auto_flags_deal_price_and_prevents_duplicates(): void
    {
        // Mock Embedding gateway nhẹ bằng vector quyết định để kiểm thử không cần mạng ngoài
        $this->app->instance(CoreAiEmbeddingContract::class, new class implements CoreAiEmbeddingContract
        {
            public function embed(AiEmbeddingRequest $req): AiEmbeddingResponse
            {
                $vectors = [];
                foreach ($req->texts as $t) {
                    $low = mb_strtolower($t, 'UTF-8');
                    if (str_contains($low, 'nước') || str_contains($low, 'nuoc') || str_contains($low, 'ly đá')) {
                        $vec = [0.98, 0.20, 0.0, 0.0];
                    } else {
                        $vec = [0.0, 0.0, 1.0, 0.0];
                    }
                    $vectors[] = AiEmbeddingResponse::l2Normalize($vec);
                }

                return new AiEmbeddingResponse(
                    vectors: $vectors,
                    dimensions: 4,
                    usage: new AiUsageDto(inputUnits: 10, outputUnits: 0, capability: 'embedding'),
                    providerKey: 'fake',
                    modelId: 'fake-embed-4d',
                );
            }
        });

        /** @var QaCandidateAnalyzerService $analyzer */
        $analyzer = app(QaCandidateAnalyzerService::class);
        /** @var QaCandidateReviewService $reviewer */
        $reviewer = app(QaCandidateReviewService::class);

        // 1. Phản hồi do AI tự tạo (`ai_auto`) KHÔNG được phép đưa vào phòng chờ làm bằng chứng độc lập
        $aiSkip = $analyzer->ingestCandidate([
            'question'     => 'Decal giấy chống nước không?',
            'answer'       => 'Có ạ.',
            'answer_actor' => 'ai_auto',
        ]);
        $this->assertSame('skipped_ai_self_answer', $aiSkip['action']);
        $this->assertSame(0, AiKnowledgeCandidate::query()->count());

        // 2. Giá deal riêng 22k từ nhân viên -> bị gắn cờ đỏ DYNAMIC_PRICE_RISK và KHÔNG tự vào kho chung!
        $priceRes = $analyzer->ingestCandidate([
            'question'               => 'Sản phẩm A giá bao nhiêu shop?',
            'answer'                 => 'Anh chủ giảm còn 22k cho đơn này và miễn phí thiết kế nhé.',
            'source_conversation_id' => 101,
            'source_message_ids'     => [501, 502],
            'answer_actor'           => 'staff',
        ]);
        $this->assertSame('created_candidate', $priceRes['action']);
        $this->assertTrue($priceRes['dynamic_price_risk']);
        $this->assertNotEmpty($priceRes['candidate']?->price_risk_reasons_json);
        $this->assertSame(0, AiAgentKnowledgeItem::query()->count());

        // 3. Kiến thức bền vững (tem 5 cm chống nước) -> vào phòng chờ NEW -> Admin duyệt vào Kho Tri thức chuẩn
        $cleanRes = $analyzer->ingestCandidate([
            'question'               => 'Tem nhựa 5 cm có chống nước được không?',
            'answer'                 => 'Decal nhựa PVC chống nước 100%, dán ly trà sữa thoải mái.',
            'source_conversation_id' => 102,
            'source_message_ids'     => [601, 602],
            'answer_actor'           => 'staff',
        ]);
        $this->assertSame(CandidateRelationType::New->value, $cleanRes['relation_type']);
        $this->assertFalse($cleanRes['dynamic_price_risk']);
        $this->assertStringContainsString('50 mm', (string) $cleanRes['candidate']?->normalized_question);

        $approved = $reviewer->review($cleanRes['candidate'], 'approve_new');
        $publishedId = (int) $approved['knowledge_item']?->id;
        $this->assertGreaterThan(0, $publishedId);
        $this->assertSame(1, AiAgentKnowledgeItem::query()->count());
        $this->assertGreaterThanOrEqual(1, AiLearningVector::query()->where('entity_id', $publishedId)->count());

        // 4. Box Zalo khác hỏi y hệt (đổi 5 cm -> 50mm) -> DUPLICATE: cộng bằng chứng, KHÔNG tạo thêm dòng!
        $dupRes = $analyzer->ingestCandidate([
            'question'               => 'Tem nhựa 50mm có chống nước được không?',
            'answer'                 => 'Decal nhựa PVC chống nước 100%, dán ly trà sữa thoải mái.',
            'source_conversation_id' => 103,
            'source_message_ids'     => [701, 702],
            'answer_actor'           => 'staff',
        ]);
        $this->assertSame('merged_duplicate_evidence', $dupRes['action']);
        $this->assertSame($publishedId, $dupRes['matched_knowledge_id']);
        $this->assertSame(2, AiKnowledgeEvidence::query()->where('subject_type', 'knowledge')->where('subject_id', $publishedId)->count());

        // Chạy lại đúng cùng tin nhắn 701, 702 do lịch sử cuốn chiếu -> KHÔNG tăng evidence_count
        $analyzer->ingestCandidate([
            'question'               => 'Tem nhựa 50mm có chống nước được không?',
            'answer'                 => 'Decal nhựa PVC chống nước 100%, dán ly trà sữa thoải mái.',
            'source_conversation_id' => 103,
            'source_message_ids'     => [701, 702],
            'answer_actor'           => 'staff',
        ]);
        $this->assertSame(2, AiKnowledgeEvidence::query()->where('subject_type', 'knowledge')->where('subject_id', $publishedId)->count());

        // 5. Box khác có đáp án trái ngược phủ định -> bị gắn cờ CONFLICT để kiểm duyệt
        $conflictRes = $analyzer->ingestCandidate([
            'question'               => 'Tem nhựa gặp nước có trôi không?',
            'answer'                 => 'Không chịu nước đâu ạ, gặp nước sẽ rách ngay.',
            'source_conversation_id' => 104,
            'source_message_ids'     => [801],
            'answer_actor'           => 'staff',
        ]);
        $this->assertSame(CandidateRelationType::Conflict->value, $conflictRes['relation_type']);
        $this->assertSame($publishedId, $conflictRes['matched_knowledge_id']);

        // 6. Box khác hỏi khác cách ("Dán ly đá lạnh có bong không?") -> gom làm biến thể vào cùng 1 ID chuẩn!
        $variantCand = $analyzer->ingestCandidate([
            'question'               => 'Dán ly đá lạnh nước ngưng tụ có bền không?',
            'answer'                 => 'Decal nhựa PVC chống nước 100%, dán ly trà sữa rất bền.',
            'source_conversation_id' => 105,
            'source_message_ids'     => [901],
            'answer_actor'           => 'staff',
        ]);
        $this->assertNotNull($variantCand['candidate']);
        $reviewer->review($variantCand['candidate'], 'merge_variant', [
            'target_knowledge_id' => $publishedId,
        ]);

        // Vẫn chỉ có 1 dòng trong Kho Tri thức chung, kèm 1 biến thể và tìm Hybrid Search ra ngay!
        $this->assertSame(1, AiAgentKnowledgeItem::query()->count());
        $this->assertSame(1, AiKnowledgeVariant::query()->where('knowledge_item_id', $publishedId)->count());

        /** @var StudioKnowledgeRepositoryContract $repo */
        $repo = app(StudioKnowledgeRepositoryContract::class);
        $found = $repo->searchForDomains('dán ly đá lạnh', ['chuyen_mon_tu_van'], ['qa'], 5);
        $this->assertNotEmpty($found);
        $this->assertSame($publishedId, (int) $found[0]['id']);
    }

    public function test_http_endpoints_list_review_audit_legacy_and_bulk_unapprove(): void
    {
        $admin = $this->makeAdmin();
        $headers = $this->authHeaders($admin);

        // Seed 3 mục cũ trong Kho Tri thức (2 mục trùng 5cm == 50mm, 1 mục chứa giá động 250k)
        $k1 = AiAgentKnowledgeItem::query()->create([
            'knowledge_domain'  => 'chuyen_mon_tu_van',
            'knowledge_type'    => 'qa',
            'source_type'       => 'manual',
            'title_or_question' => 'Tem tròn 5 cm chống nước không?',
            'content_or_answer' => 'Có chống nước 100%.',
            'is_approved'       => true,
        ]);
        $k2 = AiAgentKnowledgeItem::query()->create([
            'knowledge_domain'  => 'chuyen_mon_tu_van',
            'knowledge_type'    => 'qa',
            'source_type'       => 'manual',
            'title_or_question' => 'Tem tròn 50mm chống nước không?',
            'content_or_answer' => 'Chống nước tốt.',
            'is_approved'       => true,
        ]);
        $kPrice = AiAgentKnowledgeItem::query()->create([
            'knowledge_domain'  => 'chuyen_mon_tu_van',
            'knowledge_type'    => 'qa',
            'source_type'       => 'owner_shadow',
            'title_or_question' => '500 tem giá bao nhiêu?',
            'content_or_answer' => '500 tem giá 250k anh giảm còn 200k nhé.',
            'is_approved'       => true,
        ]);

        // 1. Quét rà soát kho cũ (chỉ đọc)
        $auditRes = $this->withHeaders($headers)->postJson('/api/v1/admin/ai-agent-studio/knowledge-candidates/audit-legacy');
        $auditRes->assertStatus(200)
            ->assertJsonPath('data.total_scanned', 3);
        $this->assertNotEmpty($auditRes->json('data.duplicate_pairs'));
        $priceRiskIds = array_map(static fn (array $r): int => (int) $r['item']['id'], $auditRes->json('data.price_risk_items'));
        $this->assertContains((int) $kPrice->id, $priceRiskIds);

        // 2. Gỡ duyệt hàng loạt mục giá động
        $this->withHeaders($headers)->postJson('/api/v1/admin/ai-agent-studio/knowledge-candidates/bulk-unapprove-legacy', [
            'ids' => [(int) $kPrice->id],
        ])->assertStatus(200)->assertJsonPath('data.unapproved_count', 1);
        $this->assertFalse((bool) $kPrice->fresh()->is_approved);

        // 3. Ingest ứng viên mới + liệt kê + duyệt qua HTTP API
        $ingestRes = $this->withHeaders($headers)->postJson('/api/v1/admin/ai-agent-studio/knowledge-candidates/ingest', [
            'question' => 'Thời gian in decal tiêu chuẩn mất bao lâu?',
            'answer'   => 'Thông thường hoàn thiện trong 1 đến 2 ngày làm việc sau khi duyệt mẫu.',
        ]);
        $ingestRes->assertStatus(200)
            ->assertJsonPath('data.action', 'created_candidate')
            ->assertJsonPath('data.dynamic_price_risk', false);
        $candId = (int) $ingestRes->json('data.candidate.id');

        $this->withHeaders($headers)->getJson('/api/v1/admin/ai-agent-studio/knowledge-candidates?status=pending')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.pending_total', 1);

        $this->withHeaders($headers)->postJson("/api/v1/admin/ai-agent-studio/knowledge-candidates/{$candId}/review", [
            'action' => 'approve_new',
        ])->assertStatus(200)
            ->assertJsonPath('data.candidate.status', CandidateStatus::Approved->value);

        $this->assertSame(4, AiAgentKnowledgeItem::query()->count());
        $this->assertNotNull($k1);
        $this->assertNotNull($k2);
    }
}
