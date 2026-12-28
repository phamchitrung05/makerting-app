<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\Identity\Models\User;
use Modules\VisualStyle\Ai\Presets\VisualStyleArtDirectorPreset;
use Modules\VisualStyle\Ai\Tools\SearchVisualStyleTool;
use Modules\VisualStyle\DTOs\VisualStyleMatchResultDto;
use Modules\VisualStyle\Enums\VisualMatchDecision;
use Modules\VisualStyle\Enums\VisualMatchFeedbackReason;
use Modules\VisualStyle\Enums\VisualMatchQueryMode;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualMatch;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\Benchmark\VisualStylePilotDatasetService;
use Modules\VisualStyle\Services\Governance\VisualStyleAutoSelectPolicyService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 3.4 — Công tắc Tự chọn Style độc lập
 * theo từng Agent (mặc định tắt, ca sát điểm/mơ hồ ép duyệt tay) &
 * Quét/Duyệt/Từ chối Phiếu Đề xuất tách Biến thể mới (tạo Nháp, không sửa gốc).
 * =====================================================================
 */
class VisualStyleGovernanceTest extends TestCase
{
    use RefreshDatabase;

    /** @param list<string> $permissions */
    private function admin(array $permissions): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => 'Governance Tester',
            'email'    => 'gov-' . uniqid('', true) . '@example.test',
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

    public function test_auto_select_policy_defaults_off_and_guards_ambiguous_or_close_score_cases(): void
    {
        /** @var VisualStyleAutoSelectPolicyService $policyService */
        $policyService = app(VisualStyleAutoSelectPolicyService::class);
        $manager = $this->admin(['visual.style.view', 'visual.style.manage']);

        $clearMatch = new VisualStyleMatchResultDto(
            matchId: 1,
            queryMode: 'text',
            decision: VisualMatchDecision::Matched->value,
            candidates: [
                ['style_id' => 10, 'style_version' => 2, 'normalized_score' => 0.92],
                ['style_id' => 11, 'style_version' => 1, 'normalized_score' => 0.60],
            ],
            parsedBrief: [],
            activeChannels: ['description', 'dna_traits'],
            disabledChannels: [],
            conflicts: [],
            clarificationQuestions: [],
            elapsedMs: 12.0,
        );

        // 1. Mặc định TẮT -> không tự chọn
        $evalOff = $policyService->evaluateAutoSelect(VisualStyleArtDirectorPreset::CODE, $clearMatch);
        $this->assertFalse($evalOff['auto_selected']);
        $this->assertTrue($evalOff['requires_human_review']);

        // 2. Bật riêng cho art_director qua REST API (agent khác vẫn giữ TẮT độc lập)
        $this->withHeaders($this->headers($manager))
            ->putJson('/api/v1/admin/visual-style/agent-policies/' . VisualStyleArtDirectorPreset::CODE, [
                'agent_label'            => 'Art Director Fast Mode',
                'auto_select_enabled'    => true,
                'min_top1_score'         => 0.75,
                'min_score_gap'          => 0.15,
                'require_zero_conflicts' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.auto_select_enabled', true);

        // Ca rõ ràng (0.92 vs 0.60, gap = 0.32 >= 0.15) -> được tự chọn trên art_director
        $evalOn = $policyService->evaluateAutoSelect(VisualStyleArtDirectorPreset::CODE, $clearMatch);
        $this->assertTrue($evalOn['auto_selected']);
        $this->assertFalse($evalOn['requires_human_review']);
        $this->assertSame(10, $evalOn['auto_selected_style_id']);

        // Agent khác (chưa bật) vẫn phải duyệt tay
        $evalOtherAgent = $policyService->evaluateAutoSelect('omni_inbox.luxury_packaging', $clearMatch);
        $this->assertFalse($evalOtherAgent['auto_selected']);
        $this->assertTrue($evalOtherAgent['requires_human_review']);

        // Ca sát điểm (0.85 vs 0.78, gap = 0.07 < 0.15) -> tự hạ về duyệt tay dù đã bật công tắc!
        $closeScoreMatch = new VisualStyleMatchResultDto(
            matchId: 2,
            queryMode: 'text',
            decision: VisualMatchDecision::Matched->value,
            candidates: [
                ['style_id' => 10, 'style_version' => 2, 'normalized_score' => 0.85],
                ['style_id' => 11, 'style_version' => 1, 'normalized_score' => 0.78],
            ],
            parsedBrief: [],
            activeChannels: ['description', 'dna_traits'],
            disabledChannels: [],
            conflicts: [],
            clarificationQuestions: [],
            elapsedMs: 11.0,
        );
        $evalClose = $policyService->evaluateAutoSelect(VisualStyleArtDirectorPreset::CODE, $closeScoreMatch);
        $this->assertFalse($evalClose['auto_selected']);
        $this->assertTrue($evalClose['requires_human_review']);
        $this->assertStringContainsString('sát điểm', (string) $evalClose['review_reason']);
    }

    public function test_search_tool_embeds_auto_select_decision_in_response(): void
    {
        /** @var VisualStylePilotDatasetService $dataset */
        $dataset = app(VisualStylePilotDatasetService::class);
        $dataset->seedCorpus(syncEmbeddings: false);

        $tool = new SearchVisualStyleTool;
        $ctx = new AgentExecutionContext(userId: 1, variables: ['agent_code' => VisualStyleArtDirectorPreset::CODE]);

        $raw = $tool->executeSearch([
            'query_text'  => 'tem màu nước watercolor loang mềm nền giấy kem chữ viết tay',
            'design_type' => 'print_label',
        ], $ctx);

        $decoded = json_decode($raw, true);
        $this->assertTrue($decoded['ok']);
        $this->assertArrayHasKey('auto_select', $decoded);
        $this->assertFalse($decoded['auto_select']['auto_selected']);
        $this->assertTrue($decoded['auto_select']['requires_human_review']);
    }

    public function test_variant_proposal_requires_multiple_distinct_cases_and_approve_creates_draft_without_mutating_base(): void
    {
        /** @var VisualStylePilotDatasetService $dataset */
        $dataset = app(VisualStylePilotDatasetService::class);
        $seeded = $dataset->seedCorpus(syncEmbeddings: false);
        /** @var VisualStyle $watercolor */
        $watercolor = $seeded['styles']['watercolor-food'];
        $baseDnaBefore = $watercolor->dna_json;

        $viewer = $this->admin(['visual.style.view']);
        $manager = $this->admin(['visual.style.view', 'visual.style.manage']);

        // Chỉ 1 khách (1 case_id) phàn nàn 3 lần + 3 ca sửa SĐT -> KHÔNG được tạo đề xuất!
        for ($i = 0; $i < 3; $i++) {
            VisualMatch::query()->create([
                'case_id'         => 'single-customer-case',
                'query_mode'      => VisualMatchQueryMode::Hybrid,
                'design_type'     => 'print_label',
                'decision'        => VisualMatchDecision::Matched,
                'candidates_json' => [['style_id' => $watercolor->id, 'style_name' => $watercolor->name]],
                'feedback_reason' => VisualMatchFeedbackReason::WrongStyle,
                'feedback_note'   => 'Thích nền tối sang trọng',
            ]);
            VisualMatch::query()->create([
                'case_id'         => "phone-edit-case-{$i}",
                'query_mode'      => VisualMatchQueryMode::Hybrid,
                'design_type'     => 'print_label',
                'decision'        => VisualMatchDecision::Matched,
                'candidates_json' => [['style_id' => $watercolor->id, 'style_name' => $watercolor->name]],
                'feedback_reason' => VisualMatchFeedbackReason::CustomerChangedMind,
                'feedback_note'   => 'Chỉ sửa SĐT',
            ]);
        }

        // Quyền view không được scan
        $this->withHeaders($this->headers($viewer))
            ->postJson('/api/v1/admin/visual-style/variant-proposals/scan')
            ->assertForbidden();

        auth()->forgetGuards();
        $this->withHeaders($this->headers($manager))
            ->postJson('/api/v1/admin/visual-style/variant-proposals/scan', ['min_distinct_cases' => 3])
            ->assertOk()
            ->assertJsonCount(0, 'data.created_or_updated');

        // Thêm 2 ca độc lập nữa báo `wrong_style` cùng chiều nền tối (tổng 3 case khác nhau)
        foreach (['case-dark-02', 'case-dark-03'] as $caseId) {
            VisualMatch::query()->create([
                'case_id'         => $caseId,
                'query_mode'      => VisualMatchQueryMode::Hybrid,
                'design_type'     => 'print_label',
                'decision'        => VisualMatchDecision::Matched,
                'candidates_json' => [['style_id' => $watercolor->id, 'style_name' => $watercolor->name]],
                'feedback_reason' => VisualMatchFeedbackReason::WrongStyle,
                'feedback_note'   => 'Muốn màu nước nền tối chữ vàng sang trọng',
            ]);
        }

        $scanRes = $this->withHeaders($this->headers($manager))
            ->postJson('/api/v1/admin/visual-style/variant-proposals/scan', ['min_distinct_cases' => 3])
            ->assertOk()
            ->assertJsonCount(1, 'data.created_or_updated')
            ->assertJsonPath('data.created_or_updated.0.base_style_id', $watercolor->id)
            ->assertJsonPath('data.created_or_updated.0.distinct_case_count', 3)
            ->assertJsonPath('data.created_or_updated.0.status', 'pending');

        $proposalId = (int) $scanRes->json('data.created_or_updated.0.id');

        // Duyệt đề xuất -> sinh Style MỚI ở trạng thái `draft` (`is_enabled = false`), Style gốc bất biến!
        $approveRes = $this->withHeaders($this->headers($manager))
            ->postJson("/api/v1/admin/visual-style/variant-proposals/{$proposalId}/approve", [
                'review_note' => 'Duyệt tách bản nháp kiểm tra trước khi phát hành.',
            ])
            ->assertOk()
            ->assertJsonPath('data.proposal.status', 'approved')
            ->assertJsonPath('data.created_style.status', VisualStyleStatus::Draft->value)
            ->assertJsonPath('data.created_style.is_enabled', false);

        $createdStyleId = (int) $approveRes->json('data.created_style.id');
        $this->assertNotSame($watercolor->id, $createdStyleId);

        $watercolor->refresh();
        $this->assertSame($baseDnaBefore, $watercolor->dna_json);
    }
}
