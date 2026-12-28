<?php

namespace Modules\VisualStyle\Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\AiAgentStudio\Agents\DynamicStructuredStudioAgent;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\VisualStyle\Jobs\AnalyzeVisualStyleJob;
use Modules\VisualStyle\Models\VisualStyle;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ kiểm thử AnalyzeVisualStyleJob (qua Agent `visual_style.dna_analyzer`).
 * =====================================================================
 */
class AnalyzeVisualStyleJobTest extends TestCase
{
    use RefreshDatabase;

    private function trackerSpy(): object
    {
        $spy = new \stdClass;
        $spy->calls = [];

        $tracker = new class($spy) implements TaskTrackerContract {
            public function __construct(private $spy) {}

            private function run(string $id): \Modules\TaskCenter\Models\SystemTaskRun
            {
                return \Modules\TaskCenter\Models\SystemTaskRun::firstOrCreate(
                    ['id' => $id],
                    [
                        'dedupe_key' => 'dedupe:' . $id,
                        'module'     => 'visualstyle',
                        'task_type'  => 'visual_style.analyze',
                        'title'      => 'Giải mã DNA ảnh',
                        'status'     => 'running',
                    ],
                );
            }

            public function create(\Modules\TaskCenter\DTOs\CreateTaskRunDto $dto): \Modules\TaskCenter\Models\SystemTaskRun
            {
                $this->spy->calls[] = ['create', $dto];

                return $this->run($dto->taskableId ?? 'run-created');
            }

            public function progress(string $id, \Modules\TaskCenter\DTOs\TaskProgressUpdateDto $dto): \Modules\TaskCenter\Models\SystemTaskRun
            {
                $this->spy->calls[] = ['progress', $id, $dto];

                return $this->run($id);
            }

            public function start(string $id): \Modules\TaskCenter\Models\SystemTaskRun
            {
                $this->spy->calls[] = ['start', $id];

                return $this->run($id);
            }

            public function complete(string $id, ?array $meta = null): \Modules\TaskCenter\Models\SystemTaskRun
            {
                $this->spy->calls[] = ['complete', $id, $meta];

                return $this->run($id);
            }

            public function partial(string $id, ?array $meta = null): \Modules\TaskCenter\Models\SystemTaskRun
            {
                $this->spy->calls[] = ['partial', $id, $meta];

                return $this->run($id);
            }

            public function fail(string $id, string $errorCode, string $errorMessage): \Modules\TaskCenter\Models\SystemTaskRun
            {
                $this->spy->calls[] = ['fail', $id, $errorCode, $errorMessage];

                return $this->run($id);
            }

            public function cancel(string $id): \Modules\TaskCenter\Models\SystemTaskRun
            {
                $this->spy->calls[] = ['cancel', $id];

                return $this->run($id);
            }

            public function requeue(string $id, ?string $message = null, ?array $meta = null): \Modules\TaskCenter\Models\SystemTaskRun
            {
                $this->spy->calls[] = ['requeue', $id, $message, $meta];

                return $this->run($id);
            }

            public function get(string $id): \Modules\TaskCenter\Models\SystemTaskRun
            {
                return $this->run($id);
            }
        };

        $this->app->instance(TaskTrackerContract::class, $tracker);

        return $spy;
    }

    private function seedVisionModel(): void
    {
        /** @var CredentialVault $vault */
        $vault = app(CredentialVault::class);

        $provider = AiProvider::create([
            'key' => 'fake-vision',
            'name' => 'Fake Vision',
            'kind' => AiProvider::KIND_OFFICIAL,
            'driver' => AiProvider::DRIVER_OPENAI,
            'base_url' => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-vision-job'),
            'is_active' => true,
        ]);

        AiModel::create([
            'ai_provider_id' => $provider->id,
            'remote_model_id' => 'vision-fake-model',
            'label' => 'Vision Fake',
            'capabilities_json' => [
                AiModel::CAP_VISION,
                AiModel::CAP_TOOL_CALLING,
                AiModel::CAP_STRUCTURED_OUTPUT,
                AiModel::CAP_TEXT_GENERATION,
            ],
            'is_enabled' => true,
            'is_available' => true,
        ]);
    }

    private function fakeAgentSuccess(array $data): void
    {
        $this->seedVisionModel();
        DynamicStructuredStudioAgent::fake([$data]);
    }

    private function fakeAnalyzerThrow(\Throwable $e): void
    {
        $analyzer = \Mockery::mock(\Modules\VisualStyle\Services\VisualStyleAnalyzerService::class);
        $analyzer->shouldReceive('analyzeMedia')->andThrow($e);
        $this->app->instance(\Modules\VisualStyle\Services\VisualStyleAnalyzerService::class, $analyzer);
    }

    private function makeStyle(?int $mediaAssetId = null): VisualStyle
    {
        return VisualStyle::create([
            'name' => 'Test Style',
            'status' => 'draft',
            'reference_media_id' => $mediaAssetId,
            'created_by' => null,
        ]);
    }

    private function dnaPayload(): array
    {
        return [
            'composition' => ['camera_angle' => 'low_angle', 'framing_rule' => 'rule_of_thirds', 'depth_of_field' => 'shallow_dof'],
            'camera'      => ['lens_type' => '85mm', 'shot_medium' => 'photograph', 'perspective' => 'medium'],
            'lighting'    => ['tone' => 'warm_golden', 'key_light' => 'rim_light'],
            'environment' => ['setting' => 'studio', 'backdrop' => 'Nền xám tối giản.', 'atmosphere' => 'clean'],
            'color_mood'  => ['palette_hex' => ['#1A1A2E', '#E94560', '#FFFFFF'], 'temperature' => 'warm', 'contrast' => 'high', 'grade' => 'vivid'],
            'subject_rules' => ['preserve' => ['Giữ logo'], 'forbidden' => []],
            'style_constraints' => 'Ấm, điện ảnh.',
            'confidence' => 0.9,
            'taxonomy_suggestion' => [],
        ];
    }

    private function makeImageAsset(): \Modules\Media\Models\MediaAsset
    {
        $asset = \Modules\Media\Models\MediaAsset::create([
            'kind' => \Modules\Media\Models\MediaAsset::KIND_IMAGE,
            'title' => 'Ref',
            'visibility' => 'public',
            'checksum_sha256' => hash('sha256', (string) microtime(true) . rand()),
        ]);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $tmp = tempnam(sys_get_temp_dir(), 'tst_');
        file_put_contents($tmp, $png);
        $asset->addMedia($tmp)->toMediaCollection(\Modules\Media\Models\MediaAsset::COLLECTION_LIBRARY, 'media_public');

        return $asset;
    }

    public function test_job_marks_analyzed_and_completes_task_run(): void
    {
        $spy = $this->trackerSpy();
        $this->fakeAgentSuccess($this->dnaPayload());
        $asset = $this->makeImageAsset();
        $style = $this->makeStyle($asset->id);

        $job = new AnalyzeVisualStyleJob($style->id, 'task-run-uuid');
        $job->handle(app(TaskTrackerContract::class), app(\Modules\VisualStyle\Services\VisualStyleAnalyzerService::class));

        $style->refresh();

        $this->assertSame('analyzed', $style->status);
        $this->assertNotNull($style->analyzed_at);
        $this->assertSame('low_angle', $style->dna_json['composition']['camera_angle']);
        $this->assertSame(0.9, $style->dna_json['confidence']);
        $this->assertNotNull($style->analysis_meta_json);
        $this->assertSame('vision-fake-model', $style->analysis_meta_json['model']);

        $this->assertTrue(collect($spy->calls)->contains(fn ($c) => $c[0] === 'complete'));
        $this->assertFalse(collect($spy->calls)->contains(fn ($c) => $c[0] === 'fail'));
    }

    public function test_job_keeps_analyzing_and_throws_on_transient_error(): void
    {
        $spy = $this->trackerSpy();
        $this->fakeAnalyzerThrow(new \Modules\CoreAi\Exceptions\AiGatewayException('Rate limited', 'rate_limit'));
        $asset = $this->makeImageAsset();
        $style = $this->makeStyle($asset->id);

        try {
            $job = new AnalyzeVisualStyleJob($style->id, 'task-run-uuid');
            $job->handle(app(TaskTrackerContract::class), app(\Modules\VisualStyle\Services\VisualStyleAnalyzerService::class));
            $this->fail('Kỳ vọng ném lại để worker retry.');
        } catch (\Throwable $e) {
            $this->assertInstanceOf(\Modules\CoreAi\Exceptions\AiGatewayException::class, $e);
        }

        $style->refresh();
        $this->assertSame('analyzing', $style->status);
        $this->assertFalse(collect($spy->calls)->contains(fn ($c) => $c[0] === 'fail'));
    }

    public function test_job_fails_permanently_on_non_transient_error(): void
    {
        $spy = $this->trackerSpy();
        $this->fakeAnalyzerThrow(new \Modules\CoreAi\Exceptions\AiGatewayException('Lỗi vĩnh viễn', 'analyzer_error'));
        $asset = $this->makeImageAsset();
        $style = $this->makeStyle($asset->id);

        $job = new AnalyzeVisualStyleJob($style->id, 'task-run-uuid');
        $job->handle(app(TaskTrackerContract::class), app(\Modules\VisualStyle\Services\VisualStyleAnalyzerService::class));

        $style->refresh();
        $this->assertSame('failed', $style->status);
        $this->assertSame('analyzer_error', $style->analysis_meta_json['last_error_code'] ?? null);
        $this->assertSame('Lỗi vĩnh viễn', $style->analysis_meta_json['last_error'] ?? null);
        $this->assertTrue(collect($spy->calls)->contains(fn ($c) => $c[0] === 'fail' && $c[2] === 'analyzer_error'));
    }

    public function test_failed_hook_marks_failed_and_fails_task_run(): void
    {
        $spy = $this->trackerSpy();
        $asset = $this->makeImageAsset();
        $style = $this->makeStyle($asset->id);

        $job = new AnalyzeVisualStyleJob($style->id, 'task-run-uuid');
        $job->failed(new \Modules\CoreAi\Exceptions\AiGatewayException('Rate limit', 'rate_limit'));

        $style->refresh();
        $this->assertSame('failed', $style->status);
        $this->assertSame('rate_limit', $style->analysis_meta_json['last_error_code'] ?? null);
        $this->assertSame('Rate limit', $style->analysis_meta_json['last_error'] ?? null);
        $this->assertTrue(collect($spy->calls)->contains(fn ($c) => $c[0] === 'fail' && $c[2] === 'job_failed'));
    }

    public function test_job_requires_reference_media(): void
    {
        $spy = $this->trackerSpy();
        $style = $this->makeStyle(null);

        $job = new AnalyzeVisualStyleJob($style->id, 'task-run-uuid');
        $job->handle(app(TaskTrackerContract::class), app(\Modules\VisualStyle\Services\VisualStyleAnalyzerService::class));

        $style->refresh();
        $this->assertSame('failed', $style->status);
        $this->assertTrue(collect($spy->calls)->contains(fn ($c) => $c[0] === 'fail' && $c[2] === 'reference_media_missing'));
    }

    public function test_stale_job_does_not_overwrite_newer_reference_media_dna(): void
    {
        $spy = $this->trackerSpy();
        $this->fakeAgentSuccess($this->dnaPayload());
        $oldAsset = $this->makeImageAsset();
        $newAsset = $this->makeImageAsset();

        $style = VisualStyle::create([
            'name'               => 'Race Guard Style',
            'status'             => 'analyzed',
            'reference_media_id' => $newAsset->id,
            'dna_json'           => ['composition' => ['camera_angle' => 'high_angle']],
            'analysis_meta_json' => ['active_task_run_id' => 'newer-run-uuid'],
        ]);

        $staleJob = new AnalyzeVisualStyleJob($style->id, 'old-run-uuid', $oldAsset->id);
        $staleJob->handle(app(TaskTrackerContract::class), app(\Modules\VisualStyle\Services\VisualStyleAnalyzerService::class));

        $style->refresh();
        $this->assertSame($newAsset->id, $style->reference_media_id);
        $this->assertSame('high_angle', $style->dna_json['composition']['camera_angle']);

        $complete = collect($spy->calls)->first(fn ($c) => $c[0] === 'complete');
        $this->assertNotNull($complete);
        $this->assertTrue($complete[2]['skipped'] ?? false);
        $this->assertSame('stale_reference_media', $complete[2]['reason'] ?? null);
    }

    public function test_stateless_job_completes_task_run_with_dna_without_creating_visual_style(): void
    {
        $spy = $this->trackerSpy();
        $this->fakeAgentSuccess($this->dnaPayload());
        $asset = $this->makeImageAsset();

        $job = new AnalyzeVisualStyleJob(null, 'stateless-run-uuid', $asset->id);
        $job->handle(app(TaskTrackerContract::class), app(\Modules\VisualStyle\Services\VisualStyleAnalyzerService::class));

        $this->assertSame(0, VisualStyle::query()->count());
        $complete = collect($spy->calls)->first(fn ($c) => $c[0] === 'complete');
        $this->assertNotNull($complete);
        $this->assertSame($asset->id, $complete[2]['reference_media_id']);
        $this->assertIsArray($complete[2]['dna_json']);
        $this->assertArrayNotHasKey('visual_style_id', $complete[2]);
    }
}
