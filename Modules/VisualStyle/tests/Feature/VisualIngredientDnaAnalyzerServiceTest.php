<?php

namespace Modules\VisualStyle\Tests\Feature;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\VisualStyle\Ai\Presets\VisualIngredientAnalyzerPreset;
use Modules\VisualStyle\Ai\Presets\VisualStyleDnaAnalyzerPreset;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Services\Dna\VisualDnaVisionRunner;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaAnalyzerService;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaSchemaService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử dịch vụ giải mã DNA riêng cho chất liệu
 * (`VisualIngredientDnaAnalyzerService`): gọi đúng Agent + schema động,
 * kế thừa kết nối từ `visual_style.dna_analyzer`, bắt lỗi khi `fields` rỗng
 * và kiểm tra phạm vi hỗ trợ của `supports()`.
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_*(): kiểm tra agent, chuẩn hóa, ngăn hỗ trợ và lỗi dữ liệu.
 * - bindFakeRunner(), createProviderAndModel(): dựng môi trường giả lập.
 * - buildSampleTypographyPayload(), sampleValueForSchemaProperty(), onePixelPngAttachment(): tạo mẫu.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ảnh thử và phản hồi giả lập.
 * - OUTPUT: Xác nhận dữ liệu chuẩn hóa và xử lý lỗi.
 * =====================================================================
 */
class VisualIngredientDnaAnalyzerServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * =====================================================================
     * CHỨC NĂNG: Gọi `analyze(Typography)` phải gửi đúng mã Agent, schema có `fields`,
     *            prompt có `ingredient_focus` và không gửi `available_tags` / `python_palette`,
     *            đồng thời trả về kết quả đã chuẩn hóa.
     * =====================================================================
     */
    public function test_analyze_typography_uses_ingredient_agent_dynamic_schema_and_normalizes_result(): void
    {
        $schemaService = app(VisualIngredientDnaSchemaService::class);
        $catalog = $schemaService->catalog(VisualIngredientCategory::Typography->value);
        $sample = $this->buildSampleTypographyPayload($schemaService);

        /** @var AgentRunInputDto|null $capturedInput */
        $capturedInput = null;
        $this->bindFakeRunner($sample['payload'], static function (AgentRunInputDto $input) use (&$capturedInput): void {
            $capturedInput = $input;
        });

        $out = app(VisualIngredientDnaAnalyzerService::class)->analyze(
            category: VisualIngredientCategory::Typography,
            attachment: $this->onePixelPngAttachment(),
            cropRect: ['x' => 0.1, 'y' => 0.2, 'w' => 0.5, 'h' => 0.4],
        );

        $this->assertNotNull($capturedInput);
        $this->assertSame(VisualIngredientAnalyzerPreset::CODE, $capturedInput->agentCodeOrId);
        $this->assertSame('analyze-ingredient-dna', $capturedInput->operation);
        $this->assertIsArray($capturedInput->overrideOutputSchema);
        $this->assertArrayHasKey('fields', $capturedInput->overrideOutputSchema['properties'] ?? []);

        $this->assertStringContainsString('"ingredient_focus"', $capturedInput->prompt);
        $this->assertStringContainsString('"ingredient_category"', $capturedInput->prompt);
        $this->assertStringContainsString('"typography"', $capturedInput->prompt);
        $this->assertStringNotContainsString('available_tags', $capturedInput->prompt);
        $this->assertStringNotContainsString('python_palette', $capturedInput->prompt);
        $this->assertStringNotContainsString('design_type', $capturedInput->prompt);

        $decodedPrompt = json_decode($capturedInput->prompt, true);
        if (is_array($decodedPrompt)) {
            $this->assertSame('analyze_ingredient_dna', $decodedPrompt['task'] ?? null);
            $this->assertSame(VisualIngredientCategory::Typography->value, $decodedPrompt['ingredient_category'] ?? null);
            $this->assertSame(VisualIngredientCategory::Typography->label(), $decodedPrompt['ingredient_label'] ?? null);
            $this->assertSame($catalog['analysis_focus'] ?? null, $decodedPrompt['ingredient_focus'] ?? null);
            $this->assertArrayNotHasKey('available_tags', $decodedPrompt);
            $this->assertArrayNotHasKey('python_palette', $decodedPrompt);
        }

        $expectedNormalized = $schemaService->normalize(VisualIngredientCategory::Typography->value, $sample['payload']);
        $this->assertSame($expectedNormalized, $out['ingredient_dna']);
        $this->assertNotSame('', $sample['sample_field_key']);
        $this->assertSame($sample['sample_field_value'], $out['ingredient_dna']['fields'][$sample['sample_field_key']] ?? null);
        $this->assertSame(VisualIngredientAnalyzerPreset::CODE, $out['diagnostics']['agent_code'] ?? null);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Agent `visual_style.ingredient_analyzer` mới tạo phải kế thừa
     *            `ai_provider_id` và `ai_model_id` từ `visual_style.dna_analyzer`;
     *            Agent đã có kết nối riêng thì giữ nguyên không bị ghi đè.
     * =====================================================================
     */
    public function test_new_agent_inherits_dna_analyzer_connection_and_preserves_custom_connection(): void
    {
        [$dnaProvider, $dnaModel] = $this->createProviderAndModel('gemini-dna', 'gemini-2.5-pro');
        [$customProvider, $customModel] = $this->createProviderAndModel('gemini-custom', 'gemini-2.5-flash');

        $presetSync = app(AgentPresetSyncService::class);
        $dnaAgent = $presetSync->syncOne(new VisualStyleDnaAnalyzerPreset(), overwriteCustomized: false);
        $dnaAgent->forceFill([
            'ai_provider_id' => $dnaProvider->id,
            'ai_model_id'    => $dnaModel->id,
        ])->save();

        AiAgent::query()->where('code', VisualIngredientAnalyzerPreset::CODE)->delete();

        $schemaService = app(VisualIngredientDnaSchemaService::class);
        $sample = $this->buildSampleTypographyPayload($schemaService);
        $this->bindFakeRunner($sample['payload']);

        app(VisualIngredientDnaAnalyzerService::class)->analyze(
            category: VisualIngredientCategory::Typography,
            attachment: $this->onePixelPngAttachment(),
        );

        $created = AiAgent::query()->where('code', VisualIngredientAnalyzerPreset::CODE)->first();
        $this->assertNotNull($created);
        $this->assertSame($dnaProvider->id, $created->ai_provider_id);
        $this->assertSame($dnaModel->id, $created->ai_model_id);

        // Gán kết nối riêng cho Agent chất liệu và gọi lại: phải giữ nguyên kết nối riêng.
        $created->forceFill([
            'ai_provider_id' => $customProvider->id,
            'ai_model_id'    => $customModel->id,
        ])->save();

        app(VisualIngredientDnaAnalyzerService::class)->analyze(
            category: VisualIngredientCategory::Typography,
            attachment: $this->onePixelPngAttachment(),
        );

        $created->refresh();
        $this->assertSame($customProvider->id, $created->ai_provider_id);
        $this->assertSame($customModel->id, $created->ai_model_id);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khi AI trả về `fields` toàn null thì dịch vụ phải ném `AiGatewayException`.
     * =====================================================================
     */
    public function test_analyze_throws_ai_gateway_exception_when_all_fields_are_null(): void
    {
        $schemaService = app(VisualIngredientDnaSchemaService::class);
        $schema = $schemaService->schema(VisualIngredientCategory::Typography->value);
        $fieldProps = is_array($schema['properties']['fields']['properties'] ?? null)
            ? $schema['properties']['fields']['properties']
            : [];

        $this->bindFakeRunner([
            'fields'             => array_fill_keys(array_keys($fieldProps), null),
            'style_summary'      => 'Ảnh quá mờ nên không đọc được đặc điểm chữ.',
            'style_constraints'  => 'Cần ảnh rõ hơn.',
            'tag_suggestions'    => [],
            'content_exclusions' => [],
            'confidence'         => 0.25,
        ]);

        $this->expectException(AiGatewayException::class);
        $this->expectExceptionMessage('AI chưa đọc được đặc điểm nào của chất liệu. Hãy cắt sát hơn rồi thử lại.');

        app(VisualIngredientDnaAnalyzerService::class)->analyze(
            category: VisualIngredientCategory::Typography,
            attachment: $this->onePixelPngAttachment(),
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Hỗ trợ Kiểu chữ, Bố cục và Họa tiết, loại mẫu đầy đủ và ngăn rỗng.
     * =====================================================================
     */
    public function test_supports_checks_category_and_schema_availability(): void
    {
        $service = app(VisualIngredientDnaAnalyzerService::class);

        $this->assertTrue($service->supports(VisualIngredientCategory::Typography));
        $this->assertFalse($service->supports(VisualIngredientCategory::FullDesign));
        $this->assertTrue($service->supports(VisualIngredientCategory::DecorationMotif));
        $this->assertTrue($service->supports(VisualIngredientCategory::LayoutFrame));
        $this->assertFalse($service->supports(null));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Giả lập `AgentStudioRunner` trả payload định sẵn và ghi lại `AgentRunInputDto`.
     * =====================================================================
     *
     * @param  array<string, mixed>  $aiPayload
     * @param  (Closure(AgentRunInputDto): void)|null  $onRun
     */
    private function bindFakeRunner(array $aiPayload, ?Closure $onRun = null): void
    {
        $this->app->instance(AgentStudioRunner::class, new class($aiPayload, $onRun) extends AgentStudioRunner
        {
            /**
             * @param  array<string, mixed>  $payload
             * @param  (Closure(AgentRunInputDto): void)|null  $callback
             */
            public function __construct(
                private readonly array $payload,
                private readonly ?Closure $callback = null,
            ) {}

            public function runSync(AgentRunInputDto $input): AgentRunResultDto
            {
                if ($this->callback !== null) {
                    ($this->callback)($input);
                }

                return new AgentRunResultDto(
                    executionId: 'exec-ing-' . uniqid(),
                    agentId: 1,
                    agentCode: (string) $input->agentCodeOrId,
                    conversationId: null,
                    text: json_encode($this->payload, JSON_UNESCAPED_UNICODE) ?: '{}',
                    structuredData: $this->payload,
                    toolTraces: [],
                    aiRunId: null,
                    usage: ['input_tokens' => 80, 'output_tokens' => 60, 'total_tokens' => 140],
                );
            }
        });

        $this->app->forgetInstance(VisualDnaVisionRunner::class);
        $this->app->forgetInstance(VisualIngredientDnaAnalyzerService::class);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo cặp bản ghi `AiProvider` và `AiModel` giả lập cho test kế thừa kết nối.
     * =====================================================================
     *
     * @return array{0: AiProvider, 1: AiModel}
     */
    private function createProviderAndModel(string $providerKey, string $remoteModelId): array
    {
        $provider = AiProvider::query()->create([
            'key'               => $providerKey,
            'name'              => 'Provider ' . $providerKey,
            'kind'              => AiProvider::KIND_OFFICIAL,
            'driver'            => AiProvider::DRIVER_GEMINI,
            'base_url'          => 'https://api.example.test',
            'api_key_encrypted' => 'test-placeholder',
            'request_timeout'   => 60,
            'is_active'         => true,
            'test_status'       => AiProvider::TEST_OK,
        ]);

        $model = AiModel::query()->create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => $remoteModelId,
            'label'             => 'Model ' . $remoteModelId,
            'capabilities_json' => [AiModel::CAP_VISION, AiModel::CAP_STRUCTURED_OUTPUT],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);

        return [$provider, $model];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng payload mẫu hợp lệ cho ngăn `typography` theo schema thực tế của `VisualIngredientDnaSchemaService`.
     * =====================================================================
     *
     * @return array{payload: array<string, mixed>, sample_field_key: string, sample_field_value: mixed}
     */
    private function buildSampleTypographyPayload(VisualIngredientDnaSchemaService $schemaService): array
    {
        $schema = $schemaService->schema(VisualIngredientCategory::Typography->value);
        $fieldProps = is_array($schema['properties']['fields']['properties'] ?? null)
            ? $schema['properties']['fields']['properties']
            : [];

        $fields = [];
        $sampleKey = '';
        $sampleValue = null;

        foreach ($fieldProps as $key => $propSchema) {
            if (! is_string($key) || ! is_array($propSchema)) {
                continue;
            }

            if ($sampleKey === '') {
                $sampleValue = $this->sampleValueForSchemaProperty($propSchema);
                $fields[$key] = $sampleValue;
                $sampleKey = $key;
            } else {
                $fields[$key] = null;
            }
        }

        return [
            'payload' => [
                'fields'             => $fields,
                'style_summary'      => 'Chữ không chân nét dày, bo góc nhẹ, đổ bóng cứng tạo cảm giác chắc khỏe.',
                'style_constraints'  => 'Giữ nét chữ dày đồng đều và độ tương phản cao; tránh thêm họa tiết nền rối.',
                'tag_suggestions'    => ['chữ đậm', 'nét dày', 'đổ bóng cứng'],
                'content_exclusions' => ['Quán Cà Phê Mẫu'],
                'confidence'         => 0.91,
            ],
            'sample_field_key'   => $sampleKey,
            'sample_field_value' => $sampleValue,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chọn 1 giá trị mẫu khác null khớp khai báo JSON Schema của 1 thuộc tính.
     * =====================================================================
     *
     * @param  array<string, mixed>  $propSchema
     */
    private function sampleValueForSchemaProperty(array $propSchema): mixed
    {
        $enum = $propSchema['enum'] ?? null;
        if (is_array($enum)) {
            foreach ($enum as $candidate) {
                if ($candidate !== null) {
                    return $candidate;
                }
            }
        }

        foreach (['anyOf', 'oneOf'] as $combinator) {
            if (is_array($propSchema[$combinator] ?? null)) {
                foreach ($propSchema[$combinator] as $branch) {
                    if (is_array($branch) && ($branch['type'] ?? null) !== 'null') {
                        return $this->sampleValueForSchemaProperty($branch);
                    }
                }
            }
        }

        $types = is_array($propSchema['type'] ?? null)
            ? $propSchema['type']
            : [is_string($propSchema['type'] ?? null) ? $propSchema['type'] : 'string'];
        $nonNullTypes = array_values(array_filter($types, static fn ($t): bool => $t !== 'null'));
        $primaryType = $nonNullTypes[0] ?? 'string';

        return match ($primaryType) {
            'boolean' => true,
            'integer' => 1,
            'number'  => 0.85,
            'array'   => is_array($propSchema['items'] ?? null)
                ? [$this->sampleValueForSchemaProperty($propSchema['items'])]
                : ['nét đậm'],
            default   => 'Chữ không chân đậm',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả ảnh PNG 1x1 dạng base64 để truyền làm attachment kiểm thử.
     * =====================================================================
     *
     * @return array{mime: string, data: string}
     */
    private function onePixelPngAttachment(): array
    {
        return [
            'mime' => 'image/png',
            'data' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        ];
    }
}
