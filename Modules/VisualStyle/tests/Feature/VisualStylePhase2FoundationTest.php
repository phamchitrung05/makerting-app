<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\Core\Exceptions\PythonEngineException;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\CoreAi\DTOs\AiEmbeddingRequest;
use Modules\CoreAi\DTOs\AiEmbeddingResponse;
use Modules\CoreAi\DTOs\AiUsageDto;
use Modules\Identity\Models\User;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualMatchDecision;
use Modules\VisualStyle\Enums\VisualMatchFeedbackReason;
use Modules\VisualStyle\Enums\VisualMatchQueryMode;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleMixStatus;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualMatch;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleEmbedding;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingTextBuilder;
use Modules\VisualStyle\Services\VisualReferenceService;
use Modules\VisualStyle\Services\VisualStyleVersionService;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test nền tảng Giai đoạn 2 — Task 2.1:
 * - Schema 3 bảng `visual_style_embeddings`, `visual_style_mixes`, `visual_matches`.
 * - Loại trừ 100% `content_exclusions` & SĐT khỏi chuỗi chỉ mục 8 DNA.
 * - Tự đồng bộ vector khi `publishDraft()`, `rollbackToVersion()` & thu hồi quyền ảnh.
 * - Cô lập ảnh khách (`case_only`), tìm Top-K fallback PHP khi Python tắt & fail-safe khi Embedding lỗi.
 * =====================================================================
 */
class VisualStylePhase2FoundationTest extends TestCase
{
    use RefreshDatabase;

    private function adminHeaders(): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => 'Visual Phase2 Admin',
            'email'    => 'visual-p2-' . uniqid('', true) . '@example.test',
            'password' => Hash::make('secret123'),
        ]);

        foreach (['visual.style.view', 'visual.style.create', 'visual.style.manage'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
            $user->givePermissionTo($perm);
        }

        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    private function makeAsset(string $title): MediaAsset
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
     * Tạo fake deterministic Embedding gateway dựa trên nội dung văn bản.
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
                    $lower = mb_strtolower($text, 'UTF-8');
                    $v1 = str_contains($lower, 'watercolor') || str_contains($lower, 'mau nuoc') ? 0.95 : 0.1;
                    $v2 = str_contains($lower, 'handwritten') || str_contains($lower, 'serif') ? 0.85 : 0.15;
                    $v3 = str_contains($lower, 'minimal') || str_contains($lower, 'line_art') ? 0.92 : 0.05;
                    $v4 = str_contains($lower, 'warm') || str_contains($lower, 'pastel') ? 0.75 : 0.2;
                    $norm = sqrt($v1 * $v1 + $v2 * $v2 + $v3 * $v3 + $v4 * $v4);
                    $vectors[] = [$v1 / $norm, $v2 / $norm, $v3 / $norm, $v4 / $norm];
                }

                return new AiEmbeddingResponse(
                    vectors: $vectors,
                    dimensions: 4,
                    usage: new AiUsageDto(inputUnits: 20),
                    providerKey: 'gemini',
                    modelId: 'gemini-embedding-001',
                    latencyMs: 12,
                );
            }
        });
    }

    public function test_phase2_tables_models_relations_and_float32_packing_work(): void
    {
        $this->assertTrue(Schema::hasTable('visual_style_embeddings'));
        $this->assertTrue(Schema::hasTable('visual_style_mixes'));
        $this->assertTrue(Schema::hasTable('visual_matches'));

        $style = VisualStyle::query()->create([
            'name'                  => 'Tem Watercolor Thủ Công',
            'design_type'           => VisualDesignType::PrintLabel->value,
            'schema_version'        => '2.0',
            'status'                => VisualStyleStatus::Active->value,
            'active_version_number' => 2,
            'is_enabled'            => true,
        ]);

        // Float32 pack / unpack chính xác
        $vec = [0.25, -0.5, 0.75, 0.125];
        $packed = VisualStyleEmbedding::packVector($vec);
        $emb = VisualStyleEmbedding::query()->create([
            'entity_type'          => VisualStyleEmbedding::TYPE_STYLE_DNA,
            'entity_id'            => $style->id,
            'visual_style_id'      => $style->id,
            'style_version_number' => 2,
            'design_type'          => VisualDesignType::PrintLabel->value,
            'profile_key'          => 'gemini:gemini-embedding-001:4',
            'dimensions'           => 4,
            'content_hash'         => hash('sha256', 'demo'),
            'indexed_text'         => 'watercolor label',
            'metadata_json'        => ['palette_hex' => ['#F5EBD2']],
            'vector_blob'          => $packed,
        ]);
        $this->assertEqualsWithDelta($vec, $emb->fresh()->unpackVector(), 1e-5);

        // Model VisualStyleMix
        $mix = VisualStyleMix::query()->create([
            'case_id'            => 'case_chut_001',
            'brief_version'      => 1,
            'style_id'           => $style->id,
            'style_version'      => 2,
            'design_type'        => VisualDesignType::PrintLabel->value,
            'dna_sources_json'   => ['typography' => 'style', 'color_mood' => 'brief_v1'],
            'overrides_json'     => ['background' => 'beige', 'subject' => 'mango'],
            'print_profile_json' => ['width_mm' => 40, 'height_mm' => 70],
            'resolved_dna_json'  => ['typography' => ['font_family_style' => 'handwritten']],
            'status'             => VisualStyleMixStatus::Locked->value,
            'locked_by_user'     => true,
        ]);
        $this->assertTrue($mix->isLocked());
        $this->assertSame($style->id, $mix->style->id);
        $this->assertSame(1, $style->mixes()->count());

        // Model VisualMatch
        $match = VisualMatch::query()->create([
            'case_id'                => 'case_chut_001',
            'query_mode'             => VisualMatchQueryMode::Hybrid->value,
            'design_type'            => VisualDesignType::PrintLabel->value,
            'query_text'             => 'Đổi sang xoài, nền be, chữ CHÚT lớn hơn',
            'decision'               => VisualMatchDecision::Matched->value,
            'candidates_json'        => [['style_id' => $style->id, 'rrf_score' => 0.41]],
            'selected_style_id'      => $style->id,
            'selected_style_version' => 2,
            'feedback_reason'        => VisualMatchFeedbackReason::CustomerChangedMind->value,
        ]);
        $this->assertFalse($match->feedback_reason->countsAsStyleRejection());
        $this->assertTrue(VisualMatchFeedbackReason::WrongStyle->countsAsStyleRejection());
        $this->assertSame(1, $style->matches()->count());
    }

    public function test_text_builder_excludes_all_content_exclusions_and_contact_info(): void
    {
        $asset = $this->makeAsset('Strawberry Label Sample');
        $style = VisualStyle::query()->create([
            'name'        => 'Nhãn Dâu Tươi Tiệm Bánh Mỡ',
            'description' => 'Phong cách màu nước mộc mạc, hotline 0909 123 456, email demo@tiemmo.vn',
            'design_type' => VisualDesignType::PrintLabel->value,
            'schema_version' => '2.0',
            'dna_json'    => [
                'composition'        => ['layout_mode' => 'centered', 'alignment' => 'center'],
                'typography'         => ['font_family_style' => 'handwritten', 'weight' => 'bold'],
                'illustration'       => ['medium' => 'watercolor', 'outline_style' => 'ink_line'],
                'decoration'         => ['frame_style' => 'botanical_wreath'],
                'color_mood'         => ['temperature' => 'warm', 'palette_hex' => ['#F5EBD2', '#E57373']],
                'style_summary'      => 'Phong cách màu nước ấm áp của Tiệm Bánh Mỡ với bé thỏ hồng và dâu tươi 0909123456',
                'content_exclusions' => [
                    'brand_names'           => ['Tiệm Bánh Mỡ'],
                    'product_names'         => ['Dâu Tươi', 'dâu tươi'],
                    'contact_info'          => ['0909123456', '0909 123 456'],
                    'characters_or_mascots' => ['bé thỏ hồng'],
                    'sample_text'           => ['Bánh Ngon Mỗi Ngày'],
                ],
            ],
            'status'     => VisualStyleStatus::Active->value,
            'is_enabled' => true,
        ]);

        $ref = VisualReference::query()->create([
            'media_asset_id'       => $asset->id,
            'source_type'          => VisualReferenceSource::Upload->value,
            'usage_scope'          => VisualReferenceUsageScope::LibraryShared->value,
            'allow_image_gen_ref'  => true,
            'duplicate_family_key' => 'fam_watercolor_01',
            'python_metrics_json'  => [
                'palette' => [
                    ['hex' => '#F5EBD2', 'lab' => [93.1, 1.2, 11.4], 'ratio' => 0.55],
                ],
            ],
            'status'               => VisualReference::STATUS_READY,
        ]);

        VisualReferenceAnalysis::query()->create([
            'visual_reference_id'     => $ref->id,
            'reference_revision'      => 1,
            'raw_dna_json'            => ['illustration' => ['medium' => 'watercolor']],
            'content_exclusions_json' => [
                'brand_names'   => ['CHÚT Coffee'],
                'product_names' => ['mứt dâu'],
                'contact_info'  => ['0912345678'],
            ],
            'is_stale'                => false,
        ]);

        app(VisualReferenceService::class)->attachToStyle($style, $ref, [
            'role' => VisualReferenceRole::Overall->value,
        ]);

        $doc = app(VisualStyleEmbeddingTextBuilder::class)->buildForStyle($style);

        // Chứa đầy đủ thông tin phong cách 8 DNA + màu
        $this->assertStringContainsString('print_label', $doc->indexedText);
        $this->assertStringContainsString('handwritten', $doc->indexedText);
        $this->assertStringContainsString('watercolor', $doc->indexedText);
        $this->assertStringContainsString('botanical_wreath', $doc->indexedText);
        $this->assertNotEmpty($doc->metadata['palette_lab']);

        // Loại trừ 100% content_exclusions + SĐT + email
        $this->assertStringNotContainsString('Tiệm Bánh Mỡ', $doc->indexedText);
        $this->assertStringNotContainsString('Dâu Tươi', $doc->indexedText);
        $this->assertStringNotContainsString('dâu tươi', $doc->indexedText);
        $this->assertStringNotContainsString('bé thỏ hồng', $doc->indexedText);
        $this->assertStringNotContainsString('0909', $doc->indexedText);
        $this->assertStringNotContainsString('demo@tiemmo.vn', $doc->indexedText);
        $this->assertGreaterThanOrEqual(5, $doc->excludedTermsCount);
    }

    public function test_auto_syncs_on_publish_rollback_and_purges_on_reference_revoke(): void
    {
        $calls = 0;
        $this->bindDeterministicEmbeddingGateway($calls);
        $headers = $this->adminHeaders();

        // Tắt Python Engine giả lập để xác nhận searchTopK tự fallback PHP mượt mà
        $this->app->instance(PythonEngineClientContract::class, new class implements PythonEngineClientContract
        {
            public function baseUrl(): string
            {
                return 'http://127.0.0.1:8001';
            }

            public function health(): array
            {
                return ['reachable' => false];
            }

            public function postJson(string $path, array $payload = [], ?int $timeoutSeconds = null): array
            {
                throw new PythonEngineException('Python offline in test', 503);
            }
        });

        $assetShared = $this->makeAsset('Shared Watercolor Ref');
        $assetCustomer = $this->makeAsset('Customer Private Ref');

        $style = VisualStyle::query()->create([
            'name'                  => 'Tem Nhãn Watercolor',
            'design_type'           => VisualDesignType::PrintLabel->value,
            'schema_version'        => '2.0',
            'dna_json'              => [
                'composition'  => ['layout_mode' => 'centered'],
                'typography'   => ['font_family_style' => 'handwritten'],
                'illustration' => ['medium' => 'watercolor'],
                'color_mood'   => ['temperature' => 'warm'],
            ],
            'draft_dna_json'        => [
                'composition'  => ['layout_mode' => 'badge'],
                'typography'   => ['font_family_style' => 'serif'],
                'illustration' => ['medium' => 'watercolor'],
                'color_mood'   => ['temperature' => 'warm'],
            ],
            'status'                => VisualStyleStatus::Active->value,
            'active_version_number' => 1,
            'version'               => 1,
            'is_enabled'            => true,
        ]);

        // Tạo version v1 để test rollback
        $versionService = app(VisualStyleVersionService::class);
        $v1 = $versionService->publishDraft($style, 'Phát hành v1', null, $style->dna_json);
        $this->assertSame(2, (int) $v1->version_number);

        // Kiểm tra đã tự động đồng bộ vector sau publishDraft
        $styleEmb = VisualStyleEmbedding::query()
            ->where('entity_type', VisualStyleEmbedding::TYPE_STYLE_DNA)
            ->where('entity_id', $style->id)
            ->first();
        $this->assertNotNull($styleEmb);
        $this->assertSame(2, (int) $styleEmb->style_version_number);
        $this->assertStringContainsString('handwritten', (string) $styleEmb->indexed_text);
        $callsAfterFirstPublish = $calls;
        $this->assertGreaterThan(0, $callsAfterFirstPublish);

        // Gắn 1 ảnh library_shared + 1 ảnh customer (case_only)
        $refService = app(VisualReferenceService::class);
        $sharedRef = $refService->createReference([
            'media_asset_id' => $assetShared->id,
            'source_type'    => VisualReferenceSource::Upload->value,
            'usage_scope'    => VisualReferenceUsageScope::LibraryShared->value,
        ]);
        $sharedRef->update(['status' => VisualReference::STATUS_READY]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $sharedRef->id,
            'reference_revision'  => 1,
            'raw_dna_json'        => ['illustration' => ['medium' => 'watercolor'], 'typography' => ['font_family_style' => 'serif']],
            'is_stale'            => false,
        ]);

        $customerRef = $refService->createReference([
            'media_asset_id' => $assetCustomer->id,
            'source_type'    => VisualReferenceSource::Customer->value,
        ]);
        $customerRef->update(['status' => VisualReference::STATUS_READY]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $customerRef->id,
            'reference_revision'  => 1,
            'raw_dna_json'        => ['illustration' => ['medium' => 'watercolor']],
            'is_stale'            => false,
        ]);

        $refService->attachToStyle($style, $sharedRef, ['role' => VisualReferenceRole::Overall->value]);
        $refService->attachToStyle($style, $customerRef, ['role' => VisualReferenceRole::Overall->value]);

        // Publish bản nháp v3 (chuyển typography -> serif) -> đồng bộ Style + sharedRef, KHÔNG index customerRef!
        $style->update([
            'draft_dna_json' => [
                'composition'  => ['layout_mode' => 'badge'],
                'typography'   => ['font_family_style' => 'serif'],
                'illustration' => ['medium' => 'minimal_line_art'],
                'color_mood'   => ['temperature' => 'warm'],
            ],
        ]);
        $v3 = $versionService->publishDraft($style->fresh(), 'Phát hành v3');
        $this->assertSame(3, (int) $v3->version_number);

        $styleEmb->refresh();
        $this->assertSame(3, (int) $styleEmb->style_version_number);
        $this->assertStringContainsString('serif', (string) $styleEmb->indexed_text);

        // Ảnh library_shared ĐƯỢC index, ảnh customer (case_only) KHÔNG BAO GIỜ được index toàn cục
        $this->assertDatabaseHas('visual_style_embeddings', [
            'entity_type' => VisualStyleEmbedding::TYPE_REFERENCE_DNA,
            'entity_id'   => $sharedRef->id,
        ]);
        $this->assertDatabaseMissing('visual_style_embeddings', [
            'entity_type' => VisualStyleEmbedding::TYPE_REFERENCE_DNA,
            'entity_id'   => $customerRef->id,
        ]);

        // Gọi lại syncStyle khi không đổi nội dung -> content_hash hit, KHÔNG gọi lại API Embedding
        $callsBeforeNoop = $calls;
        app(VisualStyleEmbeddingService::class)->syncStyle($style->fresh(), includeReferences: false);
        $this->assertSame($callsBeforeNoop, $calls);

        // Rollback về v2 (handwritten) -> tự đồng bộ lại vector về đúng phiên bản khôi phục v4
        $restored = $versionService->rollbackToVersion($style->fresh(), 2);
        $this->assertSame(4, (int) $restored->version_number);
        $styleEmb->refresh();
        $this->assertSame(4, (int) $styleEmb->style_version_number);
        $this->assertStringContainsString('handwritten', (string) $styleEmb->indexed_text);

        // Thu hồi quyền ảnh qua API POST /visual-references/{id}/revoke -> xóa ngay vector ảnh khỏi chỉ mục
        $this->withHeaders($headers)
            ->postJson("/api/v1/admin/visual-style/visual-references/{$sharedRef->id}/revoke", [
                'reason' => 'Khách yêu cầu gỡ ảnh tham khảo',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.reference.status', VisualReference::STATUS_REVOKED)
            ->assertJsonPath('data.reference.usage_scope', VisualReferenceUsageScope::CaseOnly->value)
            ->assertJsonPath('data.reference.allow_image_gen_ref', false);

        $this->assertDatabaseMissing('visual_style_embeddings', [
            'entity_type' => VisualStyleEmbedding::TYPE_REFERENCE_DNA,
            'entity_id'   => $sharedRef->id,
        ]);

        // Kiểm tra searchTopK (PHP fallback khi Python offline) tìm đúng Style watercolor
        $embService = app(VisualStyleEmbeddingService::class);
        $q = $embService->embedQueryText('watercolor handwritten warm');
        $this->assertNotNull($q);
        $hits = $embService->searchTopK(
            queryVector: $q['vector'],
            entityTypes: [VisualStyleEmbedding::TYPE_STYLE_DNA],
            designType: VisualDesignType::PrintLabel->value,
            topK: 5,
            minScore: 0.5,
        );
        $this->assertNotEmpty($hits);
        $this->assertSame($style->id, $hits[0]['visual_style_id']);
    }

    public function test_publish_and_rollback_stay_resilient_when_embedding_gateway_fails(): void
    {
        $this->app->instance(CoreAiEmbeddingContract::class, new class implements CoreAiEmbeddingContract
        {
            public function embed(AiEmbeddingRequest $req): AiEmbeddingResponse
            {
                throw new RuntimeException('Simulated Embedding provider timeout');
            }
        });

        $style = VisualStyle::query()->create([
            'name'           => 'Logo Tối Giản',
            'design_type'    => VisualDesignType::Logo->value,
            'schema_version' => '2.0',
            'dna_json'       => ['composition' => ['layout_mode' => 'centered']],
            'draft_dna_json' => ['composition' => ['layout_mode' => 'badge']],
            'status'         => VisualStyleStatus::Active->value,
            'is_enabled'     => true,
        ]);

        $versionService = app(VisualStyleVersionService::class);
        $v2 = $versionService->publishDraft($style, 'Publish despite embedding outage');

        $this->assertSame(2, (int) $v2->version_number);
        $this->assertSame(2, (int) $style->fresh()->active_version_number);
        $this->assertSame(0, VisualStyleEmbedding::query()->count());
    }
}
