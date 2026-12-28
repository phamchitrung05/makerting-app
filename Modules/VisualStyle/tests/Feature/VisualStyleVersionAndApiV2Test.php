<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Modules\Identity\Models\User;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Jobs\AnalyzeVisualReferenceJob;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleVersion;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test trọn luồng HTTP API Task 1.5:
 * nhập ảnh → crop → gắn vai trò `typography_only` → khóa `color_mood`
 * → aggregate ra diff (không đè bản active) → publish v2 → rollback v1
 * (giữ draft đang so) & chặn xung đột họa tiết khi phát hành.
 * =====================================================================
 */
class VisualStyleVersionAndApiV2Test extends TestCase
{
    use RefreshDatabase;

    private function adminHeaders(): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => 'Visual V2 Admin',
            'email'    => 'visual-v2-admin-' . uniqid('', true) . '@example.test',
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

    public function test_full_v2_api_lifecycle_reference_crop_lock_aggregate_publish_and_rollback(): void
    {
        Queue::fake();
        $headers = $this->adminHeaders();

        $asset1 = $this->makeAsset('Label Ref 1');
        $asset2 = $this->makeAsset('Font Ref 2');

        // 1. Nhập Reference #1 có yêu cầu xếp hàng phân tích async
        $ref1Res = $this->withHeaders($headers)
            ->postJson('/api/v1/admin/visual-style/visual-references', [
                'media_asset_id' => $asset1->id,
                'source_type'    => VisualReferenceSource::Upload->value,
                'run_analysis'   => true,
                'design_type'    => VisualDesignType::PrintLabel->value,
            ])
            ->assertStatus(201);
        $ref1Id = (int) $ref1Res->json('data.reference.id');
        $this->assertNotEmpty($ref1Res->json('data.task_run_id'));
        Queue::assertPushed(AnalyzeVisualReferenceJob::class, static fn (AnalyzeVisualReferenceJob $j): bool => $j->visualReferenceId === $ref1Id);

        // 2. Tạo Style v1 (kèm snapshot v1)
        $v1Dna = [
            'composition' => ['layout_mode' => 'centered'],
            'color_mood'  => ['palette_hex' => ['#F5EBD2', '#E66414'], 'temperature' => 'warm'],
            'subject_rules' => ['preserve' => ['Giữ rõ logo'], 'forbidden' => ['Không watermark']],
        ];
        $style = VisualStyle::query()->create([
            'name'                  => 'Tem Trà Sữa V2',
            'design_type'           => VisualDesignType::PrintLabel->value,
            'schema_version'        => '2.0',
            'dna_json'              => $v1Dna,
            'status'                => VisualStyleStatus::Active->value,
            'version'               => 1,
            'active_version_number' => 1,
            'is_enabled'            => true,
        ]);
        VisualStyleVersion::query()->create([
            'visual_style_id' => $style->id,
            'version_number'  => 1,
            'schema_version'  => '2.0',
            'design_type'     => VisualDesignType::PrintLabel->value,
            'dna_json'        => $v1Dna,
            'status'          => 'published',
            'published_at'    => now(),
        ]);

        // 3. Nhập Reference #2 -> đổi crop (revision tăng 2) -> có analysis mới ở revision 2
        $ref2Res = $this->withHeaders($headers)
            ->postJson('/api/v1/admin/visual-style/visual-references', [
                'media_asset_id' => $asset2->id,
                'source_type'    => VisualReferenceSource::Upload->value,
            ])
            ->assertStatus(201);
        $ref2Id = (int) $ref2Res->json('data.reference.id');

        $this->withHeaders($headers)
            ->patchJson("/api/v1/admin/visual-style/visual-references/{$ref2Id}/crop", [
                'crop_rect' => ['x' => 0.1, 'y' => 0.2, 'width' => 0.6, 'height' => 0.3],
            ])
            ->assertOk()
            ->assertJsonPath('data.reference.revision', 2);

        VisualReference::query()->whereKey($ref2Id)->update(['status' => VisualReference::STATUS_READY]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $ref2Id,
            'reference_revision'  => 2,
            'raw_dna_json'        => [
                'typography' => ['font_group' => 'handwritten', 'letter_shape' => 'rounded'],
                'color_mood' => ['palette_hex' => ['#000000', '#FFFFFF']], // không được áp dụng vì role = typography_only
            ],
            'is_stale' => false,
        ]);

        // 4. Gắn Reference #2 với vai trò `typography_only` & khóa `color_mood`
        $this->withHeaders($headers)
            ->postJson("/api/v1/admin/visual-style/styles/{$style->id}/references", [
                'visual_reference_id' => $ref2Id,
                'role'                => VisualReferenceRole::TypographyOnly->value,
            ])
            ->assertOk()
            ->assertJsonPath('data.role', 'typography_only');

        $this->withHeaders($headers)
            ->patchJson("/api/v1/admin/visual-style/styles/{$style->id}/locks", [
                'field_locks_json' => ['color_mood' => true],
            ])
            ->assertOk();

        // 5. Tổng hợp nháp -> bản active chưa đổi, diff có typography.font_group
        $aggRes = $this->withHeaders($headers)
            ->postJson("/api/v1/admin/visual-style/styles/{$style->id}/aggregate")
            ->assertOk();
        $this->assertSame('handwritten', $aggRes->json('data.draft_dna.typography.font_group'));
        $this->assertSame(['#F5EBD2', '#E66414'], $aggRes->json('data.draft_dna.color_mood.palette_hex'));
        $this->assertNull($style->fresh()->dna_json['typography'] ?? null);

        // 6. Phát hành bản nháp thành v2
        $this->withHeaders($headers)
            ->postJson("/api/v1/admin/visual-style/styles/{$style->id}/publish", [
                'change_note' => 'Áp dụng kiểu chữ viết tay từ ảnh #2',
            ])
            ->assertOk()
            ->assertJsonPath('data.version.version_number', 2)
            ->assertJsonPath('data.style.active_version_number', 2);

        $style->refresh();
        $this->assertSame('handwritten', $style->dna_json['typography']['font_group']);
        $this->assertNull($style->draft_dna_json);

        // 7. Gỡ ảnh #2 khỏi Style -> giữ nguyên ảnh gốc trong kho `visual_references`
        $this->withHeaders($headers)
            ->deleteJson("/api/v1/admin/visual-style/styles/{$style->id}/references/{$ref2Id}")
            ->assertOk();
        $this->assertDatabaseHas('visual_references', ['id' => $ref2Id]);
        $this->assertDatabaseMissing('visual_style_references', [
            'visual_style_id'     => $style->id,
            'visual_reference_id' => $ref2Id,
        ]);

        // 8. Giả lập đang có bản nháp dở -> Rollback về v1 -> active trở về v1 (ghi audit v3), draft KHÔNG bị mất!
        $pendingDraft = ['typography' => ['font_group' => 'brush_script']];
        $style->forceFill(['draft_dna_json' => $pendingDraft])->save();

        $this->withHeaders($headers)
            ->postJson("/api/v1/admin/visual-style/styles/{$style->id}/rollback/1")
            ->assertOk()
            ->assertJsonPath('data.version.version_number', 3)
            ->assertJsonPath('data.style.active_version_number', 3);

        $style->refresh();
        $this->assertArrayNotHasKey('typography', $style->dna_json);
        $this->assertSame($pendingDraft, $style->draft_dna_json);

        // 9. Danh sách phiên bản trả đủ 3 bản (v3, v2, v1)
        $this->withHeaders($headers)
            ->getJson("/api/v1/admin/visual-style/styles/{$style->id}/versions")
            ->assertOk()
            ->assertJsonCount(3, 'data.items');
    }

    public function test_publish_rejects_conflicting_decoration_motifs(): void
    {
        $headers = $this->adminHeaders();
        $style = VisualStyle::query()->create([
            'name'        => 'Conflict Test',
            'design_type' => VisualDesignType::PrintLabel->value,
            'status'      => VisualStyleStatus::Draft->value,
        ]);

        $this->withHeaders($headers)
            ->postJson("/api/v1/admin/visual-style/styles/{$style->id}/publish", [
                'dna_json' => [
                    'decoration' => [
                        'required_motifs' => ['Trái tim'],
                        'excluded_motifs' => ['trái tim'],
                    ],
                ],
            ])
            ->assertStatus(422);
    }
}
