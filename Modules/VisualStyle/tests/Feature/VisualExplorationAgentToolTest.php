<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Laravel\Ai\Tools\Request as ToolRequest;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Tools\AuthorizedSdkToolWrapper;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Identity\Models\User;
use Modules\VisualStyle\Ai\Tools\ProposeVisualExplorationPackTool;
use Modules\VisualStyle\Ai\Tools\ResolveVisualStyleMixTool;
use Modules\VisualStyle\Ai\Tools\SelectVisualTasteVariantTool;
use Modules\VisualStyle\Enums\VisualExplorationPackStatus;
use Modules\VisualStyle\Jobs\GenerateVisualExplorationVariantJob;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleMix;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Test 2 công cụ của AI Art Director: lập nhiều phương án
 * (`visual_style.propose_exploration_pack`) và chốt phương án
 * (`visual_style.select_taste_variant`).
 * =====================================================================
 */
class VisualExplorationAgentToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([GenerateVisualExplorationVariantJob::class]);
    }

    /** CHỨC NĂNG: Mặc định chỉ lập công thức; chỉ `generate_images = true` mới xếp hàng tạo ảnh. */
    public function test_propose_only_queues_paid_images_when_explicitly_requested(): void
    {
        $this->seedStyles();

        $planned = $this->propose(['case_id' => 'chat-1', 'brief_text' => 'Tem nhãn trà sen']);
        $this->assertTrue($planned['ok']);
        $this->assertGreaterThanOrEqual(2, count($planned['variants']));
        $this->assertFalse($planned['images_queued']);
        Bus::assertNotDispatched(GenerateVisualExplorationVariantJob::class);

        // Chuỗi "true" không phải boolean: không được tự hiểu là đồng ý trả phí.
        $this->assertFalse($this->propose(['case_id' => 'chat-1', 'brief_text' => 'Tem nhãn trà sen', 'generate_images' => 'true'])['images_queued']);
        Bus::assertNotDispatched(GenerateVisualExplorationVariantJob::class);

        $queued = $this->propose(['case_id' => 'chat-2', 'brief_text' => 'Tem nhãn trà sen', 'generate_images' => true]);
        $this->assertTrue($queued['images_queued']);
        $this->assertNotEmpty($queued['task_run_id']);
        Bus::assertDispatched(GenerateVisualExplorationVariantJob::class);
    }

    /** CHỨC NĂNG: Dữ liệu Agent bịa (mã khách, loại, chiến lược) bị từ chối và không ghi bộ phương án. */
    public function test_propose_rejects_invalid_arguments_without_creating_pack(): void
    {
        $this->seedStyles();
        $base = ['case_id' => 'chat-3', 'brief_text' => 'Tem nhãn trà sen'];

        foreach ([['customer_id' => 999999], ['strategy' => 'mega_50'], ['design_type' => 'banner'], ['brief_text' => '  ']] as $bad) {
            $result = $this->propose([...$base, ...$bad]);
            $this->assertFalse($result['ok']);
            $this->assertSame('invalid_input', $result['error']);
        }
        $this->assertSame(0, VisualExplorationPack::query()->count());
    }

    /** CHỨC NĂNG: "nền mẫu B chữ mẫu A" khóa đúng công thức; Vòng 2 qua `resolve_mix` vẫn giữ công thức đó. */
    public function test_select_locks_hybrid_formula_and_round_two_keeps_it(): void
    {
        $this->seedStyles();
        $this->propose(['case_id' => 'chat-4', 'brief_text' => 'Tem nhãn trà sen']);
        $pack = VisualExplorationPack::query()->forCase('chat-4')->with('variants.mix')->first();
        [$a, $b] = [$pack->variants[0], $pack->variants[1]];

        $result = $this->select(['case_id' => 'chat-4', 'slot_code' => 'b', 'hybrid_sections_json' => '{"typography":"A"}', 'feedback' => 'Thích B']);
        $this->assertTrue($result['ok']);
        $this->assertSame('B', $result['selected_slot']);
        $this->assertSame(VisualExplorationPackStatus::Selected, $pack->fresh()->status);

        $locked = VisualStyleMix::query()->findOrFail($result['mix_id'])->resolved_dna_json;
        $this->assertEquals($a->mix->resolved_dna_json['typography'], $locked['typography']);
        $this->assertEquals($b->mix->resolved_dna_json['composition'], $locked['composition']);

        $next = json_decode(app(ResolveVisualStyleMixTool::class)->executeResolveMix(
            ['case_id' => 'chat-4', 'brief_text' => 'Tạo bản cuối'],
            new AgentExecutionContext(userId: null),
        ), true);
        $this->assertEquals($locked['typography'], $next['prompt_payload']['dna']['typography']);
        $this->assertEquals($locked['composition'], $next['prompt_payload']['dna']['composition']);
    }

    /** CHỨC NĂNG: Sai ca, sai mẫu hoặc `pack_id` của ca khác đều bị từ chối, không chốt nhầm. */
    public function test_select_refuses_unknown_slot_and_pack_of_another_case(): void
    {
        $this->seedStyles();
        $this->propose(['case_id' => 'khach-a', 'brief_text' => 'Tem nhãn trà sen']);
        $other = $this->propose(['case_id' => 'khach-b', 'brief_text' => 'Tem nhãn trà sen']);

        $this->assertSame('variant_not_found', $this->select(['case_id' => 'khach-a', 'slot_code' => 'Z'])['error']);
        $this->assertSame('pack_not_found', $this->select(['case_id' => 'khong-co', 'slot_code' => 'A'])['error']);
        $this->assertSame('pack_not_found', $this->select(['case_id' => 'khach-a', 'slot_code' => 'A', 'pack_id' => $other['pack_id']])['error']);
        $this->assertSame(0, VisualExplorationPack::query()->where('status', VisualExplorationPackStatus::Selected->value)->count());
    }

    /** CHỨC NĂNG: Người chỉ có quyền xem không gọi được 2 công cụ. */
    public function test_view_only_user_is_denied(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::query()->create(['name' => 'Chỉ xem', 'email' => 'xem@example.test', 'password' => bcrypt('x')]);
        Permission::findOrCreate('visual.style.create', 'admin');
        Permission::findOrCreate('visual.style.view', 'admin');
        $user->givePermissionTo('visual.style.view');

        foreach ([new ProposeVisualExplorationPackTool(), new SelectVisualTasteVariantTool()] as $tool) {
            $wrapper = new AuthorizedSdkToolWrapper($tool, new AgentExecutionContext(userId: $user->id), new ToolTraceCollector());
            $result = json_decode((string) $wrapper->handle(new ToolRequest(['case_id' => 'c', 'brief_text' => 'x', 'slot_code' => 'A'])), true);
            $this->assertSame('permission_denied', $result['error']);
        }
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function propose(array $args): array
    {
        return json_decode((new ProposeVisualExplorationPackTool())->executePropose($args, new AgentExecutionContext(userId: null)), true);
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function select(array $args): array
    {
        return json_decode((new SelectVisualTasteVariantTool())->executeSelect($args, new AgentExecutionContext(userId: null)), true);
    }

    /** CHỨC NĂNG: Tạo 2 Style tem nhãn khác nhau để bộ phương án có ít nhất 2 mẫu. */
    private function seedStyles(): void
    {
        foreach (['serif' => 'arched_frame', 'sans' => 'clean_grid'] as $font => $frame) {
            VisualStyle::query()->create([
                'name'           => "Trà sen {$font}",
                'description'    => 'tem nhãn trà sen',
                'schema_version' => '2.0',
                'design_type'    => 'print_label',
                'status'         => 'active',
                'is_enabled'     => true,
                'dna_json'       => ['typography' => ['style' => $font], 'composition' => ['framing' => $frame]],
            ]);
        }
    }
}
