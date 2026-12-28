<?php

namespace Modules\Media\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiWorkflow\Services\Nodes\Support\ChannelPersonaPromptResolver;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Identity\Models\ChannelGroup;
use Modules\Media\Ai\Tools\AttachLibraryImageTool;
use Modules\Media\Models\MediaAsset;
use Modules\OmniInbox\Services\Orchestrator\AiReplyPostProcessor;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test cho tool `media.attach_library_image`
 * (gửi 1 hoặc nhiều ảnh, khóa cứng thư mục `Ảnh Báo Giá`, chặn private
 * & nhóm kênh khác) ở cả OmniInbox và AiWorkflow.
 * =====================================================================
 */
class AttachLibraryImageToolTest extends TestCase
{
    use RefreshDatabase;

    private function createImageAsset(
        string $folder = 'Ảnh Báo Giá',
        string $title = 'Bảng giá Decal Tròn / Vuông',
        string $visibility = MediaAsset::VISIBILITY_PUBLIC,
        ?int $channelGroupId = null,
    ): MediaAsset {
        Storage::fake('media_public');
        Storage::fake('media_private');

        $disk = $visibility === MediaAsset::VISIBILITY_PUBLIC ? 'media_public' : 'media_private';
        $asset = MediaAsset::query()->create([
            'channel_group_id' => $channelGroupId,
            'folder'           => $folder,
            'kind'             => MediaAsset::KIND_IMAGE,
            'title'            => $title,
            'description'      => 'Mô tả bảng giá test',
            'tags'             => ['bảng giá', 'tem nhãn'],
            'visibility'       => $visibility,
            'checksum_sha256'  => hash('sha256', uniqid($folder . $title, true)),
        ]);

        $file = UploadedFile::fake()->image('bang-gia.jpg', 800, 1000);
        $asset->addMedia($file->getRealPath())
            ->usingFileName('bang-gia.jpg')
            ->toMediaCollection(MediaAsset::COLLECTION_LIBRARY, $disk);

        return $asset->fresh();
    }

    public function test_tool_is_registered_and_attaches_multiple_price_list_images(): void
    {
        $registry = app(AgentToolRegistryContract::class);
        $this->assertTrue($registry->has(AttachLibraryImageTool::KEY));

        $comboAsset = $this->createImageAsset('Ảnh Báo Giá', 'Bảng giá Decal Tròn / Vuông');
        $sheetAsset = $this->createImageAsset('Ảnh Báo Giá', 'Bảng giá In theo tờ A3');
        $tool = new AttachLibraryImageTool();

        $raw = $tool->executeAttach(
            ['media_asset_ids' => [$comboAsset->id, $sheetAsset->id], 'reason' => 'Gửi cả 2 bảng giá tem'],
            new AgentExecutionContext(userId: 1),
        );

        $decoded = json_decode($raw, true);
        $this->assertTrue($decoded['ok']);
        $this->assertSame(2, $decoded['count']);
        $this->assertCount(2, $decoded['attachments']);

        $trace = [
            'tool_key'       => AttachLibraryImageTool::KEY,
            'status'         => 'ok',
            'result_data'    => $decoded,
            'result_preview' => $raw,
        ];

        $inboxAttachments = app(AiReplyPostProcessor::class)->extractGeneratedAttachments([$trace]);
        $this->assertCount(2, $inboxAttachments);
        $this->assertSame([$comboAsset->id, $sheetAsset->id], array_column($inboxAttachments, 'media_asset_id'));

        $wfAttachments = (new ChannelPersonaPromptResolver())->extractAttachmentsFromTraces([$trace]);
        $this->assertCount(2, $wfAttachments);
        $this->assertSame([$comboAsset->id, $sheetAsset->id], array_column($wfAttachments, 'media_asset_id'));
    }

    public function test_tool_blocks_disallowed_folders_private_and_cross_channel_group_images(): void
    {
        $ownGroup = ChannelGroup::query()->create(['name' => 'Nhóm 1', 'code' => 'group-1', 'is_active' => true]);
        $otherGroup = ChannelGroup::query()->create(['name' => 'Nhóm khác', 'code' => 'group-other', 'is_active' => true]);

        $billAsset = $this->createImageAsset('Ảnh Bill', 'Bill chuyển khoản khách A');
        $orderDocAsset = $this->createImageAsset('Ảnh Đơn Đặt Hàng', 'Ảnh đơn đặt hàng khách B');
        $privateAsset = $this->createImageAsset('Ảnh Báo Giá', 'Nội bộ', MediaAsset::VISIBILITY_PRIVATE);
        $otherGroupAsset = $this->createImageAsset('Ảnh Báo Giá', 'Kênh khác', MediaAsset::VISIBILITY_PUBLIC, channelGroupId: $otherGroup->id);

        $tool = new AttachLibraryImageTool();

        foreach ([$billAsset, $orderDocAsset, $privateAsset, $otherGroupAsset] as $blocked) {
            $res = json_decode($tool->executeAttach(
                ['media_asset_ids' => [$blocked->id]],
                new AgentExecutionContext(userId: 1, channelGroupId: $ownGroup->id),
            ), true);

            $this->assertFalse($res['ok'], "Expected asset in folder {$blocked->folder} to be blocked.");
            $this->assertArrayNotHasKey('attachments', $res);
        }
    }
}
