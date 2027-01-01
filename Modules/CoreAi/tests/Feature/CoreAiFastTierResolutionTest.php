<?php

namespace Modules\CoreAi\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Mockery;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Services\Intent\WorkflowIntentClassifierService;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Contracts\AiProviderDriverContract;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiResolvedModelDto;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\CoreAi\Enums\AiModelTier;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\CoreAi\Registries\AiDriverRegistry;
use Modules\CoreAi\Services\CoreAiGateway;
use Modules\CoreAi\Services\ModelResolver;
use Modules\CoreAi\Settings\AiSettings;
use Modules\Media\Actions\PrepareAiReferenceImageAction;
use Modules\Media\Actions\SuggestAiImagePromptAction;
use Modules\VisualStyle\Services\Matching\VisualBriefColorReader;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử chọn model Fast, tương thích cũ và các caller nhỏ.
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(), model(): dựng SQLite :memory:, settings và driver giả.
 * - test_tier_normalization_and_legacy_request_defaults(): enum và DTO cũ.
 * - test_gateway_respects_tier_and_explicit_hints_and_records_tier(): chọn model/ghi run.
 * - unusableFastModels(), test_unusable_fast_model_falls_back_to_text(): các nhánh dự phòng.
 * - test_text_capabilities_use_tier_but_vision_and_images_keep_their_resolution(): capability.
 * - test_invalid_defaults_fall_back_to_candidates(): dự phòng khi cả hai mặc định hỏng.
 * - test_explicit_missing_model_is_not_replaced_by_fast_default(): lỗi model chỉ định.
 * - test_workflow_classifiers_request_fast_tier(): hai luồng qua helper Workflow.
 * - test_color_reader_requests_fast_tier(): bộ đọc ý màu.
 * - test_media_prompt_uses_fast_only_without_reference_images(): Fast/Vision theo ảnh.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): dữ liệu giả → assertion; chặn mọi HTTP thật.
 * =====================================================================
 */
class CoreAiFastTierResolutionTest extends TestCase
{
    use RefreshDatabase;

    private AiModel $candidate;
    private AiModel $textModel;
    private AiModel $fastModel;
    private AiSettings $settings;

    /** INPUT: Không. OUTPUT: Fixture cô lập; SIDE EFFECT: ghi SQLite trong bộ nhớ và đăng ký driver giả. */
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate', ['--path' => base_path('Modules/CoreAi/database/settings'), '--realpath' => true]);

        $caps = [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_STRUCTURED_OUTPUT, AiModel::CAP_TOOL_CALLING];
        // Ứng viên có id nhỏ nhất giúp phát hiện lỗi bỏ qua settings và chọn candidates() quá sớm.
        $this->candidate = $this->model('candidate', $caps);
        $this->textModel = $this->model('model-a', $caps);
        $this->fastModel = $this->model('model-b', $caps);
        $this->settings = app(AiSettings::class);
        $this->settings->default_text_model_id = $this->textModel->id;
        $this->settings->default_fast_model_id = $this->fastModel->id;
        $this->settings->save();

        $driver = Mockery::mock(AiProviderDriverContract::class);
        $driver->shouldReceive('structured')->andReturnUsing(
            // Trả đúng model resolver chọn để kiểm tra toàn bộ pipeline gateway mà không gọi AI.
            fn (AiResolvedModelDto $resolved, AiStructuredRequest $request) => new AiStructuredResponse(
                text: '{"ok":true}', data: ['ok' => true],
                remoteModelId: $resolved->model->remote_model_id, providerKey: $resolved->provider->key,
            ),
        );
        app(AiDriverRegistry::class)->register('fake-fast-tier', $driver);
    }

    /** INPUT: ID từ xa và capabilities. OUTPUT: Model khả dụng; SIDE EFFECT: tạo provider/model giả trong DB test. */
    private function model(string $remoteId, array $caps): AiModel
    {
        $provider = AiProvider::create([
            'key' => $remoteId, 'name' => $remoteId, 'kind' => AiProvider::KIND_OFFICIAL,
            'driver' => 'fake-fast-tier', 'base_url' => 'https://ai.example.test/v1',
            'api_key_encrypted' => app(CredentialVault::class)->encrypt('fake-fast-tier-key'),
            'is_active' => true,
        ]);

        return AiModel::create([
            'ai_provider_id' => $provider->id, 'remote_model_id' => $remoteId, 'label' => $remoteId,
            'capabilities_json' => $caps, 'is_enabled' => true, 'is_available' => true,
        ]);
    }

    /** INPUT: Enum/chuỗi/null và chữ ký DTO cũ. OUTPUT: Tầng chuẩn, nhãn tiếng Việt và tương thích positional args. */
    public function test_tier_normalization_and_legacy_request_defaults(): void
    {
        foreach ([AiModelTier::Fast, 'fast', ' FAST '] as $value) {
            $this->assertSame(AiModelTier::Fast, AiModelTier::fromMixed($value));
        }
        foreach ([AiModelTier::Default, 'DEFAULT', '', 'unknown', null] as $value) {
            $this->assertSame(AiModelTier::Default, AiModelTier::fromMixed($value));
        }
        $this->assertSame('Mặc định (Văn bản)', AiModelTier::Default->label());
        $this->assertSame('Nhanh / Nhẹ (Fast)', AiModelTier::Fast->label());
        $legacy = new AiStructuredRequest([], 'hello', null, [], [], null, null, 'core', 'structured');
        $this->assertSame(AiModelTier::Default, $legacy->resolvedTier());
        $this->assertSame('default', $legacy->toRunInput()['tier']);
        $this->assertSame(AiModelTier::Default, AiStructuredRequest::fromPrompt('hello', null, null, [], 'core', 'structured')->resolvedTier());
        $this->assertSame('fast', AiStructuredRequest::fromPrompt('hello', tier: 'FAST')->toRunInput()['tier']);
        $this->assertSame('default', (new AiStructuredRequest(tier: 'unknown'))->toRunInput()['tier']);
    }

    /** INPUT: Request các tầng và hint. OUTPUT: Model đúng, tier chuẩn lưu trong ai_runs.input_json. */
    public function test_gateway_respects_tier_and_explicit_hints_and_records_tier(): void
    {
        $gateway = app(CoreAiGateway::class);
        $cases = [
            [[], $this->textModel],
            [['tier' => AiModelTier::Default], $this->textModel],
            [['tier' => AiModelTier::Fast], $this->fastModel],
            [['tier' => ' FAST '], $this->fastModel],
            [['tier' => AiModelTier::Fast, 'modelId' => 'model-a'], $this->textModel],
            [['tier' => AiModelTier::Fast, 'providerKey' => 'model-a'], $this->textModel],
            [['tier' => AiModelTier::Fast, 'providerKey' => 'model-a', 'modelId' => 'model-a'], $this->textModel],
            [['tier' => AiModelTier::Fast, 'providerKey' => '', 'modelId' => ''], $this->fastModel],
        ];
        foreach ($cases as [$options, $expected]) {
            $request = new AiStructuredRequest(...$options, prompt: 'Phân loại', schema: ['type' => 'object']);
            $response = $gateway->executeStructured($request);
            $this->assertSame($expected->remote_model_id, $response->remoteModelId);
            $run = $gateway->lastRun()->fresh();
            $this->assertSame('ready', $run->status);
            $this->assertSame($request->resolvedTier()->value, $run->input_json['tier']);
            $this->assertSame($expected->remote_model_id, $run->connection_snapshot_json['remote_model_id']);
        }
    }

    /** INPUT: Không. OUTPUT: Các nguyên nhân khiến model Fast không dùng được. */
    public static function unusableFastModels(): array
    {
        return array_map(fn ($state) => [$state], ['null', 'disabled', 'unavailable', 'provider_inactive', 'missing_capability', 'deleted']);
    }

    /** INPUT: Nguyên nhân Fast không dùng được. OUTPUT: Gateway tự lùi về Văn bản, không chọn ứng viên khác sớm. */
    #[DataProvider('unusableFastModels')]
    public function test_unusable_fast_model_falls_back_to_text(string $state): void
    {
        match ($state) {
            'null' => $this->settings->default_fast_model_id = null,
            'disabled' => $this->fastModel->update(['is_enabled' => false]),
            'unavailable' => $this->fastModel->update(['is_available' => false]),
            'provider_inactive' => $this->fastModel->provider->update(['is_active' => false]),
            'missing_capability' => $this->fastModel->update(['capabilities_json' => [AiModel::CAP_TEXT_GENERATION]]),
            'deleted' => $this->fastModel->delete(),
        };
        $this->settings->save();
        $response = app(CoreAiGateway::class)->executeStructured(
            new AiStructuredRequest(prompt: 'Phân loại', schema: ['type' => 'object'], tier: AiModelTier::Fast),
        );
        $this->assertSame($this->textModel->remote_model_id, $response->remoteModelId);
    }

    /** INPUT: Từng capability và ảnh đính kèm. OUTPUT: Fast chỉ tác động văn bản/structured/tool, giữ Vision và sinh ảnh. */
    public function test_text_capabilities_use_tier_but_vision_and_images_keep_their_resolution(): void
    {
        $resolver = app(ModelResolver::class);
        foreach ([AiModel::CAP_TEXT_GENERATION, AiModel::CAP_STRUCTURED_OUTPUT, AiModel::CAP_TOOL_CALLING] as $capability) {
            $this->assertSame($this->fastModel->id, $resolver->resolve($capability, tier: 'FAST')->model->id);
            $this->assertSame($this->textModel->id, $resolver->resolve($capability)->model->id);
        }
        $vision = $this->model('vision', [AiModel::CAP_VISION]);
        $this->model('image-candidate', [AiModel::CAP_IMAGE_GENERATION]);
        $image = $this->model('image-default', [AiModel::CAP_IMAGE_GENERATION]);
        $this->settings->default_image_model_id = $image->id;
        $this->settings->save();
        foreach ([AiModelTier::Default, AiModelTier::Fast] as $tier) {
            $request = new AiStructuredRequest(attachments: [['mime' => 'image/png', 'data' => 'fake']], tier: $tier);
            $this->assertSame(AiModel::CAP_VISION, $request->requiredCapability());
            $this->assertSame('vision', app(CoreAiGateway::class)->executeStructured($request)->remoteModelId);
            $this->assertSame($vision->id, $resolver->resolve(AiModel::CAP_VISION, tier: $tier)->model->id);
            $this->assertSame($image->id, $resolver->resolve(AiModel::CAP_IMAGE_GENERATION, tier: $tier)->model->id);
        }
    }

    /** INPUT: Hai mặc định cùng bị tắt. OUTPUT: Chọn ứng viên usable đúng capability như hành vi cũ. */
    public function test_invalid_defaults_fall_back_to_candidates(): void
    {
        $this->fastModel->update(['is_enabled' => false]);
        $this->textModel->update(['is_enabled' => false]);
        $resolved = app(ModelResolver::class)->resolve(AiModel::CAP_STRUCTURED_OUTPUT, tier: AiModelTier::Fast);
        $this->assertSame($this->candidate->id, $resolved->model->id);
    }

    /** INPUT: Model chỉ định không tồn tại. OUTPUT: Lỗi unsupported, không âm thầm thay bằng model Fast. */
    public function test_explicit_missing_model_is_not_replaced_by_fast_default(): void
    {
        $this->expectException(AiGatewayException::class);
        app(ModelResolver::class)->resolve(AiModel::CAP_STRUCTURED_OUTPUT, modelId: 'missing', tier: AiModelTier::Fast);
    }

    /** INPUT: Chỉ thị chủ shop và ý định vào Workflow. OUTPUT: Cả hai request đều dùng Fast qua helper chung. */
    public function test_workflow_classifiers_request_fast_tier(): void
    {
        $requests = [];
        $gateway = Mockery::mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')->twice()->andReturnUsing(function (AiStructuredRequest $request) use (&$requests) {
            $requests[] = $request;

            return new AiStructuredResponse('', $request->operation === 'workflow.entry_guard'
                ? ['should_enter_workflow' => true, 'reason' => 'phù hợp']
                : ['decision' => 'continue_workflow', 'reason' => 'bổ sung']);
        });
        $classifier = new WorkflowIntentClassifierService($gateway);
        $this->assertSame('continue_workflow', $classifier->classifyOwnerSummonDirective('Hỏi thêm màu khách thích')['decision']);
        $this->assertTrue($classifier->classifyEntryIntent(new AiWorkflow(['name' => 'Tư vấn in']), 'Cần in tem')['allow']);
        $this->assertCount(2, $requests);
        foreach ($requests as $request) {
            $this->assertSame(AiModelTier::Fast, $request->resolvedTier());
        }
    }

    /** INPUT: Yêu cầu màu với cache tắt. OUTPUT: Bộ đọc gửi request Fast, vẫn trả DTO hợp lệ. */
    public function test_color_reader_requests_fast_tier(): void
    {
        config(['visualstyle.color_intent.enabled' => true, 'visualstyle.color_intent.cache_minutes' => 0]);
        $request = null;
        $gateway = $this->mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')->once()->andReturnUsing(function (AiStructuredRequest $received) use (&$request) {
            $request = $received;

            return new AiStructuredResponse('', ['roles' => [], 'avoid' => [], 'questions' => ['Xanh nào?']]);
        });
        $result = app(VisualBriefColorReader::class)->read('màu xanh');
        $this->assertFalse($result->fallback);
        $this->assertSame(AiModelTier::Fast, $request->resolvedTier());
    }

    /** INPUT: Mô tả không ảnh/có ảnh giả. OUTPUT: Request lần lượt là Fast/structured và Default/Vision. */
    public function test_media_prompt_uses_fast_only_without_reference_images(): void
    {
        config(['media.prompt.ai_image_suggest.system' => 'Gợi ý prompt tạo ảnh.']);
        $requests = [];
        $gateway = Mockery::mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')->twice()->andReturnUsing(function (AiStructuredRequest $request) use (&$requests) {
            $requests[] = $request;

            return new AiStructuredResponse('', ['prompt' => 'Thiết kế nhãn trà màu xanh.']);
        });
        $prepare = Mockery::mock(PrepareAiReferenceImageAction::class);
        $prepare->shouldReceive('scanAndRead')->once()->andReturn(['mime' => 'image/png', 'binary' => 'fake-image']);
        $action = new SuggestAiImagePromptAction($gateway, $prepare);
        $action->execute('Nhãn trà');
        $action->execute('Nhãn trà', UploadedFile::fake()->create('reference.png', 1, 'image/png'));
        $this->assertSame(AiModelTier::Fast, $requests[0]->resolvedTier());
        $this->assertSame(AiModel::CAP_STRUCTURED_OUTPUT, $requests[0]->requiredCapability());
        $this->assertSame(AiModelTier::Default, $requests[1]->resolvedTier());
        $this->assertSame(AiModel::CAP_VISION, $requests[1]->requiredCapability());
    }
}
