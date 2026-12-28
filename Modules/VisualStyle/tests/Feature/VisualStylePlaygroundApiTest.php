<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Models\User;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\Matching\VisualBriefSignalParser;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test REST API Playground (Task 2.5 & ca xuyên
 * suốt `CHÚT` Task 2.6):
 * - `POST /api/v1/admin/visual-style/styles/match`
 * - `POST /api/v1/admin/visual-style/styles/mix/resolve`
 * - `GET  /api/v1/admin/visual-style/styles/mixes/{caseId}`
 * - `POST /api/v1/admin/visual-style/styles/mixes/{mix}/lock`
 * =====================================================================
 */
class VisualStylePlaygroundApiTest extends TestCase
{
    use RefreshDatabase;

    private function authHeaders(array $permissions = ['visual.style.view', 'visual.style.create']): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => 'Playground Tester',
            'email'    => 'playground-' . uniqid('', true) . '@example.test',
            'password' => Hash::make('secret123'),
        ]);

        foreach ($permissions as $perm) {
            Permission::findOrCreate($perm, 'admin');
            $user->givePermissionTo($perm);
        }

        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    public function test_playground_endpoints_require_permissions(): void
    {
        $headers = $this->authHeaders([]);

        $this->postJson('/api/v1/admin/visual-style/styles/match', ['query_text' => 'tem nhãn'], $headers)
            ->assertStatus(403);
        $this->postJson('/api/v1/admin/visual-style/styles/mix/resolve', ['case_id' => 'c-1'], $headers)
            ->assertStatus(403);
        $this->getJson('/api/v1/admin/visual-style/styles/mixes/c-1', $headers)
            ->assertStatus(403);
    }

    public function test_playground_chut_end_to_end_match_resolve_lock_and_phone_edit_api(): void
    {
        $headers = $this->authHeaders(['visual.style.view', 'visual.style.create']);
        /** @var VisualBriefSignalParser $parser */
        $parser = app(VisualBriefSignalParser::class);

        $coffeeStyle = VisualStyle::query()->create([
            'name'                  => 'Nhãn Cà Phê Màu Nước Viết Tay',
            'description'           => 'Nhãn dán vẽ màu nước thủ công, chữ viết tay mộc mạc ấm áp',
            'schema_version'        => '2.0',
            'design_type'           => VisualDesignType::PrintLabel->value,
            'status'                => VisualStyleStatus::Active->value,
            'is_enabled'            => true,
            'active_version_number' => 2,
            'dna_json'              => [
                'composition'        => ['framing' => 'centered_label'],
                'camera'             => ['lens_type' => '50mm', 'photography_style' => 'editorial'],
                'color_mood'         => ['temperature' => 'warm', 'palette_hex' => ['#8B5E3C', '#E8D6BE']],
                'typography'         => ['style' => 'handwritten', 'weight' => 'medium'],
                'illustration'       => ['medium' => 'watercolor', 'line_style' => 'soft_brush'],
                'decoration'         => ['density' => 'botanical'],
                'content_exclusions' => ['brand_names' => ['Cà Phê Mộc'], 'contact_info' => ['0901112222']],
            ],
        ]);

        VisualStyle::query()->create([
            'name'           => 'Nhãn Dâu Tối Giản Nền Hồng',
            'description'    => 'Nhãn dán đồ họa phẳng nền hồng pastel tối giản',
            'schema_version' => '2.0',
            'design_type'    => VisualDesignType::PrintLabel->value,
            'status'         => VisualStyleStatus::Active->value,
            'is_enabled'     => true,
            'dna_json'       => [
                'color_mood'   => ['temperature' => 'pastel', 'palette_hex' => ['#F7B2C4', '#FCE4EC']],
                'typography'   => ['style' => 'sans'],
                'illustration' => ['medium' => 'flat_vector'],
                'decoration'   => ['density' => 'minimal'],
            ],
        ]);

        // Khách gửi ảnh nhãn dâu nền hồng nhưng nét màu nước + chữ viết tay
        $asset = MediaAsset::query()->create([
            'kind'            => MediaAsset::KIND_IMAGE,
            'visibility'      => MediaAsset::VISIBILITY_PUBLIC,
            'folder'          => 'visual-styles',
            'title'           => 'Nhan Dau Hong',
            'checksum_sha256' => hash('sha256', uniqid('dau', true)),
        ]);
        $ref = VisualReference::query()->create([
            'media_asset_id'      => $asset->id,
            'usage_scope'         => VisualReferenceUsageScope::CaseOnly->value,
            'status'              => VisualReference::STATUS_READY,
            'python_metrics_json' => [
                'palette' => [
                    ['hex' => '#F7B2C4', 'lab' => $parser->hexToLab('#F7B2C4'), 'ratio' => 0.7],
                ],
            ],
        ]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $ref->id,
            'reference_revision'  => 1,
            'is_stale'            => false,
            'raw_dna_json'        => [
                'color_mood'         => ['temperature' => 'pastel', 'palette_hex' => ['#F7B2C4']],
                'typography'         => ['style' => 'handwritten', 'weight' => 'medium'],
                'illustration'       => ['medium' => 'watercolor', 'line_style' => 'soft_brush'],
                'decoration'         => ['density' => 'botanical'],
                'content_exclusions' => ['brand_names' => ['Sữa Dâu Cute'], 'characters_or_mascots' => ['bé dâu']],
            ],
        ]);

        // 1. POST /styles/match (chế độ hybrid — ca CHÚT)
        $matchRes = $this->postJson('/api/v1/admin/visual-style/styles/match', [
            'case_id'            => 'api-case-chut',
            'query_text'         => 'kiểu chữ và nét vẽ như ảnh nhãn dâu này, đổi sang xoài, nền be, bỏ nhân vật, tên CHÚT lớn hơn, khổ 4x7cm',
            'query_reference_id' => $ref->id,
            'design_type'        => VisualDesignType::PrintLabel->value,
        ], $headers)->assertOk();

        $matchRes->assertJsonPath('data.query_mode', 'hybrid')
            ->assertJsonPath('data.decision', 'matched')
            ->assertJsonPath('data.candidates.0.style_id', $coffeeStyle->id);
        $this->assertArrayHasKey('color_lab', $matchRes->json('data.disabled_channels'));

        // 2. POST /styles/mix/resolve
        $mixRes = $this->postJson('/api/v1/admin/visual-style/styles/mix/resolve', [
            'case_id'       => 'api-case-chut',
            'style_id'      => $coffeeStyle->id,
            'design_type'   => VisualDesignType::PrintLabel->value,
            'brief_text'    => 'đổi sang xoài, nền be, bỏ nhân vật, tên CHÚT lớn hơn, khổ 4x7cm',
            'brief'         => ['brand_name' => 'CHÚT', 'product_name' => 'TRÀ SỮA HẠT', 'phone' => '0901234567'],
            'print_profile' => ['width_mm' => 40, 'height_mm' => 70, 'bleed_mm' => 2],
        ], $headers)->assertOk();

        $mixRes->assertJsonPath('data.brief_version', 1)
            ->assertJsonPath('data.style_id', $coffeeStyle->id)
            ->assertJsonPath('data.resolved_dna.composition.target_size_mm', '40x70');
        $this->assertArrayNotHasKey('lens_type', $mixRes->json('data.resolved_dna.camera') ?? []);
        $mixId = (int) $mixRes->json('data.mix_id');

        // 3. POST /styles/mixes/{mix}/lock
        $this->postJson("/api/v1/admin/visual-style/styles/mixes/{$mixId}/lock", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.locked_by_user', true)
            ->assertJsonPath('data.status', 'locked');

        // 4. Khách chỉ sửa số điện thoại -> giữ nguyên 100% Style & bố cục
        $v2Res = $this->postJson('/api/v1/admin/visual-style/styles/mix/resolve', [
            'case_id'    => 'api-case-chut',
            'brief_text' => 'giữ nguyên, chỉ sửa số điện thoại thành 0988777666',
        ], $headers)->assertOk();

        $v2Res->assertJsonPath('data.brief_version', 2)
            ->assertJsonPath('data.preserved_previous_layout', true)
            ->assertJsonPath('data.style_id', $coffeeStyle->id)
            ->assertJsonPath('data.brief.phone', '0988777666');

        // 5. GET /styles/mixes/{caseId}
        $this->getJson('/api/v1/admin/visual-style/styles/mixes/api-case-chut', $headers)
            ->assertOk()
            ->assertJsonPath('data.count', 2)
            ->assertJsonPath('data.items.0.brief_version', 2)
            ->assertJsonPath('data.items.1.status', 'superseded');
    }
}
