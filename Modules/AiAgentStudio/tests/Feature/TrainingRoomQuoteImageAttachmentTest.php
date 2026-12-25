<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Mockery;
use Modules\AiAgentStudio\Ai\Train\StudioKnowledgeExtractor;
use Modules\AiAgentStudio\Ai\Train\StudioToolAttachmentExtractor;
use Modules\AiAgentStudio\Ai\Train\StudioTrainCommandDto;
use Modules\AiAgentStudio\Ai\Train\StudioTrainCommandExecutor;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\DTOs\NaturalTrainInputDto;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm chứng trích xuất & chuyển tiếp ảnh báo giá / ảnh
 * thư viện (`order.render_quote_image`, `media.attach_library_image`)
 * trong Phòng Train AI (`StudioTrainCommandExecutor`).
 * =====================================================================
 */
class TrainingRoomQuoteImageAttachmentTest extends TestCase
{
    public function test_extractor_reads_quote_image_multi_attachments_and_skips_errors(): void
    {
        $traces = [
            [
                'tool_key'    => 'order.render_quote_image',
                'status'      => 'ok',
                'result_data' => [
                    'ok'             => true,
                    'media_asset_id' => 67,
                    'title'          => 'PHIẾU BÁO GIÁ #ODR-009',
                    'url'            => 'https://malibuprint.cloud/media/67/quote.png',
                    'mime'           => 'image/png',
                ],
            ],
            [
                'tool_key'    => 'media.attach_library_image',
                'status'      => 'ok',
                'result_data' => [
                    'ok'          => true,
                    'attachments' => [
                        [
                            'media_asset_id' => 67,
                            'url'            => 'https://malibuprint.cloud/media/67/quote.png',
                            'name'           => 'Trùng ID',
                        ],
                        [
                            'media_asset_id' => 88,
                            'url'            => 'https://malibuprint.cloud/media/88/bang-gia.png',
                            'name'           => 'Bảng giá tem',
                            'mime'           => 'image/png',
                        ],
                    ],
                ],
            ],
            [
                'tool_key'    => 'order.render_quote_image',
                'status'      => 'ok',
                'result_data' => [
                    'ok'    => false,
                    'error' => 'permission_denied',
                ],
            ],
        ];

        $attachments = StudioToolAttachmentExtractor::extract($traces);

        $this->assertCount(2, $attachments);
        $this->assertSame(67, $attachments[0]['media_asset_id']);
        $this->assertSame('image', $attachments[0]['type']);
        $this->assertSame(88, $attachments[1]['media_asset_id']);
        $this->assertSame('Bảng giá tem', $attachments[1]['name']);
    }

    public function test_handle_test_forwards_quote_image_attachments(): void
    {
        $runner = Mockery::mock(AgentStudioRunner::class);
        $runner->shouldReceive('runSync')
            ->once()
            ->andReturn(new AgentRunResultDto(
                executionId: 'exec-test-1',
                agentId: 6,
                agentCode: 'omni_inbox.sales_consultant_hoa',
                conversationId: null,
                text: 'Dạ em gửi anh bảng giá ạ!',
                structuredData: ['reply_text' => 'Dạ em gửi anh bảng giá ạ!'],
                toolTraces: [
                    [
                        'tool_key'    => 'order.render_quote_image',
                        'status'      => 'ok',
                        'result_data' => [
                            'ok'             => true,
                            'media_asset_id' => 70,
                            'title'          => 'PHIẾU BÁO GIÁ #QT-01',
                            'url'            => 'https://malibuprint.cloud/media/70/qt-01.png',
                            'mime'           => 'image/png',
                        ],
                    ],
                ],
            ));

        $executor = new StudioTrainCommandExecutor(
            Mockery::mock(StudioKnowledgeExtractor::class),
            Mockery::mock(StudioKnowledgeRepositoryContract::class),
            $runner,
        );

        $dto = $executor->handleTest(
            new StudioTrainCommandDto(
                command: StudioTrainCommandDto::CMD_TEST,
                rawCommand: 'test',
                body: 'gửi giúp mình bảng giá in ly',
                agentHint: 'omni_inbox.sales_consultant_hoa',
            ),
            new NaturalTrainInputDto(
                message: 'gửi giúp mình bảng giá in ly',
                targetAgentCode: 'omni_inbox.sales_consultant_hoa',
                defaultDomain: 'chung_toan_shop',
                userId: 1,
            ),
        );

        $this->assertSame('ok', $dto->status);
        $this->assertCount(1, $dto->attachments);
        $this->assertSame(70, $dto->attachments[0]['media_asset_id']);
        $this->assertSame('https://malibuprint.cloud/media/70/qt-01.png', $dto->attachments[0]['url']);
    }
}
