<?php

namespace Modules\VisualStyle\Tests\Feature;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\CoreAi\DTOs\AiEmbeddingRequest;
use Modules\CoreAi\DTOs\AiEmbeddingResponse;
use Modules\CoreAi\DTOs\AiUsageDto;
use Modules\Identity\Models\User;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Models\MediaAssetUsage;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Jobs\SyncVisualReferenceVectorJob;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyleEmbedding;
use Modules\VisualStyle\Services\Dna\VisualStyleDnaV2SchemaService;
use Modules\VisualStyle\Services\Dna\VisualStyleV2AnalyzerService;
use Modules\VisualStyle\Services\Embedding\VisualContentScrubber;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingTextBuilder;
use Modules\VisualStyle\Services\Ingredients\ApprovedDesignIngestionService;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientAutoDescribeService;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchScorer;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchService;
use Modules\VisualStyle\Services\Matching\VisualIngredientMatcherService;
use Modules\VisualStyle\Services\VisualReferenceService;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use Normalizer;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test Task 1.1a & 1.1b — Bộ lọc dùng chung
 * `VisualContentScrubber`, cột `search_description` & `indexed_at`,
 * API `PATCH /ingredients/{reference}`, `SyncVisualReferenceVectorJob`,
 * tự sinh mô tả/thẻ tiếng Việt sạch (`VisualIngredientAutoDescribeService`)
 * và đồng bộ vector tự động sau khi giải mã 8 DNA (`analyzeReferenceV2`).
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_*(): kiểm tra tìm kiếm, lọc nội dung, mô tả, thẻ và vector.
 * - authHeaders(), makeAsset(), makeReference(): tạo dữ liệu thử.
 * - sampleOnePixelPngAttachment(), sampleV2DnaPayload(): tạo ảnh và DNA mẫu.
 * - bindDeterministicEmbeddingGateway(), bindFakeVisionAndPythonPipeline(): giả lập dịch vụ ngoài.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ảnh, DNA và phản hồi giả lập.
 * - OUTPUT: Xác nhận dữ liệu tìm kiếm và hành vi đồng bộ.
 * =====================================================================
 */
class VisualStyleSemanticIngredientsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Tạo user có danh sách quyền yêu cầu và trả header Bearer token.
     * INPUT : list<string> $permissions. OUTPUT: array<string, string>. SIDE EFFECT: ghi DB user/token.
     *
     * @param  list<string>  $permissions
     * @return array<string, string>
     */
    private function authHeaders(array $permissions = ['visual.style.view', 'visual.style.create', 'visual.style.manage']): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => 'Visual Semantic Tester',
            'email'    => 'visual-sem-' . uniqid('', true) . '@example.test',
            'password' => Hash::make('secret123'),
        ]);

        foreach (['visual.style.view', 'visual.style.create', 'visual.style.manage'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
        foreach ($permissions as $granted) {
            $user->givePermissionTo($granted);
        }

        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    /**
     * CHỨC NĂNG: Tạo bản ghi `MediaAsset` mẫu cho chất liệu trong test.
     * INPUT : string $title. OUTPUT: MediaAsset. SIDE EFFECT: ghi DB `media_assets`.
     */
    private function makeAsset(string $title = 'Ingredient Asset'): MediaAsset
    {
        return MediaAsset::query()->create([
            'kind'            => MediaAsset::KIND_IMAGE,
            'visibility'      => MediaAsset::VISIBILITY_PUBLIC,
            'folder'          => 'visual-styles',
            'title'           => $title,
            'checksum_sha256' => hash('sha256', uniqid($title, true)),
        ]);
    }

    /**
     * CHỨC NĂNG: Tạo nhanh 1 `VisualReference` kèm tùy chọn phân tích 8 DNA không stale.
     * INPUT : array<string, mixed> $attributes, ?array<string, mixed> $exclusions, ?array<string, mixed> $rawDnaExclusions.
     * OUTPUT: VisualReference. SIDE EFFECT: ghi DB `visual_references` (& `visual_reference_analyses`).
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|null  $exclusions
     * @param  array<string, mixed>|null  $rawDnaExclusions
     */
    private function makeReference(
        array $attributes = [],
        ?array $exclusions = null,
        ?array $rawDnaExclusions = null,
        bool $withAnalysis = true,
    ): VisualReference {
        $asset = $this->makeAsset((string) ($attributes['title'] ?? 'Sample Ingredient'));

        $reference = VisualReference::query()->create(array_merge([
            'media_asset_id'      => $asset->id,
            'title'               => 'Họa tiết lá màu nước',
            'ingredient_category' => VisualIngredientCategory::DecorationMotif->value,
            'source_type'         => VisualReferenceSource::Upload->value,
            'usage_scope'         => VisualReferenceUsageScope::LibraryShared->value,
            'allow_image_gen_ref' => true,
            'status'              => VisualReference::STATUS_READY,
        ], $attributes));

        if ($withAnalysis) {
            VisualReferenceAnalysis::query()->create([
                'visual_reference_id'     => $reference->id,
                'reference_revision'      => (int) $reference->revision,
                'raw_dna_json'            => [
                    'illustration'       => ['medium' => 'watercolor', 'outline_style' => 'ink_line'],
                    'color_mood'         => ['temperature' => 'warm'],
                    'style_summary'      => 'Họa tiết vẽ tay màu nước ấm áp',
                    'content_exclusions' => $rawDnaExclusions ?? [],
                ],
                'content_exclusions_json' => $exclusions ?? [],
                'is_stale'                => false,
            ]);
        }

        return $reference->fresh(['mediaAsset', 'latestAnalysis']);
    }

    /**
     * CHỨC NĂNG: Giả lập `CoreAiEmbeddingContract` trả vector xác định và đếm số lần gọi.
     * INPUT : ?int &$callCount. OUTPUT: void. SIDE EFFECT: bind instance vào container.
     */
    private function bindDeterministicEmbeddingGateway(?int &$callCount): void
    {
        $callCount = 0;

        $this->app->instance(CoreAiEmbeddingContract::class, new class($callCount) implements CoreAiEmbeddingContract
        {
            public function __construct(private int &$calls) {}

            public function embed(AiEmbeddingRequest $req): AiEmbeddingResponse
            {
                $this->calls++;
                $vectors = [];
                foreach ($req->texts as $text) {
                    $len = max(1, mb_strlen($text, 'UTF-8'));
                    $v = [0.6, 0.5, 0.4, min(0.99, $len / 1000)];
                    $norm = sqrt(array_sum(array_map(static fn (float $x): float => $x * $x, $v)));
                    $vectors[] = array_map(static fn (float $x): float => $x / $norm, $v);
                }

                return new AiEmbeddingResponse(
                    vectors: $vectors,
                    dimensions: 4,
                    usage: new AiUsageDto(inputUnits: 12),
                    providerKey: 'gemini',
                    modelId: 'gemini-embedding-001',
                    latencyMs: 8,
                );
            }
        });
        $this->app->forgetInstance(VisualStyleEmbeddingService::class);
    }

    /**
     * CHỨC NĂNG: Kiểm thử `VisualContentScrubber`: ranh giới từ, Unicode tổ hợp (NFD),
     *            SĐT/email/URL, cụm dài trước cụm ngắn và ủy quyền từ `VisualStyleEmbeddingTextBuilder`.
     */
    public function test_scrubber_handles_word_boundaries_unicode_nfd_pii_and_longest_first(): void
    {
        $scrubber = new VisualContentScrubber();

        // 1. Ranh giới từ: loại "An" mất ở "Quán An", nhưng giữ nguyên "Anh", "Lan", "an2".
        $boundaryResult = $scrubber->scrub('Quán An mời Anh và Lan dùng an2 mỗi sáng', ['An']);
        $this->assertSame('Quán mời Anh và Lan dùng an2 mỗi sáng', $boundaryResult);

        // 2. Dạng Unicode tổ hợp (NFD): "Chu\u{0301}t" phải bị xóa khi exclusion là "Chút" (NFC).
        if (class_exists(Normalizer::class)) {
            $nfdText = "Phong cách mộc của Chu\u{0301}t Coffee nhẹ nhàng";
            $nfdScrubbed = $scrubber->scrubWithExclusions($nfdText, [
                'brand_names' => ['Chút'],
            ]);
            $this->assertSame('Phong cách mộc của Coffee nhẹ nhàng', $nfdScrubbed);

            $reverseScrubbed = $scrubber->scrubWithExclusions('Tem nhãn Chút tối giản', [
                'brand_names' => ["Chu\u{0301}t"],
            ]);
            $this->assertSame('Tem nhãn tối giản', $reverseScrubbed);
        }

        // 3. SĐT, email và URL bị xóa sạch.
        $piiText = 'Liên hệ 0909 123 456 hoặc +84 912.345.678, email sales@tiemmo.vn, xem https://tiemmo.vn/menu và www.tiemmo.vn nhé';
        $piiResult = $scrubber->scrub($piiText, []);
        $this->assertStringNotContainsString('0909', $piiResult);
        $this->assertStringNotContainsString('912', $piiResult);
        $this->assertStringNotContainsString('sales@tiemmo.vn', $piiResult);
        $this->assertStringNotContainsString('tiemmo.vn', $piiResult);

        // 4. Cụm dài trước cụm ngắn + bỏ cụm < 2 ký tự + khử trùng không phân biệt hoa thường.
        $terms = $scrubber->collectTerms(
            ['brand_names' => ['A', 'An', 'Quán Cà Phê An', 'an']],
            ['product_names' => ['Cà Phê An']],
        );
        $this->assertSame(['Quán Cà Phê An', 'Cà Phê An', 'An'], $terms);

        $longestFirstResult = $scrubber->scrub('Tem vẽ tay của Quán Cà Phê An tông kem ấm', $terms);
        $this->assertSame('Tem vẽ tay của tông kem ấm', $longestFirstResult);

        // 5. VisualStyleEmbeddingTextBuilder có thể khởi tạo không tham số và ủy quyền `scrubWithExclusions`.
        $builder = new VisualStyleEmbeddingTextBuilder();
        $delegated = $builder->scrubWithExclusions('Bố cục Quán An cho Anh hotline 0909123456', [
            'brand_names' => ['An'],
        ]);
        $this->assertSame('Bố cục Quán cho Anh hotline', $delegated);
    }

    /**
     * CHỨC NĂNG: PATCH `search_description` có tên thương hiệu + SĐT -> DB & response sạch,
     *            đặt `indexed_at = null`, dispatch đúng 1 job và không gọi embedding trong HTTP request.
     */
    public function test_patch_ingredient_scrubs_search_description_dispatches_one_job_and_never_embeds_inline(): void
    {
        Queue::fake();
        $embeddingCalls = 0;
        $this->bindDeterministicEmbeddingGateway($embeddingCalls);

        $ref = $this->makeReference(
            attributes: ['indexed_at' => now()->subHour()],
            exclusions: [
                'brand_names' => ['Tiệm Bánh Mỡ'],
                'contact_info' => ['0909 123 456'],
            ],
            rawDnaExclusions: [
                'product_names' => ['Bánh Dâu Tươi'],
            ],
        );

        $headers = $this->authHeaders();
        $res = $this->withHeaders($headers)
            ->patchJson("/api/v1/admin/visual-style/ingredients/{$ref->id}", [
                'search_description' => 'Họa tiết màu nước của Tiệm Bánh Mỡ vẽ Bánh Dâu Tươi gọi 0909 123 456 hoặc shop@mo.vn',
            ])
            ->assertOk()
            ->assertJsonPath('data.reference.indexed_at', null)
            ->assertJsonPath('data.reference.has_vector', false);

        $cleanDesc = (string) $res->json('data.reference.search_description');
        $this->assertSame('Họa tiết màu nước của vẽ gọi hoặc', $cleanDesc);
        $this->assertStringNotContainsString('Tiệm Bánh Mỡ', $cleanDesc);
        $this->assertStringNotContainsString('Bánh Dâu Tươi', $cleanDesc);
        $this->assertStringNotContainsString('0909', $cleanDesc);
        $this->assertStringNotContainsString('shop@mo.vn', $cleanDesc);

        $fresh = $ref->fresh();
        $this->assertSame($cleanDesc, $fresh->search_description);
        $this->assertNull($fresh->indexed_at);

        // Tuyệt đối không gọi embedding trong HTTP request; chỉ đẩy đúng 1 job nền.
        $this->assertSame(0, $embeddingCalls);
        Queue::assertPushed(SyncVisualReferenceVectorJob::class, 1);
        Queue::assertPushed(
            SyncVisualReferenceVectorJob::class,
            static fn (SyncVisualReferenceVectorJob $job): bool => $job->visualReferenceId === $ref->id
                && $job->queue === (string) config('visualstyle.analysis.queue', 'ai-agent'),
        );

        // Nếu sau khi gột sạch mô tả rỗng hoàn toàn thì lưu null.
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admin/visual-style/ingredients/{$ref->id}", [
                'search_description' => 'Tiệm Bánh Mỡ 0909 123 456',
            ])
            ->assertOk()
            ->assertJsonPath('data.reference.search_description', null);
        $this->assertNull($ref->fresh()->search_description);

        // Validate max 1000 ký tự và phân quyền.
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admin/visual-style/ingredients/{$ref->id}", [
                'search_description' => str_repeat('a', 1001),
            ])
            ->assertStatus(422);

        auth()->forgetGuards();
        $viewOnlyHeaders = $this->authHeaders(['visual.style.view']);
        $this->withHeaders($viewOnlyHeaders)
            ->patchJson("/api/v1/admin/visual-style/ingredients/{$ref->id}", [
                'search_description' => 'Mô tả hợp lệ nhưng thiếu quyền',
            ])
            ->assertStatus(403);
    }

    /**
     * CHỨC NĂNG: PATCH chỉ đổi `source_note`, gửi giá trị y hệt, hoặc ảnh không đủ điều kiện
     *            (`case_only` / chưa có `latestAnalysis`) đều không dispatch job đồng bộ vector.
     */
    public function test_patch_source_note_only_or_unchanged_values_do_not_dispatch_vector_job(): void
    {
        Queue::fake();
        $indexedAt = now()->subMinutes(30)->startOfSecond();

        $ref = $this->makeReference(attributes: [
            'title'               => 'Khung viền cổ điển',
            'ingredient_category' => VisualIngredientCategory::LayoutFrame->value,
            'search_description'  => 'Khung viền nét mảnh tông kem ấm',
            'tags_json'           => ['vintage', 'khung'],
            'source_note'         => 'Ghi chú ban đầu',
            'indexed_at'          => $indexedAt,
        ]);

        $headers = $this->authHeaders();

        // 1. Chỉ đổi source_note -> không xóa indexed_at và không dispatch job.
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admin/visual-style/ingredients/{$ref->id}", [
                'source_note' => 'Ghi chú nội bộ đã cập nhật',
            ])
            ->assertOk()
            ->assertJsonPath('data.reference.source_note', 'Ghi chú nội bộ đã cập nhật')
            ->assertJsonPath('data.reference.has_vector', true);

        $this->assertSame($indexedAt->toDateTimeString(), $ref->fresh()->indexed_at?->toDateTimeString());
        Queue::assertNothingPushed();

        // 2. Gửi giá trị y hệt các trường vector -> không dispatch job.
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admin/visual-style/ingredients/{$ref->id}", [
                'title'               => 'Khung viền cổ điển',
                'ingredient_category' => VisualIngredientCategory::LayoutFrame->value,
                'search_description'  => 'Khung viền nét mảnh tông kem ấm',
                'tags'                => ['vintage', 'khung'],
            ])
            ->assertOk()
            ->assertJsonPath('data.reference.has_vector', true);

        Queue::assertNothingPushed();

        // 3. Ảnh chưa phân tích hoặc `case_only` đổi mô tả -> vẫn lưu DB nhưng không dispatch job.
        $caseOnlyRef = $this->makeReference(attributes: [
            'usage_scope' => VisualReferenceUsageScope::CaseOnly->value,
        ]);
        $unanalyzedRef = $this->makeReference(withAnalysis: false);

        $this->withHeaders($headers)
            ->patchJson("/api/v1/admin/visual-style/ingredients/{$caseOnlyRef->id}", [
                'search_description' => 'Mô tả cho ảnh riêng của khách',
            ])
            ->assertOk();
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admin/visual-style/ingredients/{$unanalyzedRef->id}", [
                'search_description' => 'Mô tả cho ảnh chưa giải mã DNA',
            ])
            ->assertOk();

        Queue::assertNothingPushed();
    }

    /**
     * CHỨC NĂNG: Chạy `SyncVisualReferenceVectorJob` thật với embedding giả thành công
     *            (`indexed_at` cập nhật không đổi `updated_at`/event, `has_vector = true`)
     *            và khi embedding lỗi (không ném exception, `indexed_at` vẫn null).
     */
    public function test_sync_vector_job_updates_indexed_at_silently_and_stays_safe_on_embedding_failure(): void
    {
        $calls = 0;
        $this->bindDeterministicEmbeddingGateway($calls);
        $headers = $this->authHeaders();

        $originalUpdatedAt = now()->subMinutes(15)->startOfSecond();
        $ref = $this->makeReference(attributes: [
            'search_description' => 'Nét màu nước tối giản nền kem',
            'indexed_at'         => null,
        ]);
        DB::table('visual_references')
            ->where('id', $ref->id)
            ->update(['updated_at' => $originalUpdatedAt->toDateTimeString()]);

        $updatingEventFired = false;
        VisualReference::updating(static function () use (&$updatingEventFired): void {
            $updatingEventFired = true;
        });

        try {
            // 1. Chạy job thật với embedding giả -> có vector, có indexed_at, không đổi updated_at, không bắn event.
            $job = new SyncVisualReferenceVectorJob($ref->id);
            $job->handle(app(VisualStyleEmbeddingService::class));

            $fresh = $ref->fresh();
            $this->assertNotNull($fresh->indexed_at);
            $this->assertSame($originalUpdatedAt->toDateTimeString(), $fresh->updated_at?->toDateTimeString());
            $this->assertFalse($updatingEventFired);
            $this->assertDatabaseHas('visual_style_embeddings', [
                'entity_type' => VisualStyleEmbedding::TYPE_REFERENCE_DNA,
                'entity_id'   => $ref->id,
            ]);

            // Kiểm tra model truyền trực tiếp vào syncReference phản ánh giá trị mới và không bị dirty.
            $refForDirectSync = $this->makeReference(attributes: ['indexed_at' => null]);
            app(VisualStyleEmbeddingService::class)->syncReference($refForDirectSync);
            $this->assertNotNull($refForDirectSync->indexed_at);
            $this->assertFalse($refForDirectSync->isDirty());
        } finally {
            VisualReference::flushEventListeners();
        }

        // Kiểm tra API trả về has_vector = true và indexed_at ISO.
        $listRes = $this->withHeaders($headers)
            ->getJson('/api/v1/admin/visual-style/ingredients?search=' . urlencode('nền kem'))
            ->assertOk();
        $found = collect($listRes->json('data.items'))->firstWhere('id', $ref->id);
        $this->assertNotNull($found);
        $this->assertTrue($found['has_vector']);
        $this->assertNotEmpty($found['indexed_at']);

        // 2. Embedding lỗi -> job không ném exception và indexed_at vẫn null.
        $this->app->instance(CoreAiEmbeddingContract::class, new class implements CoreAiEmbeddingContract
        {
            public function embed(AiEmbeddingRequest $req): AiEmbeddingResponse
            {
                throw new RuntimeException('Simulated embedding outage');
            }
        });
        $this->app->forgetInstance(VisualStyleEmbeddingService::class);

        $failedRef = $this->makeReference(attributes: ['indexed_at' => null]);
        (new SyncVisualReferenceVectorJob($failedRef->id))->handle(app(VisualStyleEmbeddingService::class));

        $this->assertNull($failedRef->fresh()->indexed_at);
        $this->assertDatabaseMissing('visual_style_embeddings', [
            'entity_type' => VisualStyleEmbedding::TYPE_REFERENCE_DNA,
            'entity_id'   => $failedRef->id,
        ]);

        // 3. ID không tồn tại -> job thoát êm.
        (new SyncVisualReferenceVectorJob(999999))->handle(app(VisualStyleEmbeddingService::class));
        $this->assertTrue(true);
    }

    /**
     * CHỨC NĂNG: Thu hồi quyền ảnh xóa vector + đặt `indexed_at = null`;
     *            đổi vùng crop làm stale phân tích cũ và đặt `indexed_at = null`.
     */
    public function test_revoke_and_update_crop_clear_indexed_at(): void
    {
        $calls = 0;
        $this->bindDeterministicEmbeddingGateway($calls);
        $headers = $this->authHeaders();

        // 1. Thu hồi quyền ảnh: vector bị xóa, indexed_at = null cả DB lẫn response.
        $refToRevoke = $this->makeReference();
        app(VisualStyleEmbeddingService::class)->syncReference($refToRevoke);
        $this->assertNotNull($refToRevoke->fresh()->indexed_at);
        $this->assertDatabaseHas('visual_style_embeddings', [
            'entity_type' => VisualStyleEmbedding::TYPE_REFERENCE_DNA,
            'entity_id'   => $refToRevoke->id,
        ]);

        $this->withHeaders($headers)
            ->postJson("/api/v1/admin/visual-style/visual-references/{$refToRevoke->id}/revoke", [
                'reason' => 'Khách yêu cầu gỡ mẫu',
            ])
            ->assertOk()
            ->assertJsonPath('data.reference.status', VisualReference::STATUS_REVOKED)
            ->assertJsonPath('data.reference.indexed_at', null)
            ->assertJsonPath('data.reference.has_vector', false);

        $this->assertNull($refToRevoke->fresh()->indexed_at);
        $this->assertDatabaseMissing('visual_style_embeddings', [
            'entity_type' => VisualStyleEmbedding::TYPE_REFERENCE_DNA,
            'entity_id'   => $refToRevoke->id,
        ]);

        // 2. Đổi vùng crop: tăng revision, stale phân tích cũ và đặt indexed_at = null.
        $refToCrop = $this->makeReference(attributes: ['indexed_at' => now()]);
        $cropped = app(VisualReferenceService::class)->updateCrop($refToCrop, [
            'x'      => 0.1,
            'y'      => 0.1,
            'width'  => 0.6,
            'height' => 0.6,
        ]);

        $this->assertSame(2, (int) $cropped->revision);
        $this->assertNull($cropped->indexed_at);
        $this->assertNull($refToCrop->fresh()->indexed_at);
        $this->assertSame(
            0,
            VisualReferenceAnalysis::query()
                ->where('visual_reference_id', $refToCrop->id)
                ->where('is_stale', false)
                ->count(),
        );
    }

    /**
     * CHỨC NĂNG: API `GET /ingredients?search=...` tìm khớp theo nội dung `search_description`.
     */
    public function test_index_searches_by_search_description(): void
    {
        $headers = $this->authHeaders();

        $lotusRef = $this->makeReference(attributes: [
            'title'              => 'Mẫu trang trí 01',
            'search_description' => 'Họa tiết hoa sen vẽ nét mảnh phong cách cổ điển',
        ]);
        $this->makeReference(attributes: [
            'title'              => 'Mẫu trang trí 02',
            'search_description' => 'Khung viền hình học tối giản hiện đại',
        ]);

        $res = $this->withHeaders($headers)
            ->getJson('/api/v1/admin/visual-style/ingredients?search=' . urlencode('hoa sen'))
            ->assertOk();

        $items = $res->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame($lotusRef->id, $items[0]['id']);
        $this->assertSame('Họa tiết hoa sen vẽ nét mảnh phong cách cổ điển', $items[0]['search_description']);
        $this->assertFalse($items[0]['has_vector']);
    }

    /**
     * CHỨC NĂNG: Ảnh tự chuyển từ Visual Style ẩn khỏi danh sách và số đếm mặc định,
     * chỉ hiện khi lọc đúng nguồn hoặc khi hộp chọn chất liệu xin kèm.
     */
    public function test_index_hides_style_images_unless_requested(): void
    {
        $headers = $this->authHeaders();
        $category = VisualIngredientCategory::FullDesign->value;

        $styleImage = $this->makeReference(attributes: [
            'ingredient_category' => $category,
            'source_type'         => VisualReferenceSource::Legacy->value,
        ]);
        $customerDesign = $this->makeReference(attributes: [
            'ingredient_category' => $category,
            'source_type'         => VisualReferenceSource::ApprovedOrder->value,
        ]);

        $cases = [
            ''                                        => [$customerDesign->id],
            '?ingredient_category=' . $category       => [$customerDesign->id],
            '?source_type=approved_order'             => [$customerDesign->id],
            '?source_type=legacy'                     => [$styleImage->id],
            '?include_style_images=1'                 => [$customerDesign->id, $styleImage->id],
            '?include_style_images=1&source_type=approved_order' => [$customerDesign->id],
        ];

        foreach ($cases as $queryString => $expectedIds) {
            $res = $this->withHeaders($headers)
                ->getJson('/api/v1/admin/visual-style/ingredients' . $queryString)
                ->assertOk();

            $this->assertSame($expectedIds, array_column($res->json('data.items'), 'id'), "Sai danh sách: {$queryString}");
        }

        $this->withHeaders($headers)
            ->getJson('/api/v1/admin/visual-style/ingredients')
            ->assertJsonPath('data.category_counts.all', 1)
            ->assertJsonPath('data.category_counts.' . $category, 1);
    }

    /**
     * CHỨC NĂNG: Trả về attachment ảnh PNG 1x1 hợp lệ dùng cho giải mã Vision giả lập.
     * INPUT : không. OUTPUT: array{mime: string, data: string}. SIDE EFFECT: không.
     *
     * @return array{mime: string, data: string}
     */
    private function sampleOnePixelPngAttachment(): array
    {
        return [
            'mime' => 'image/png',
            'data' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO7Z0ioAAAAASUVORK5CYII=',
        ];
    }

    /**
     * CHỨC NĂNG: Dựng payload 8 DNA V2 mẫu đầy đủ phục vụ giả lập Agent `visual_style.dna_analyzer`.
     * INPUT : array<string, mixed> $overrides. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function sampleV2DnaPayload(array $overrides = []): array
    {
        $base = [
            // Mỗi ngăn chỉ đọc các trường thuộc danh mục của mình, luồng 8 DNA bỏ qua.
            'fields' => [
                'font_group' => 'brush_script', 'weight' => 'bold',
                'layout_mode' => 'badge', 'frame_ratio' => 'round',
                'density' => 'sparse', 'placement' => 'corners', 'motif_themes' => ['hoa sen', 'lá trà'],
            ],
            'composition' => [
                'layout_mode'    => 'badge',
                'framing_rule'   => 'centered',
                'negative_space' => 'generous',
            ],
            'camera' => [
                'render_mode'     => 'flat_2d',
                'surface_texture' => 'paper',
            ],
            'lighting' => [
                'lighting_mode' => 'flat',
            ],
            'environment' => [
                'background_type' => 'textured',
                'backdrop'        => 'Giấy mỹ thuật kem mịn',
                'frame_style'     => 'thin_line',
            ],
            'color_mood' => [
                'palette_hex' => ['#F5E6D3', '#8B5E3C', '#2D4A3E'],
                'temperature' => 'warm',
                'mood_group'  => 'rustic',
            ],
            'typography' => [
                'font_group' => 'calligraphy',
                'weight'     => 'bold',
                'path_style' => 'arc_up',
            ],
            'illustration' => [
                'technique'   => 'watercolor',
                'stylization' => 'minimal_stylized',
            ],
            'decoration' => [
                'disable_all'     => false,
                'density'         => 'sparse',
                'placement'       => 'corners',
                'motif_groups'    => ['hoa sen', 'lá trà'],
                'excluded_motifs' => ['trái tim', 'bắn nước'],
            ],
            'section_states' => [
                'composition'  => 'applicable',
                'camera'       => 'applicable',
                'lighting'     => 'applicable',
                'environment'  => 'applicable',
                'color_mood'   => 'applicable',
                'typography'   => 'applicable',
                'illustration' => 'applicable',
                'decoration'   => 'applicable',
            ],
            'subject_rules' => [
                'preserve'  => ['Giữ nét vẽ thanh mảnh'],
                'forbidden' => ['Không nền rối'],
            ],
            'content_exclusions' => [
                'brand_names'           => ['Tiệm Trà Chút'],
                'product_names'         => ['Trà Đào Cam Sả'],
                'contact_info'          => ['0909 123 456'],
                'characters_or_mascots' => [],
                'sample_text'           => [],
            ],
            'style_constraints'    => 'Giữ chất liệu giấy mỹ thuật ấm và nét vẽ thanh thoát.',
            'style_summary'        => 'Phong cách màu nước mộc mạc của Tiệm Trà Chút cho Trà Đào Cam Sả liên hệ 0909 123 456',
            'confidence'           => 0.91,
            'category_suggestions' => ['Mộc mạc'],
            'tag_suggestions'      => ['màu nước', 'hoa sen', 'Tiệm Trà Chút', 'thư pháp'],
        ];

        return array_replace_recursive($base, $overrides);
    }

    /**
     * CHỨC NĂNG: Giả lập Python Engine, Media stream và `AgentStudioRunner` không gọi mạng.
     * INPUT : array<string, mixed> $dnaPayload, ?Closure $onVisionRun. OUTPUT: void.
     * SIDE EFFECT: bind các instance giả lập vào container và reset singleton phụ thuộc.
     *
     * @param  array<string, mixed>  $dnaPayload
     * @param  (Closure(AgentRunInputDto): void)|null  $onVisionRun
     */
    private function bindFakeVisionAndPythonPipeline(array $dnaPayload, ?Closure $onVisionRun = null): void
    {
        $this->app->instance(PythonEngineClientContract::class, new class implements PythonEngineClientContract
        {
            public function health(): array
            {
                return ['status' => 'ok'];
            }

            public function postJson(string $uri, array $payload = [], ?int $timeoutSeconds = null): array
            {
                // So vector: báo không khả dụng để service dùng cách tính cosine dự phòng bằng PHP.
                if (str_contains($uri, 'similarity')) {
                    throw new RuntimeException('Python similarity offline in test');
                }

                if ($uri === '/api/visual-styles/analyze-image') {
                    return [
                        'sha256'  => hash('sha256', (string) ($payload['image_base64'] ?? 'sample')),
                        'phash'   => 'a1b2c3d4e5f60718',
                        'dhash'   => '1807f6e5d4c3b2a1',
                        'palette' => [
                            ['hex' => '#F5E6D3', 'ratio' => 0.65, 'lab' => [91.5, 2.5, 11.2]],
                            ['hex' => '#8B5E3C', 'ratio' => 0.35, 'lab' => [44.1, 16.2, 23.8]],
                        ],
                    ];
                }
                if ($uri === '/api/visual-styles/check-duplicates') {
                    return [
                        'exact_duplicates' => [],
                        'near_duplicates'  => [],
                        'elapsed_ms'       => 0.5,
                    ];
                }

                return ['matches' => []];
            }

            public function baseUrl(): string
            {
                return 'http://127.0.0.1:8001';
            }
        });

        $pngBytes = (string) base64_decode($this->sampleOnePixelPngAttachment()['data'], true);
        $realMedia = $this->app->make(MediaUsageServiceContract::class);
        $this->app->instance(MediaUsageServiceContract::class, new class($realMedia, $pngBytes) implements MediaUsageServiceContract
        {
            public function __construct(
                private readonly MediaUsageServiceContract $inner,
                private readonly string $binary,
            ) {}

            public function attach(Model $model, MediaAsset|int $asset, string $slot, ?int $sortOrder = null, bool $replaceExisting = true): MediaAssetUsage
            {
                return $this->inner->attach($model, $asset, $slot, $sortOrder, $replaceExisting);
            }

            public function attachMany(Model $model, array $assets, string $slot, bool $replaceExisting = true): Collection
            {
                return $this->inner->attachMany($model, $assets, $slot, $replaceExisting);
            }

            public function detach(Model $model, MediaAsset|int $asset, string $slot): bool
            {
                return $this->inner->detach($model, $asset, $slot);
            }

            public function detachAll(Model $model, string $slot): int
            {
                return $this->inner->detachAll($model, $slot);
            }

            public function sync(Model $model, array $assetIds, string $slot): Collection
            {
                return $this->inner->sync($model, $assetIds, $slot);
            }

            public function usages(Model $model, string $slot): Collection
            {
                return $this->inner->usages($model, $slot);
            }

            public function items(Model $model, string $slot): Collection
            {
                return $this->inner->items($model, $slot);
            }

            public function first(Model $model, string $slot): ?MediaItemDto
            {
                return $this->inner->first($model, $slot);
            }

            public function count(Model $model, string $slot): int
            {
                return $this->inner->count($model, $slot);
            }

            public function openReadStream(MediaAsset|int $asset)
            {
                $stream = fopen('php://temp', 'r+b');
                fwrite($stream, $this->binary);
                rewind($stream);

                return $stream;
            }

            public function validateAttach(Model $model, MediaAsset|int $asset, string $slot, int $incoming = 1): void
            {
                $this->inner->validateAttach($model, $asset, $slot, $incoming);
            }
        });

        $this->app->instance(AgentStudioRunner::class, new class($dnaPayload, $onVisionRun) extends AgentStudioRunner
        {
            /**
             * @param  array<string, mixed>  $payload
             * @param  (Closure(AgentRunInputDto): void)|null  $callback
             */
            public function __construct(
                private readonly array $payload,
                private readonly ?Closure $callback = null,
            ) {}

            public function runSync(AgentRunInputDto $input): AgentRunResultDto
            {
                if ($this->callback !== null) {
                    ($this->callback)($input);
                }

                return new AgentRunResultDto(
                    executionId: 'exec-v2-' . uniqid(),
                    agentId: 1,
                    agentCode: (string) $input->agentCodeOrId,
                    conversationId: null,
                    text: json_encode($this->payload, JSON_UNESCAPED_UNICODE) ?: '{}',
                    structuredData: $this->payload,
                    toolTraces: [],
                    aiRunId: null,
                    usage: ['input_tokens' => 100, 'output_tokens' => 90, 'total_tokens' => 190],
                );
            }
        });

        $this->app->forgetInstance(VisualStylePythonClient::class);
        $this->app->forgetInstance(VisualStyleEmbeddingService::class);
        $this->app->forgetInstance(VisualReferenceService::class);
        $this->app->forgetInstance(VisualStyleMatchScorer::class);
        $this->app->forgetInstance(VisualStyleMatchService::class);
        $this->app->forgetInstance(ApprovedDesignIngestionService::class);
    }

    /**
     * CHỨC NĂNG: Kiểm thử `VisualIngredientAutoDescribeService::buildDescription`:
     *            ánh xạ từng ngăn, nhãn tiếng Việt catalog, lọc thương hiệu + SĐT + HEX,
     *            bỏ `excluded_motifs` / boolean / đối tượng, DNA trống và cắt <= 600 ký tự ở ranh giới từ.
     */
    public function test_auto_describe_builds_clean_vietnamese_descriptions_across_categories_empty_dna_and_word_truncation(): void
    {
        $service = new VisualIngredientAutoDescribeService();

        $dna = $this->sampleV2DnaPayload([
            'style_summary' => 'Thiết kế của Tiệm Trà Chút cho Trà Đào Cam Sả gọi 0909 123 456 email hi@chut.vn nền #F5E6D3 thanh lịch',
            'typography'    => [
                'font_group' => 'calligraphy',
                'weight'     => 'bold',
                'path_style' => 'arc_up',
                'roles'      => ['brand' => ['font_group' => 'calligraphy']],
            ],
            'composition'   => [
                'layout_mode'     => 'badge',
                'framing_rule'    => 'centered',
                'aspect_variants' => ['circle' => 'Căn tâm'],
                'text_zone_ratio' => ['x' => 0.1, 'y' => 0.2, 'width' => 0.8, 'height' => 0.5],
            ],
            'environment'   => [
                'background_type' => 'textured',
                'backdrop'        => 'Giấy kraft của Tiệm Trà Chút #F5E6D3',
                'frame_style'     => 'thin_line',
            ],
            'color_mood'    => [
                'palette_hex' => ['#F5E6D3', '#8B5E3C'],
                'temperature' => 'warm',
                'mood_group'  => 'rustic',
                'color_roles' => [['role' => 'primary', 'hex' => '#8B5E3C', 'ratio' => 0.5]],
            ],
            'decoration'    => [
                'disable_all'     => true,
                'density'         => 'sparse',
                'placement'       => 'corners',
                'motif_groups'    => ['hoa sen', 'lá trà'],
                'excluded_motifs' => ['trái tim', 'bắn nước'],
            ],
        ]);
        $exclusions = [$dna['content_exclusions']];

        // 1. Ngăn typography -> Câu 1 sạch + Câu 2 dùng nhãn tiếng Việt của typography (`calligraphy` -> `Thư pháp`).
        $typoDesc = $service->buildDescription(VisualIngredientCategory::Typography->value, $dna, $exclusions);
        $this->assertStringContainsString('Thư pháp', $typoDesc);
        $this->assertStringContainsString('Đậm (Bold)', $typoDesc);
        $this->assertStringContainsString('Cong vòm lên', $typoDesc);
        $this->assertStringNotContainsString('calligraphy', $typoDesc);
        $this->assertStringNotContainsString('arc_up', $typoDesc);
        $this->assertStringNotContainsString('Tiệm Trà Chút', $typoDesc);
        $this->assertStringNotContainsString('Trà Đào Cam Sả', $typoDesc);
        $this->assertStringNotContainsString('0909', $typoDesc);
        $this->assertStringNotContainsString('hi@chut.vn', $typoDesc);
        $this->assertStringNotContainsString('#F5E6D3', $typoDesc);
        $this->assertStringNotContainsString('hoa sen', $typoDesc);

        // 2. Ngăn layout_frame -> ánh xạ sang composition, bỏ qua đối tượng aspect_variants / text_zone_ratio.
        $layoutDesc = $service->buildDescription(VisualIngredientCategory::LayoutFrame->value, $dna, $exclusions);
        $this->assertStringContainsString('Huy hiệu / Nhãn tròn', $layoutDesc);
        $this->assertStringContainsString('Đối xứng trung tâm', $layoutDesc);
        $this->assertStringNotContainsString('Căn tâm', $layoutDesc);
        $this->assertStringNotContainsString('0.8', $layoutDesc);

        // 3. Ngăn background_texture -> environment kèm color_mood, bỏ mã HEX & color_roles.
        $bgDesc = $service->buildDescription(VisualIngredientCategory::BackgroundTexture->value, $dna, $exclusions);
        $this->assertStringContainsString('Có vân bề mặt', $bgDesc);
        $this->assertStringContainsString('Viền nét mảnh', $bgDesc);
        $this->assertStringContainsString('Tông ấm', $bgDesc);
        $this->assertStringContainsString('Mộc mạc', $bgDesc);
        $this->assertStringNotContainsString('#F5E6D3', $bgDesc);
        $this->assertStringNotContainsString('#8B5E3C', $bgDesc);
        $this->assertStringNotContainsString('Tiệm Trà Chút', $bgDesc);

        // 4. Ngăn decoration_motif -> decoration, bỏ `excluded_motifs` và boolean `disable_all`.
        $decoDesc = $service->buildDescription(VisualIngredientCategory::DecorationMotif->value, $dna, $exclusions);
        $this->assertStringContainsString('Thưa thoáng', $decoDesc);
        $this->assertStringContainsString('Bốn góc', $decoDesc);
        $this->assertStringContainsString('hoa sen', $decoDesc);
        $this->assertStringNotContainsString('trái tim', $decoDesc);
        $this->assertStringNotContainsString('bắn nước', $decoDesc);
        $this->assertStringNotContainsString('true', mb_strtolower($decoDesc, 'UTF-8'));

        // 5. Ngăn full_design -> chỉ dùng Câu 1 (style_summary đã gột sạch), không nối nhóm DNA.
        $fullDesc = $service->buildDescription(VisualIngredientCategory::FullDesign->value, $dna, $exclusions);
        $this->assertSame('Thiết kế của cho gọi email nền thanh lịch.', $fullDesc);
        $this->assertStringNotContainsString('Thư pháp', $fullDesc);
        $this->assertStringNotContainsString('Thưa thoáng', $fullDesc);

        // 6. DNA trống hoặc chỉ toàn PII bị lọc sạch -> trả chuỗi rỗng, không ném lỗi.
        $this->assertSame('', $service->buildDescription(VisualIngredientCategory::Typography->value, [], []));
        $this->assertSame('', $service->buildDescription(VisualIngredientCategory::DecorationMotif->value, VisualStyleDnaV2SchemaService::emptyDnaV2(), []));
        $this->assertSame('', $service->buildDescription('unknown_bucket', [], []));
        $this->assertSame('', $service->buildDescription(
            VisualIngredientCategory::FullDesign->value,
            ['style_summary' => 'Tiệm Trà Chút 0909 123 456.'],
            [['brand_names' => ['Tiệm Trà Chút']]],
        ));

        // 7. Cắt độ dài tối đa 600 ký tự ở đúng ranh giới từ tiếng Việt.
        $vocab = ['Phong', 'cách', 'thư', 'pháp', 'truyền', 'thống', 'sắc', 'nét', 'ấm', 'áp'];
        $longSummary = trim(str_repeat(implode(' ', $vocab) . ' ', 16));
        $truncated = $service->buildDescription(
            VisualIngredientCategory::Typography->value,
            [
                'style_summary' => $longSummary,
                'typography'    => ['font_group' => 'calligraphy', 'weight' => 'bold'],
            ],
            [],
        );

        $this->assertLessThanOrEqual(600, mb_strlen($truncated, 'UTF-8'));
        $this->assertGreaterThan(520, mb_strlen($truncated, 'UTF-8'));

        $wordsInTruncated = preg_split('/\s+/u', trim($truncated, " .")) ?: [];
        foreach ($wordsInTruncated as $w) {
            $cleanWord = trim($w, '.,;:()');
            if ($cleanWord !== '') {
                $this->assertContains($cleanWord, $vocab, "Từ '{$cleanWord}' bị cắt đứt giữa chừng.");
            }
        }
    }

    /**
     * CHỨC NĂNG: Kiểm thử `analyzeReferenceV2` end-to-end: tự điền `search_description` sạch,
     *            `tags_json`, `indexed_at`, tạo đúng 1 dòng `visual_style_embeddings` và đảm bảo
     *            `ApprovedDesignIngestionService` không gọi API embedding 2 lần cho cùng nội dung.
     */
    public function test_analyze_reference_v2_end_to_end_populates_description_tags_vector_and_avoids_double_embed(): void
    {
        $embeddingCalls = 0;
        $this->bindDeterministicEmbeddingGateway($embeddingCalls);
        $this->bindFakeVisionAndPythonPipeline($this->sampleV2DnaPayload());

        $ref = $this->makeReference(
            attributes: [
                'ingredient_category' => VisualIngredientCategory::DecorationMotif->value,
                'search_description'  => null,
                'tags_json'           => null,
                'indexed_at'          => null,
                'status'              => VisualReference::STATUS_PENDING,
            ],
            withAnalysis: false,
        );

        $analysis = app(VisualStyleV2AnalyzerService::class)->analyzeReferenceV2(
            reference: $ref,
            attachment: $this->sampleOnePixelPngAttachment(),
            designType: VisualDesignType::PrintLabel->value,
        );

        $this->assertFalse($analysis->is_stale);

        $fresh = $ref->fresh();
        $this->assertSame(VisualReference::STATUS_READY, $fresh->status);
        $this->assertNotNull($fresh->search_description);
        $this->assertStringContainsString('Thưa thoáng', (string) $fresh->search_description);
        $this->assertStringContainsString('hoa sen', (string) $fresh->search_description);
        $this->assertStringNotContainsString('Tiệm Trà Chút', (string) $fresh->search_description);
        $this->assertStringNotContainsString('0909', (string) $fresh->search_description);

        // Thẻ từ tag_suggestions được tự điền và đã gột bỏ thẻ chứa tên thương hiệu khách.
        $this->assertSame(['màu nước', 'hoa sen', 'thư pháp'], $fresh->tags_json);
        $this->assertNotNull($fresh->indexed_at);
        $this->assertSame(1, $embeddingCalls);

        // Ngăn decoration_motif truyền designType = null cho syncReference để builder tự quyết (chất liệu rời: null).
        $embeddings = VisualStyleEmbedding::query()
            ->where('entity_type', VisualStyleEmbedding::TYPE_REFERENCE_DNA)
            ->where('entity_id', $ref->id)
            ->get();
        $this->assertCount(1, $embeddings);
        // Chất liệu rời dùng chung cho mọi loại ấn phẩm nên không mang design_type (Task 1.2).
        $this->assertNull($embeddings->first()->design_type);

        // Nối cả chuỗi: chất liệu vừa giải mã phải được tìm ra bằng vector dù brief không trùng từ nào.
        $bySection = app(VisualIngredientMatcherService::class)->matchCandidatesBySection('tinh khôi bồng bềnh');
        $this->assertSame([$ref->id], array_column($bySection['decoration'], 'reference_id'));
        $this->assertGreaterThan(0.55, $bySection['decoration'][0]['channel_scores']['vector']);
        $this->assertSame([], $bySection['decoration'][0]['matched_keywords']);

        // Kiểm tra ApprovedDesignIngestionService (ngăn full_design, chưa gắn Style) chỉ gọi API embedding đúng 1 lần.
        $embeddingCalls = 0;
        $approvedAsset = $this->makeAsset('Approved Order Label');
        $ingested = app(ApprovedDesignIngestionService::class)->ingestApprovedDesign([
            'media_asset_id' => $approvedAsset->id,
            'design_type'    => VisualDesignType::PrintLabel->value,
            'analyze_sync'   => true,
        ]);

        /** @var VisualReference $approvedRef */
        $approvedRef = $ingested['reference'];
        $this->assertSame('ingested', $ingested['status']);
        $this->assertSame(1, $embeddingCalls);
        $this->assertNotNull($approvedRef->indexed_at);
        $this->assertNotEmpty($approvedRef->search_description);
        $this->assertStringNotContainsString('Thưa thoáng', (string) $approvedRef->search_description);
        $this->assertDatabaseHas('visual_style_embeddings', [
            'entity_type' => VisualStyleEmbedding::TYPE_REFERENCE_DNA,
            'entity_id'   => $approvedRef->id,
            'design_type' => VisualDesignType::PrintLabel->value,
        ]);
    }

    /**
     * CHỨC NĂNG: Nhân viên đã nhập sẵn `search_description` / `tags_json` (hoặc vừa nhập trong lúc
     *            Vision AI đang chạy) thì `analyzeReferenceV2` giữ nguyên tuyệt đối, không ghi đè.
     */
    public function test_analyze_reference_v2_preserves_staff_entered_description_and_tags(): void
    {
        $embeddingCalls = 0;
        $this->bindDeterministicEmbeddingGateway($embeddingCalls);
        $this->bindFakeVisionAndPythonPipeline($this->sampleV2DnaPayload());

        // 1. Đã nhập sẵn cả mô tả và thẻ trước khi giải mã -> giữ nguyên cả hai.
        $prefilledRef = $this->makeReference(
            attributes: [
                'ingredient_category' => VisualIngredientCategory::Typography->value,
                'search_description'  => 'Chữ thư pháp nét cọ nhân viên tự mô tả',
                'tags_json'           => ['thư pháp tết', 'nhân viên gắn'],
                'indexed_at'          => null,
                'status'              => VisualReference::STATUS_PENDING,
            ],
            withAnalysis: false,
        );

        app(VisualStyleV2AnalyzerService::class)->analyzeReferenceV2(
            reference: $prefilledRef,
            attachment: $this->sampleOnePixelPngAttachment(),
        );

        $freshPrefilled = $prefilledRef->fresh();
        $this->assertSame('Chữ thư pháp nét cọ nhân viên tự mô tả', $freshPrefilled->search_description);
        $this->assertSame(['thư pháp tết', 'nhân viên gắn'], $freshPrefilled->tags_json);
        $this->assertNotNull($freshPrefilled->indexed_at);

        // 2. Nhân viên sửa mô tả trên DB ngay trong lúc Vision AI đang chạy -> giữ mô tả nhân viên, chỉ điền thẻ trống.
        $concurrentRef = $this->makeReference(
            attributes: [
                'ingredient_category' => VisualIngredientCategory::DecorationMotif->value,
                'search_description'  => null,
                'tags_json'           => null,
                'status'              => VisualReference::STATUS_ANALYZING,
            ],
            withAnalysis: false,
        );

        $this->bindFakeVisionAndPythonPipeline(
            $this->sampleV2DnaPayload(),
            static function () use ($concurrentRef): void {
                VisualReference::query()
                    ->whereKey($concurrentRef->id)
                    ->update(['search_description' => 'Mô tả nhân viên lưu giữa lúc AI đang chạy']);
            },
        );

        app(VisualStyleV2AnalyzerService::class)->analyzeReferenceV2(
            reference: $concurrentRef,
            attachment: $this->sampleOnePixelPngAttachment(),
        );

        $freshConcurrent = $concurrentRef->fresh();
        $this->assertSame('Mô tả nhân viên lưu giữa lúc AI đang chạy', $freshConcurrent->search_description);
        $this->assertSame(['màu nước', 'hoa sen', 'thư pháp'], $freshConcurrent->tags_json);
    }

    /**
     * CHỨC NĂNG: Khi dịch vụ Embedding gặp lỗi (từ gateway hoặc ném thẳng `Throwable`),
     *            kết quả phân tích vẫn lưu, trạng thái vẫn `ready`, `indexed_at` về `null`
     *            và `Log::warning` không chứa nội dung khách.
     */
    public function test_analyze_reference_v2_keeps_analysis_and_ready_status_with_null_indexed_at_on_embedding_error(): void
    {
        $this->bindFakeVisionAndPythonPipeline($this->sampleV2DnaPayload());

        // 1. Gateway embedding ném lỗi trên chất liệu đã có `indexed_at` cũ -> xóa `indexed_at` về null, vẫn ready.
        $this->app->instance(CoreAiEmbeddingContract::class, new class implements CoreAiEmbeddingContract
        {
            public function embed(AiEmbeddingRequest $req): AiEmbeddingResponse
            {
                throw new RuntimeException('Gateway embedding timeout');
            }
        });
        $this->app->forgetInstance(VisualStyleEmbeddingService::class);

        $refGatewayFail = $this->makeReference(
            attributes: [
                'ingredient_category' => VisualIngredientCategory::Typography->value,
                'search_description'  => null,
                'indexed_at'          => now()->subHour(),
                'status'              => VisualReference::STATUS_ANALYZING,
            ],
            withAnalysis: false,
        );

        $analysis1 = app(VisualStyleV2AnalyzerService::class)->analyzeReferenceV2(
            reference: $refGatewayFail,
            attachment: $this->sampleOnePixelPngAttachment(),
        );

        $fresh1 = $refGatewayFail->fresh();
        $this->assertDatabaseHas('visual_reference_analyses', [
            'id'       => $analysis1->id,
            'is_stale' => false,
        ]);
        $this->assertSame(VisualReference::STATUS_READY, $fresh1->status);
        $this->assertNotNull($fresh1->search_description);
        $this->assertNull($fresh1->indexed_at);

        // 2. Service đồng bộ vector ném thẳng Throwable -> bắt an toàn, ghi Log::warning không lọt nội dung khách.
        Log::spy();

        $throwingEmbeddingService = new class(new VisualStyleEmbeddingTextBuilder()) extends VisualStyleEmbeddingService
        {
            public function syncReference(VisualReference $reference, ?int $primaryStyleId = null, ?string $designType = null): ?VisualStyleEmbedding
            {
                throw new RuntimeException('Lỗi vector trên nội dung Tiệm Trà Chút 0909 123 456');
            }
        };
        $this->app->instance(VisualStyleEmbeddingService::class, $throwingEmbeddingService);

        $refServiceThrow = $this->makeReference(
            attributes: [
                'ingredient_category' => VisualIngredientCategory::DecorationMotif->value,
                'indexed_at'          => now()->subMinutes(10),
                'status'              => VisualReference::STATUS_ANALYZING,
            ],
            withAnalysis: false,
        );

        $analysis2 = app(VisualStyleV2AnalyzerService::class)->analyzeReferenceV2(
            reference: $refServiceThrow,
            attachment: $this->sampleOnePixelPngAttachment(),
        );

        $fresh2 = $refServiceThrow->fresh();
        $this->assertFalse($analysis2->is_stale);
        $this->assertSame(VisualReference::STATUS_READY, $fresh2->status);
        $this->assertNull($fresh2->indexed_at);

        Log::shouldHaveReceived('warning')
            ->withArgs(static function (string $message, array $context) use ($refServiceThrow): bool {
                $dump = $message . ' ' . json_encode($context, JSON_UNESCAPED_UNICODE);

                return ($context['visual_reference_id'] ?? null) === $refServiceThrow->id
                    && ($context['error_type'] ?? null) === RuntimeException::class
                    && ! str_contains($dump, 'Tiệm Trà Chút')
                    && ! str_contains($dump, '0909');
            })
            ->once();
    }

    /**
     * CHỨC NĂNG: Khi `revision` của chất liệu đổi giữa chừng trong lúc AI đang chạy (kết quả stale),
     *            không ghi mô tả/thẻ tự sinh và không tạo vector.
     */
    public function test_analyze_reference_v2_skips_auto_describe_and_vector_sync_when_stale(): void
    {
        $embeddingCalls = 0;
        $this->bindDeterministicEmbeddingGateway($embeddingCalls);

        $ref = $this->makeReference(
            attributes: [
                'ingredient_category' => VisualIngredientCategory::LayoutFrame->value,
                'search_description'  => null,
                'tags_json'           => null,
                'indexed_at'          => null,
                'status'              => VisualReference::STATUS_ANALYZING,
            ],
            withAnalysis: false,
        );

        $this->bindFakeVisionAndPythonPipeline(
            $this->sampleV2DnaPayload(),
            static function () use ($ref): void {
                // Nhân viên đổi vùng crop ngay trong lúc AI đang phân tích -> tăng revision lên 2.
                app(VisualReferenceService::class)->updateCrop($ref, [
                    'x'      => 0.15,
                    'y'      => 0.15,
                    'width'  => 0.7,
                    'height' => 0.7,
                ]);
            },
        );

        $analysis = app(VisualStyleV2AnalyzerService::class)->analyzeReferenceV2(
            reference: $ref,
            attachment: $this->sampleOnePixelPngAttachment(),
        );

        $this->assertTrue($analysis->is_stale);
        $this->assertSame(1, $analysis->reference_revision);

        $fresh = $ref->fresh();
        $this->assertSame(2, (int) $fresh->revision);
        $this->assertNull($fresh->search_description);
        $this->assertNull($fresh->tags_json);
        $this->assertNull($fresh->indexed_at);
        $this->assertSame(0, $embeddingCalls);
        $this->assertDatabaseMissing('visual_style_embeddings', [
            'entity_type' => VisualStyleEmbedding::TYPE_REFERENCE_DNA,
            'entity_id'   => $ref->id,
        ]);
    }
}
