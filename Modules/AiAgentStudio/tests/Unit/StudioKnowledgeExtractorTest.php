<?php

namespace Modules\AiAgentStudio\Tests\Unit;

use Mockery;
use Modules\AiAgentStudio\Ai\Train\StudioKnowledgeExtractor;
use Modules\AiAgentStudio\DTOs\NaturalTrainInputDto;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Exceptions\AiValidationException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử đơn vị cho `StudioKnowledgeExtractor` đảm bảo
 * tương thích đồng thời OpenAI `strict: true` (100% properties nằm trong
 * `required`), mẫu JSON tường minh cho proxy, fallback model và thông báo lỗi.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_all_three_schemas_satisfy_openai_strict_and_include_json_templates()
 * - test_falls_back_to_core_ai_default_model_when_primary_target_fails()
 * - test_distinguishes_json_validation_failure_from_gateway_connection_failure()
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `NaturalTrainInputDto`, `AiAgentKnowledgeItem` và `CoreAiGatewayContract` mock.
 * - OUTPUT: PHPUnit assertions xác nhận schema strict, fallback model và thông báo lỗi chuẩn.
 * =====================================================================
 */
class StudioKnowledgeExtractorTest extends TestCase
{
    public function test_all_three_schemas_satisfy_openai_strict_and_include_json_templates(): void
    {
        $captured = [];
        $gateway = Mockery::mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')
            ->times(3)
            ->andReturnUsing(function (AiStructuredRequest $req) use (&$captured): AiStructuredResponse {
                $captured[$req->operation] = $req;

                return match ($req->operation) {
                    'studio_natural_train_intent' => new AiStructuredResponse(
                        text: '{}',
                        data: [
                            'intent'                      => 'chat_explain',
                            'knowledge_type'              => null,
                            'knowledge_domain'            => null,
                            'refines_pending_draft'       => false,
                            'simulated_customer_question' => null,
                            'explanation_reply'           => 'Em đã sẵn sàng hỗ trợ anh ạ.',
                        ],
                    ),
                    'studio_train_extract' => new AiStructuredResponse(
                        text: '{}',
                        data: [
                            'title_or_question' => 'Phí ship đơn lớn',
                            'condition_text'    => null,
                            'content_or_answer' => 'Đơn từ 2 triệu miễn phí ship.',
                            'category'          => 'giao_hang',
                            'tags'              => ['ship', 'miễn phí'],
                        ],
                    ),
                    default => new AiStructuredResponse(
                        text: '{}',
                        data: [
                            'title_or_question' => 'Phí ship đơn lớn (đã sửa)',
                            'condition_text'    => 'Đơn từ 3 triệu',
                            'content_or_answer' => 'Đơn từ 3 triệu miễn phí ship.',
                        ],
                    ),
                };
            });

        $extractor = new StudioKnowledgeExtractor($gateway);

        $input = new NaturalTrainInputDto(
            message: '@In Ấn Malibu Print sao rồi',
            targetAgentCode: 'omni_inbox.sales_consultant',
            defaultDomain: KnowledgeDomain::ChungToanShop->value,
        );
        $extractor->analyzeNaturalMessage($input);
        $extractor->extractKnowledge('qa', 'Đơn từ 2 triệu freeship');

        $item = new AiAgentKnowledgeItem([
            'knowledge_type'    => 'qa',
            'title_or_question' => 'Phí ship',
            'condition_text'    => null,
            'content_or_answer' => 'Đơn từ 2 triệu freeship',
        ]);
        $item->id = 10;
        $extractor->rewriteExisting($item, 'Đổi thành 3 triệu');

        foreach (['studio_natural_train_intent', 'studio_train_extract', 'studio_train_rewrite'] as $op) {
            $req = $captured[$op];
            $schema = $req->schema;
            $this->assertFalse($schema['additionalProperties'], "{$op} must set additionalProperties=false");
            $propKeys = array_keys($schema['properties']);
            sort($propKeys);
            $reqKeys = $schema['required'];
            sort($reqKeys);
            $this->assertSame($propKeys, $reqKeys, "{$op} must include all properties in required for OpenAI strict:true");
            $this->assertStringContainsString('YÊU CẦU ĐẦU RA', $req->messages[0]['content']);
        }
    }

    public function test_falls_back_to_core_ai_default_model_when_primary_target_fails(): void
    {
        $calls = [];
        $gateway = Mockery::mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')
            ->twice()
            ->andReturnUsing(function (AiStructuredRequest $req) use (&$calls): AiStructuredResponse {
                $calls[] = [$req->providerKey, $req->modelId];
                if ($req->providerKey === 'XPIKI') {
                    throw AiGatewayException::rateLimit('No provider capacity right now');
                }

                return new AiStructuredResponse(
                    text: '{}',
                    data: [
                        'intent'                      => 'chat_explain',
                        'knowledge_type'              => null,
                        'knowledge_domain'            => null,
                        'refines_pending_draft'       => false,
                        'simulated_customer_question' => null,
                        'explanation_reply'           => 'Đã chạy qua model dự phòng thành công.',
                    ],
                );
            });

        $extractor = new StudioKnowledgeExtractor($gateway);
        $result = $extractor->analyzeNaturalMessage(new NaturalTrainInputDto(
            message: '@In Ấn Malibu Print sao rồi',
            targetAgentCode: 'omni_inbox.sales_consultant',
            defaultDomain: KnowledgeDomain::ChungToanShop->value,
            providerKey: 'XPIKI',
            modelId: 'claude-opus-5-5',
        ));

        $this->assertSame([['XPIKI', 'claude-opus-5-5'], [null, null]], $calls);
        $this->assertSame('Đã chạy qua model dự phòng thành công.', $result['explanation_reply']);
    }

    public function test_distinguishes_json_validation_failure_from_gateway_connection_failure(): void
    {
        $validationGateway = Mockery::mock(CoreAiGatewayContract::class);
        $validationGateway->shouldReceive('executeStructured')
            ->once()
            ->andThrow(AiValidationException::withErrors([['path' => 'refines_pending_draft', 'message' => 'missing']]));

        $valRes = (new StudioKnowledgeExtractor($validationGateway))->analyzeNaturalMessage(new NaturalTrainInputDto(
            message: 'test',
            targetAgentCode: 'omni_inbox.sales_consultant',
            defaultDomain: KnowledgeDomain::ChungToanShop->value,
        ));
        $this->assertStringContainsString('định dạng JSON', $valRes['explanation_reply']);
        $this->assertStringNotContainsString('chưa kết nối được LLM', $valRes['explanation_reply']);

        $connGateway = Mockery::mock(CoreAiGatewayContract::class);
        $connGateway->shouldReceive('executeStructured')
            ->once()
            ->andThrow(AiGatewayException::rateLimit('provider down'));

        $connRes = (new StudioKnowledgeExtractor($connGateway))->analyzeNaturalMessage(new NaturalTrainInputDto(
            message: 'test',
            targetAgentCode: 'omni_inbox.sales_consultant',
            defaultDomain: KnowledgeDomain::ChungToanShop->value,
        ));
        $this->assertStringContainsString('chưa kết nối được LLM', $connRes['explanation_reply']);
    }
}
