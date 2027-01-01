<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\Identity\Models\User;
use Modules\VisualStyle\Ai\Tools\ProposeVisualExplorationPackTool;
use Modules\VisualStyle\Ai\Tools\ResolveVisualStyleMixTool;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra API đọc màu và hai công cụ phối của Art Director.
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp() / login() / styles(): cô lập mạng, tạo tài khoản và mẫu thử.
 * - test_read() / test_fallback() / test_access() / test_validation(): kiểm tra API.
 * - test_no_implicit_ai(): không gọi AI khi tìm, phối hoặc lập bộ mẫu.
 * - test_tools() / test_empty_intent() / test_omitted_arguments() / test_invalid_tools(): kiểm tra bản phối và từ chối dữ liệu sai.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JSON mẫu và phản hồi giả của gateway.
 * - OUTPUT: Trạng thái HTTP, nội dung trả về và bản ghi SQLite trong bộ nhớ.
 * =====================================================================
 */
class VisualColorIntentApiTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/admin/visual-style/';
    private const READ = self::API.'styles/color-intent/read';

    /** CHỨC NĂNG: Cô lập mạng và hàng đợi. INPUT: Không. OUTPUT: Môi trường thử. */
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['visualstyle.color_intent.enabled' => true]);
        $this->mock(VisualStyleEmbeddingService::class)->shouldReceive('isEnabled')->andReturnFalse();
    }

    /** CHỨC NĂNG: Tạo phiên. INPUT: Quyền xem. OUTPUT: Người dùng thử trên SQLite. */
    private function login(bool $allowed = true): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::create(['name' => 'Thử màu', 'email' => 'mau@example.test', 'password' => bin2hex(random_bytes(16))]);
        if ($allowed) {
            $user->givePermissionTo(Permission::findOrCreate('visual.style.view', 'admin'));
        }
        $this->actingAs($user, 'sanctum');
    }

    /** CHỨC NĂNG: Tạo hai mẫu. INPUT: Không. OUTPUT: Kho đủ để lập nhiều phương án thử. */
    private function styles(): void
    {
        foreach (['serif' => 'arched_frame', 'sans' => 'clean_grid'] as $font => $frame) {
            VisualStyle::create([
                'name' => "Trà sen {$font}", 'description' => 'tem nhãn trà sen',
                'schema_version' => '2.0', 'design_type' => 'print_label', 'status' => 'active', 'is_enabled' => true,
                'dna_json' => ['typography' => ['style' => $font], 'composition' => ['framing' => $frame]],
            ]);
        }
    }

    /** CHỨC NĂNG: Kiểm tra giao ước. INPUT: Nền be. OUTPUT: Ý màu, danh mục chuẩn và nhãn tiếng Việt. */
    public function test_read(): void
    {
        $this->login();
        $this->mock(CoreAiGatewayContract::class)->shouldReceive('executeStructured')->once()
            ->andReturn(new AiStructuredResponse('', [
                'roles' => [['role' => 'background', 'color_name' => 'be', 'hex' => '#EEEEEE']],
                'avoid' => [], 'questions' => [],
            ]));
        $this->postJson(self::READ, ['text' => 'Nền be'])->assertOk()
            ->assertJsonPath('data.color_intent.roles.0.hex', '#F5EBD2')
            ->assertJsonPath('data.color_intent.source', 'ai')
            ->assertJsonPath('data.fallback', false)
            ->assertJsonPath('data.notice', null)
            ->assertJsonPath('data.dropped', []);
        $options = $this->getJson(self::API.'styles/options')->assertOk()
            ->assertJsonCount(5, 'data.color_role_labels')->assertJsonPath('data.color_role_labels.text', 'Chữ');
        $this->assertContains(['name' => 'be', 'hex' => '#F5EBD2'], $options->json('data.brief_colors'));
    }

    /** CHỨC NĂNG: Lỗi gateway. INPUT: Mất mạng. OUTPUT: HTTP 200, cờ dự phòng và màu từ khóa. */
    public function test_fallback(): void
    {
        $this->login();
        $this->mock(CoreAiGatewayContract::class)->shouldReceive('executeStructured')->once()->andThrow(AiGatewayException::network('thử'));
        $this->postJson(self::READ, ['text' => 'nền be'])->assertOk()->assertJsonPath('data.fallback', true)
            ->assertJsonPath('data.color_intent.source', 'keywords')->assertJsonPath('data.color_intent.roles.0.hex', '#F5EBD2');
    }

    /** CHỨC NĂNG: Kiểm tra phân quyền. INPUT: Khách và tài khoản thiếu quyền. OUTPUT: 401, 403. */
    public function test_access(): void
    {
        $this->mock(CoreAiGatewayContract::class)->shouldNotReceive('executeStructured');
        $this->postJson(self::READ, ['text' => 'màu be'])->assertUnauthorized();
        $this->login(false);
        $this->postJson(self::READ, ['text' => 'màu be'])->assertForbidden();
    }

    /** CHỨC NĂNG: Kiểm tra giới hạn. INPUT: Thiếu, sai kiểu, quá dài. OUTPUT: HTTP 422. */
    public function test_validation(): void
    {
        $this->login();
        $this->mock(CoreAiGatewayContract::class)->shouldNotReceive('executeStructured');
        foreach ([[], ['text' => ['màu']], ['text' => str_repeat('đ', 5001)]] as $payload) {
            $this->postJson(self::READ, $payload)->assertUnprocessable()->assertJsonValidationErrors('text');
        }
    }

    /** CHỨC NĂNG: Phân tách API. INPUT: Câu có màu không có overrides. OUTPUT: Ba API chỉ dò từ khóa. */
    public function test_no_implicit_ai(): void
    {
        $this->mock(CoreAiGatewayContract::class)->shouldNotReceive('executeStructured');
        $this->login();
        $this->styles();
        $input = ['case_id' => 'thu-mau', 'brief_text' => 'Tem nhãn trà sen nền be'];
        $this->postJson(self::API.'styles/match', $input)->assertOk()->assertJsonPath('data.parsed_brief.color_intent.source', 'keywords');
        $this->postJson(self::API.'styles/mix/resolve', $input + ['style_id' => VisualStyle::first()->id])->assertOk();
        $this->postJson(self::API.'explorations/plan', $input)->assertCreated();
    }

    /** CHỨC NĂNG: Truyền màu đến từng mẫu. INPUT: Ý màu và câu hỏi. OUTPUT: Mã sạch và một cảnh báo chung. */
    public function test_tools(): void
    {
        $this->mock(CoreAiGatewayContract::class)->shouldNotReceive('executeStructured');
        $this->styles();
        $context = new AgentExecutionContext(userId: null);
        $input = ['case_id' => 'mau-tool', 'brief_text' => 'Tem nhãn trà sen nền be'];
        $intent = [
            'roles' => [['role' => 'background', 'hex' => '#abcdef', 'name' => '  xanh  ']],
            'questions' => ['Chữ xanh lá hay xanh dương?'], 'source' => 'staff',
        ];
        $result = json_decode(app(ProposeVisualExplorationPackTool::class)->executePropose(
            $input + ['color_intent_json' => json_encode($intent)], $context,
        ), true);
        $this->assertTrue($result['ok']);
        $this->assertSame(['color_intent_unclear'], array_column($result['warnings'], 'code'));
        $variants = VisualExplorationPack::with('variants.mix')->findOrFail($result['pack_id'])->variants;
        $this->assertGreaterThan(1, $variants->count());
        foreach ($variants as $variant) {
            $this->assertSame('#ABCDEF', $variant->mix->resolved_dna_json['color_mood']['background_color']);
            $this->assertSame('ai', $variant->mix->overrides_json['color_intent']['source']);
        }
        $result = json_decode(app(ResolveVisualStyleMixTool::class)->executeResolveMix($input + [
            'overrides_json' => json_encode(['color_intent' => $intent]), 'style_id' => VisualStyle::first()->id,
        ], $context), true);
        $this->assertTrue($result['ok']);
        $saved = VisualStyleMix::findOrFail($result['mix_id'])->overrides_json['color_intent'];
        $this->assertSame('ai', $saved['source']);
        $this->assertSame([['role' => 'background', 'hex' => '#ABCDEF', 'name' => 'xanh']], $saved['roles']);
    }

    /** CHỨC NĂNG: Phân biệt thiếu và rỗng. INPUT: Cùng câu có màu. OUTPUT: Chỉ dò từ khóa khi bỏ khóa. */
    public function test_empty_intent(): void
    {
        $this->mock(CoreAiGatewayContract::class)->shouldNotReceive('executeStructured');
        $this->styles();
        $context = new AgentExecutionContext(userId: null);
        foreach ([false, true] as $confirmed) {
            $args = ['case_id' => $confirmed ? 'xac-nhan' : 'bo-qua', 'brief_text' => 'Tem nhãn trà sen nền be'];
            if ($confirmed) {
                $args['color_intent_json'] = '{}';
            }
            $result = json_decode(app(ProposeVisualExplorationPackTool::class)->executePropose($args, $context), true);
            $this->assertTrue($result['ok']);
            $mix = VisualExplorationPack::findOrFail($result['pack_id'])->variants->first()->mix;
            $this->assertSame($confirmed, isset($mix->overrides_json['color_intent']));
            $this->assertSame(! $confirmed, ($mix->resolved_dna_json['color_mood']['background_color'] ?? null) === '#F5EBD2');
        }
    }

    /** CHỨC NĂNG: Model hay gửi tham số tùy chọn để trống. INPUT: null, chuỗi rỗng, "null", "[]". OUTPUT: Coi như không gửi. */
    public function test_omitted_arguments(): void
    {
        $this->mock(CoreAiGatewayContract::class)->shouldNotReceive('executeStructured');
        $this->styles();
        $context = new AgentExecutionContext(userId: null);
        foreach ([null, '', 'null', '[]'] as $i => $blank) {
            $input = ['case_id' => "trong-{$i}", 'brief_text' => 'Tem nhãn trà sen nền be'];
            $pack = json_decode(app(ProposeVisualExplorationPackTool::class)->executePropose($input + ['color_intent_json' => $blank], $context), true);
            $this->assertTrue($pack['ok']);
            $mix = json_decode(app(ResolveVisualStyleMixTool::class)->executeResolveMix(
                $input + ['overrides_json' => $blank, 'style_id' => VisualStyle::first()->id], $context,
            ), true);
            $this->assertTrue($mix['ok']);
            $this->assertSame('#F5EBD2', VisualStyleMix::findOrFail($mix['mix_id'])->resolved_dna_json['color_mood']['background_color']);
        }
    }

    /** CHỨC NĂNG: Workflow nội suy một biến thành mảng. INPUT: Ý màu dạng mảng. OUTPUT: Áp màu như chuỗi JSON; danh sách bị từ chối. */
    public function test_workflow_array_arguments(): void
    {
        $this->mock(CoreAiGatewayContract::class)->shouldNotReceive('executeStructured');
        $this->styles();
        $context = new AgentExecutionContext(userId: null);
        $input = ['case_id' => 'workflow', 'brief_text' => 'Tem nhãn trà sen'];
        $intent = ['roles' => [['role' => 'background', 'hex' => '#F5EBD2', 'name' => 'be']]];
        $propose = app(ProposeVisualExplorationPackTool::class);
        $resolve = app(ResolveVisualStyleMixTool::class);

        $pack = json_decode($propose->executePropose($input + ['color_intent_json' => $intent], $context), true);
        $mix = json_decode($resolve->executeResolveMix(
            $input + ['overrides_json' => ['color_intent' => $intent], 'style_id' => VisualStyle::first()->id], $context,
        ), true);
        $this->assertTrue($pack['ok']);
        $this->assertTrue($mix['ok']);
        foreach ([VisualExplorationPack::findOrFail($pack['pack_id'])->variants->first()->mix, VisualStyleMix::findOrFail($mix['mix_id'])] as $saved) {
            $this->assertSame('#F5EBD2', $saved->resolved_dna_json['color_mood']['background_color']);
        }

        $this->assertSame('invalid_input', json_decode($propose->executePropose($input + ['color_intent_json' => ['đỏ']], $context), true)['error']);
        $this->assertSame('invalid_input', json_decode($resolve->executeResolveMix($input + ['overrides_json' => ['đỏ']], $context), true)['error']);
    }

    /** CHỨC NĂNG: Chặn JSON hỏng. INPUT: Sai cú pháp, vai trò, mã hoặc khóa lạ. OUTPUT: invalid_input, không ghi DB. */
    public function test_invalid_tools(): void
    {
        $context = new AgentExecutionContext(userId: null);
        $input = ['case_id' => 'loi', 'brief_text' => 'Tem nhãn trà sen'];
        foreach (['{', '"đỏ"', '[1]', '{"roles":[{"role":"fake","hex":"#FFFFFF"}]}', '{"avoid":[{"hex":"abc"}]}', '{"extra":1}'] as $bad) {
            $overrides = str_starts_with($bad, '{"') ? '{"color_intent":'.$bad.'}' : $bad;
            $results = [
                app(ProposeVisualExplorationPackTool::class)->executePropose($input + ['color_intent_json' => $bad], $context),
                app(ResolveVisualStyleMixTool::class)->executeResolveMix($input + ['overrides_json' => $overrides], $context),
            ];
            foreach ($results as $json) {
                $this->assertSame('invalid_input', json_decode($json, true)['error']);
            }
        }
        $this->assertSame(0, VisualExplorationPack::count());
        $this->assertSame(0, VisualStyleMix::count());
    }
}
