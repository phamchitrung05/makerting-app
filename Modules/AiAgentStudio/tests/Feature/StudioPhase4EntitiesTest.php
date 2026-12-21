<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Identity\Models\ChannelGroup;
use Modules\Identity\Models\User;
use Modules\Media\Actions\UploadMediaAssetAction;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Tests\Concerns\UsesIsolatedMediaDisks;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\WritingStyle\Models\WritingProfile;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Integration test Giai đoạn 4 — mở rộng `media`,
 * `visual_style`, `writing_style` và đồng bộ `SalesConsultantPreset`.
 * =====================================================================
 */
class StudioPhase4EntitiesTest extends TestCase
{
    use RefreshDatabase;
    use UsesIsolatedMediaDisks;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedMediaDisks();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'media.view',
            'visual.style.view',
            'writing.profile.view',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownIsolatedMediaDisks();
        parent::tearDown();
    }

    private function makeUser(array $perms = []): User
    {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "Phase4 Tester {$seq}",
            'email'    => "phase4-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    private function uploadImage(User $owner, string $title, string $visibility, ?int $channelGroupId): MediaAsset
    {
        $img = imagecreatetruecolor(10, 10);
        imagefill($img, 0, 0, imagecolorallocate($img, 80, 140, 200));
        $tmp = tempnam(sys_get_temp_dir(), 'm_q_') . '.png';
        imagepng($img, $tmp);
        imagedestroy($img);

        $file = new UploadedFile($tmp, 'sample.png', 'image/png', null, true);

        return app(UploadMediaAssetAction::class)->execute($file, [
            'title'            => $title,
            'folder'           => 'products',
            'visibility'       => $visibility,
            'channel_group_id' => $channelGroupId,
            'created_by'       => $owner->id,
        ]);
    }

    public function test_all_six_core_entities_are_registered_on_boot(): void
    {
        /** @var QueryableEntityRegistryContract $registry */
        $registry = app(QueryableEntityRegistryContract::class);

        foreach (['product', 'order', 'customer', 'media', 'visual_style', 'writing_style'] as $key) {
            $this->assertTrue($registry->has($key), "Entity '{$key}' phải được đăng ký khi boot.");
        }
    }

    public function test_tool_queries_media_with_channel_isolation_and_private_url_masking(): void
    {
        $user = $this->makeUser(['media.view']);
        $groupA = ChannelGroup::query()->create(['name' => 'Shop A', 'code' => 'shop_a']);
        $groupB = ChannelGroup::query()->create(['name' => 'Shop B', 'code' => 'shop_b']);

        $this->uploadImage($user, 'Ảnh Kraft Công Khai', MediaAsset::VISIBILITY_PUBLIC, $groupA->id);
        $this->uploadImage($user, 'Ảnh Kraft Nội Bộ', MediaAsset::VISIBILITY_PRIVATE, null);
        $this->uploadImage($user, 'Ảnh Shop B Riêng', MediaAsset::VISIBILITY_PUBLIC, $groupB->id);

        $tool = app(AgentToolRegistryContract::class)->get(QuerySystemDataTool::KEY);
        $ctx = new AgentExecutionContext(
            userId: $user->id,
            channelGroupId: $groupA->id,
            variables: ['allowed_query_entities' => ['media']],
        );

        $res = json_decode($tool->execute([
            'entity'  => 'media',
            'keyword' => 'Ảnh',
            'fields'  => ['id', 'title', 'visibility', 'url'],
        ], $ctx), true);

        $this->assertTrue($res['ok'] ?? false);
        $this->assertSame(2, $res['count'] ?? 0);

        $titles = array_column($res['items'], 'title');
        $this->assertContains('Ảnh Kraft Công Khai', $titles);
        $this->assertContains('Ảnh Kraft Nội Bộ', $titles);
        $this->assertNotContains('Ảnh Shop B Riêng', $titles);

        foreach ($res['items'] as $row) {
            if ($row['visibility'] === MediaAsset::VISIBILITY_PRIVATE) {
                $this->assertNull($row['url']);
            } else {
                $this->assertNotEmpty($row['url']);
            }
        }
    }

    public function test_tool_queries_visual_style_and_writing_style_dna(): void
    {
        $user = $this->makeUser(['visual.style.view', 'writing.profile.view']);

        $style = VisualStyle::query()->create([
            'name'        => 'Minimal Studio Packaging',
            'description' => 'Chụp sản phẩm nền sạch ánh sáng mềm',
            'status'      => 'active',
            'is_enabled'  => true,
            'dna_json'    => [
                'camera'     => ['shot_medium' => 'macro', 'photography_style' => 'editorial'],
                'lighting'   => ['tone' => 'soft diffused'],
                'color_mood' => ['grade' => 'warm pastel', 'palette_hex' => ['#F5EFE6']],
            ],
        ]);
        $style->shots()->create([
            'code'                   => 'hero_top',
            'name'                   => 'Góc chụp từ trên xuống',
            'prompt_template'        => 'Top-down minimal studio product shot',
            'suggested_aspect_ratio' => '1:1',
            'is_active'              => true,
        ]);

        VisualStyle::query()->create([
            'name'       => 'Style Nháp Bị Ẩn',
            'status'     => 'draft',
            'is_enabled' => false,
        ]);

        $profile = WritingProfile::query()->create([
            'name'                   => 'Tư Vấn Malibu Ấm Áp',
            'description'            => 'Giọng tư vấn thân thiện, rõ ràng',
            'content_type'           => 'sales',
            'language'               => 'vi',
            'status'                 => 'active',
            'is_active'              => true,
            'is_default'             => true,
            'compiled_system_prompt' => 'Luôn xưng em và gọi khách là anh/chị.',
            'dna_json'               => [
                'style_summary'  => 'Ấm áp, chuyên nghiệp',
                'persona_stance' => [
                    'author_role'       => ['value' => 'Chuyên viên tư vấn'],
                    'self_pronouns'     => ['value' => ['em']],
                    'audience_pronouns' => ['value' => ['anh/chị']],
                ],
            ],
        ]);

        $tool = app(AgentToolRegistryContract::class)->get(QuerySystemDataTool::KEY);
        $ctx = new AgentExecutionContext(
            userId: $user->id,
            variables: ['allowed_query_entities' => ['visual_style', 'writing_style']],
        );

        // 1. Visual Style kèm shots & dna
        $vsRes = json_decode($tool->execute([
            'entity'   => 'visual_style',
            'id'       => $style->id,
            'fields'   => ['id', 'name', 'summary', 'dna'],
            'includes' => ['shots'],
        ], $ctx), true);

        $this->assertTrue($vsRes['ok'] ?? false);
        $this->assertSame('Minimal Studio Packaging', $vsRes['items'][0]['name'] ?? null);
        $this->assertSame('hero_top', $vsRes['items'][0]['shots'][0]['code'] ?? null);
        $this->assertSame('soft diffused', $vsRes['items'][0]['dna']['lighting']['tone'] ?? null);

        // 2. Writing Style kèm compiled_system_prompt
        $wsRes = json_decode($tool->execute([
            'entity' => 'writing_style',
            'id'     => $profile->id,
            'fields' => ['id', 'name', 'author_role', 'compiled_system_prompt'],
        ], $ctx), true);

        $this->assertTrue($wsRes['ok'] ?? false);
        $this->assertStringContainsString('Chuyên viên tư vấn', (string) ($wsRes['items'][0]['compiled_system_prompt'] ?? ''));
        $this->assertStringContainsString('anh/chị', (string) ($wsRes['items'][0]['compiled_system_prompt'] ?? ''));
        $this->assertSame('Chuyên viên tư vấn', $wsRes['items'][0]['author_role'] ?? null);
    }

    public function test_sales_consultant_preset_syncs_query_data_tool_and_allowed_entities(): void
    {
        /** @var AgentPresetSyncService $sync */
        $sync = app(AgentPresetSyncService::class);
        $sync->syncAll();

        $agent = AiAgent::query()->where('code', SalesConsultantPreset::CODE)->firstOrFail();

        $this->assertContains(QuerySystemDataTool::KEY, $agent->enabledTools());
        $this->assertContains('media.generate_image', $agent->enabledTools());
        $this->assertSame(
            ['product', 'order', 'customer_stock', 'shipping', 'payment', 'customer', 'media', 'visual_style', 'writing_style'],
            $agent->allowedQueryEntities(),
        );
    }
}
