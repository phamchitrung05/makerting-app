<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Models\User;
use Modules\VisualStyle\Enums\VisualMatchDecision;
use Modules\VisualStyle\Enums\VisualMatchFeedbackReason;
use Modules\VisualStyle\Enums\VisualMatchQueryMode;
use Modules\VisualStyle\Models\VisualMatch;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\Benchmark\VisualStylePilotDatasetService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 3.3 — Vòng Phản hồi Nhân viên trên
 * `visual_matches` (`POST /visual-matches/{id}/feedback`, `GET /visual-matches`,
 * `GET /visual-matches/metrics`), bảo đảm phân tách 5 lý do & bất biến Style gốc.
 * =====================================================================
 */
class VisualMatchFeedbackApiTest extends TestCase
{
    use RefreshDatabase;

    /** @param list<string> $permissions */
    private function admin(array $permissions): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => 'Feedback Tester',
            'email'    => 'feedback-' . uniqid('', true) . '@example.test',
            'password' => Hash::make('secret123'),
        ]);
        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'admin');
        }
        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    /** @return array<string, string> */
    private function headers(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    public function test_feedback_endpoints_enforce_permissions_and_validation(): void
    {
        $noPerms = $this->admin([]);
        $viewerOnly = $this->admin(['visual.style.view']);
        $creator = $this->admin(['visual.style.view', 'visual.style.create']);

        $match = VisualMatch::query()->create([
            'case_id'    => 'case-perm-01',
            'query_mode' => VisualMatchQueryMode::Text,
            'decision'   => VisualMatchDecision::Matched,
        ]);

        $this->withHeaders($this->headers($noPerms))
            ->getJson('/api/v1/admin/visual-style/visual-matches')
            ->assertForbidden();

        auth()->forgetGuards();
        $this->withHeaders($this->headers($viewerOnly))
            ->postJson("/api/v1/admin/visual-style/visual-matches/{$match->id}/feedback", [
                'feedback_reason' => VisualMatchFeedbackReason::WrongStyle->value,
            ])
            ->assertForbidden();

        // Thiếu cả feedback_reason lẫn selected_style_id -> 422
        auth()->forgetGuards();
        $this->withHeaders($this->headers($creator))
            ->postJson("/api/v1/admin/visual-style/visual-matches/{$match->id}/feedback", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['feedback_reason']);
    }

    public function test_feedback_distinguishes_wrong_style_from_phone_edit_and_never_mutates_style(): void
    {
        /** @var VisualStylePilotDatasetService $dataset */
        $dataset = app(VisualStylePilotDatasetService::class);
        $seeded = $dataset->seedCorpus(syncEmbeddings: false);
        /** @var VisualStyle $watercolor */
        $watercolor = $seeded['styles']['watercolor-food'];
        /** @var VisualStyle $minimal */
        $minimal = $seeded['styles']['minimal-typography'];

        $originalDna = $watercolor->dna_json;
        $originalVersion = $watercolor->active_version_number;

        $admin = $this->admin(['visual.style.view', 'visual.style.create']);

        $matchWrongStyle = VisualMatch::query()->create([
            'case_id'         => 'case-fb-01',
            'query_mode'      => VisualMatchQueryMode::Hybrid,
            'design_type'     => 'print_label',
            'query_text'      => 'Nhãn nước ép xoài nền tối',
            'decision'        => VisualMatchDecision::Matched,
            'candidates_json' => [['style_id' => $watercolor->id, 'style_name' => $watercolor->name, 'normalized_score' => 0.85]],
            'elapsed_ms'      => 18.5,
        ]);

        $matchPhoneEdit = VisualMatch::query()->create([
            'case_id'         => 'case-fb-02',
            'query_mode'      => VisualMatchQueryMode::Hybrid,
            'design_type'     => 'print_label',
            'query_text'      => 'Giữ nguyên mẫu, chỉ sửa số điện thoại 0909888777',
            'decision'        => VisualMatchDecision::Matched,
            'candidates_json' => [['style_id' => $watercolor->id, 'style_name' => $watercolor->name, 'normalized_score' => 0.92]],
            'elapsed_ms'      => 14.0,
        ]);

        // 1. Phản hồi `wrong_style` -> tính vào style_rejection_count & ghi nhận đổi sang minimal
        $this->withHeaders($this->headers($admin))
            ->postJson("/api/v1/admin/visual-style/visual-matches/{$matchWrongStyle->id}/feedback", [
                'feedback_reason'   => VisualMatchFeedbackReason::WrongStyle->value,
                'feedback_note'     => 'Khách muốn nền tối tối giản chứ không phải màu nước',
                'selected_style_id' => $minimal->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.feedback_reason', 'wrong_style')
            ->assertJsonPath('data.counts_as_style_rejection', true)
            ->assertJsonPath('data.selected_style_id', $minimal->id);

        // 2. Phản hồi sửa SĐT (`customer_changed_mind`) -> KHÔNG tính là từ chối phong cách
        $this->withHeaders($this->headers($admin))
            ->postJson("/api/v1/admin/visual-style/visual-matches/{$matchPhoneEdit->id}/feedback", [
                'feedback_reason'   => VisualMatchFeedbackReason::CustomerChangedMind->value,
                'feedback_note'     => 'Khách chỉ đổi số điện thoại trên nhãn',
                'selected_style_id' => $watercolor->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.feedback_reason', 'customer_changed_mind')
            ->assertJsonPath('data.counts_as_style_rejection', false);

        // 3. Kiểm tra thống kê KPI: tổng 2 feedback, chỉ 1 style_rejection (50%), 1 non-style
        $this->withHeaders($this->headers($admin))
            ->getJson('/api/v1/admin/visual-style/visual-matches/metrics')
            ->assertOk()
            ->assertJsonPath('data.metrics.total_matches', 2)
            ->assertJsonPath('data.metrics.feedback_total', 2)
            ->assertJsonPath('data.metrics.style_rejection_count', 1)
            ->assertJsonPath('data.metrics.non_style_feedback_count', 1)
            ->assertJsonPath('data.metrics.style_rejection_rate', 50)
            ->assertJsonPath('data.metrics.top_rejected_styles.0.style_id', $watercolor->id)
            ->assertJsonPath('data.metrics.top_rejected_styles.0.wrong_style_count', 1);

        // 4. Lọc chỉ lấy các ca bị đánh sai phong cách
        $this->withHeaders($this->headers($admin))
            ->getJson('/api/v1/admin/visual-style/visual-matches?only_style_rejections=1')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.id', $matchWrongStyle->id);

        // 5. Tuyệt đối KHÔNG làm thay đổi DNA hay phiên bản của Style gốc trong kho
        $watercolor->refresh();
        $this->assertSame($originalDna, $watercolor->dna_json);
        $this->assertSame($originalVersion, $watercolor->active_version_number);
    }
}
