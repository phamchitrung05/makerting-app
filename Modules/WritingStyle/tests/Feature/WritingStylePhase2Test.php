<?php

namespace Modules\WritingStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiAgentStudio\Agents\DynamicStructuredStudioAgent;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\Identity\Models\User;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\WritingStyle\Adapters\WritingProfileAnalyzeTaskCenterAdapter;
use Modules\WritingStyle\Ai\Presets\WritingProfileAnalyzerPreset;
use Modules\WritingStyle\Enums\SampleSourceType;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Jobs\AnalyzeWritingProfileJob;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\DnaBlueprintService;
use Modules\WritingStyle\Services\WritingStyleAnalyzerService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test Phase 2 (AnalyzerService + AnalyzeJob).
 * =====================================================================
 */
class WritingStylePhase2Test extends TestCase
{
    use RefreshDatabase;

    private function seedTextModel(): array
    {
        /** @var CredentialVault $vault */
        $vault = app(CredentialVault::class);
        $provider = AiProvider::create([
            'key'               => 'openai-writing-test',
            'name'              => 'OpenAI Test',
            'kind'              => AiProvider::KIND_OFFICIAL,
            'driver'            => AiProvider::DRIVER_OPENAI,
            'base_url'          => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-fake-writing'),
            'is_active'         => true,
        ]);
        $model = AiModel::create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'gpt-4o-mini-test',
            'label'             => 'GPT-4o Mini Test',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_STRUCTURED_OUTPUT],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);

        return [$provider, $model];
    }

    private function makeFakeDnaPayload(string $realQuote): array
    {
        $dna = app(DnaBlueprintService::class)->emptyDna();

        $dna['persona_stance']['author_role'] = [
            'value'        => 'brand_host',
            'state'        => 'observed',
            'scope'        => 'single_sample',
            'evidence_ids' => ['ev_01'],
        ];
        $dna['persona_stance']['self_pronouns'] = [
            'value'        => ['nhà em'],
            'state'        => 'observed',
            'scope'        => 'single_sample',
            'evidence_ids' => ['ev_01', 'ev_fake'],
        ];
        $dna['persona_stance']['audience_pronouns'] = [
            'value'        => ['dâu rể'],
            'state'        => 'observed',
            'scope'        => 'single_sample',
            'evidence_ids' => ['ev_fake'], // Chỉ có fake evidence -> phải bị hạ xuống inferred!
        ];
        $dna['guardrails_anchors']['source_specific_items'] = ['Thiệp Cưới Hoa Sen', '199k'];
        $dna['guardrails_anchors']['style_anchors'] = [
            ['role' => 'Mở bài', 'excerpt' => $realQuote],
            ['role' => 'Kết bài', 'excerpt' => 'Anchor bịa đặt hoàn toàn không có trong bài mẫu'],
        ];
        $dna['style_summary'] = 'Giọng chủ tiệm gần gũi, xưng nhà em thân mật.';
        $dna['confidence'] = 0.88;
        $dna['category_suggestions'] = ['Bán hàng gần gũi'];
        $dna['tag_suggestions'] = ['Thân mật', 'Khẩu ngữ'];
        $dna['evidence'] = [
            ['id' => 'ev_01', 'sample_index' => 0, 'excerpt' => $realQuote],
            ['id' => 'ev_fake', 'sample_index' => 0, 'excerpt' => 'Câu trích hoàn toàn không tồn tại trong bài mẫu'],
        ];

        return $dna;
    }

    public function test_analyzer_service_syncs_agent_verifies_evidence_and_compiles_prompt(): void
    {
        $this->seedTextModel();
        $user = User::create([
            'name'     => 'Admin',
            'email'    => 'ws-analyzer@test.local',
            'password' => Hash::make('secret123'),
        ]);

        $sampleText = 'Dâu rể ơi, nhà em vừa về mẫu thiệp cưới hoa sen ép kim cực xinh nha! '
            . 'Giá chỉ từ 199k cho combo 100 thiệp thôi mà.';

        DynamicStructuredStudioAgent::fake([
            $this->makeFakeDnaPayload('Dâu rể ơi, nhà em vừa về mẫu thiệp cưới hoa sen ép kim cực xinh nha!'),
        ]);

        /** @var WritingStyleAnalyzerService $analyzer */
        $analyzer = app(WritingStyleAnalyzerService::class);
        $out = $analyzer->analyzeSamples([
            [
                'source_type'  => SampleSourceType::Paste->value,
                'source_label' => 'Mẫu thiệp cưới',
                'raw_content'  => $sampleText,
            ],
        ], ['name' => 'Thiệp Cưới Nhà Em', 'content_type' => WritingContentType::SocialPost->value], null, $user->id);

        // Agent `writing_style.dna_analyzer` phải tự được đồng bộ trong bảng ai_agents.
        $agent = AiAgent::query()->where('code', WritingProfileAnalyzerPreset::CODE)->first();
        $this->assertNotNull($agent);
        $this->assertSame(AiAgent::SCOPE_WRITING_STYLE, $agent->module_scope);

        $dnaArr = $out['dna']->toArray();
        // Trích dẫn giả `ev_fake` và anchor bịa đặt phải bị loại bỏ kèm cảnh báo.
        $this->assertCount(1, $dnaArr['evidence']);
        $this->assertSame('ev_01', $dnaArr['evidence'][0]['id']);
        $this->assertCount(1, $dnaArr['guardrails_anchors']['style_anchors']);
        $this->assertSame('Mở bài', $dnaArr['guardrails_anchors']['style_anchors'][0]['role']);
        $this->assertNotEmpty($out['warnings']);

        // `audience_pronouns` chỉ trỏ tới `ev_fake` -> tự hạ state từ observed xuống inferred.
        $this->assertSame(DnaBlueprintService::STATE_OBSERVED, $dnaArr['persona_stance']['self_pronouns']['state']);
        $this->assertSame(['ev_01'], $dnaArr['persona_stance']['self_pronouns']['evidence_ids']);
        $this->assertSame(DnaBlueprintService::STATE_INFERRED, $dnaArr['persona_stance']['audience_pronouns']['state']);

        // Prompt biên dịch phải có xưng hô + cách ly dữ kiện mẫu.
        $this->assertStringContainsString('nhà em', $out['compiled_system_prompt']);
        $this->assertStringContainsString('Thiệp Cưới Hoa Sen', $out['compiled_system_prompt']);
        $this->assertGreaterThan(15, $out['metrics']['total_words']);
    }

    public function test_analyze_writing_profile_job_supports_stateless_and_bound_modes(): void
    {
        $this->seedTextModel();
        $sampleText = 'Hôm nay xưởng in chạy hết công suất nhưng tối về vẫn thấy vui nha cả nhà!';
        $realQuote = 'Hôm nay xưởng in chạy hết công suất nhưng tối về vẫn thấy vui nha cả nhà!';

        DynamicStructuredStudioAgent::fake([
            $this->makeFakeDnaPayload($realQuote),
            $this->makeFakeDnaPayload($realQuote),
        ]);

        /** @var TaskTrackerContract $tracker */
        $tracker = app(TaskTrackerContract::class);

        // Mode 1: Stateless (tạo mới chưa ghi writing_profiles).
        $statelessTask = $tracker->create(new CreateTaskRunDto(
            dedupeKey: 'ws-stateless-test',
            module: WritingProfileAnalyzeTaskCenterAdapter::MODULE,
            taskType: WritingProfileAnalyzeTaskCenterAdapter::TASK_TYPE,
            title: '',
            meta: ['name' => 'Nháp mới'],
        ));

        $statelessJob = new AnalyzeWritingProfileJob(
            writingProfileId: null,
            taskRunId:        $statelessTask->id,
            rawSamples:       [[
                'source_type' => SampleSourceType::Paste->value,
                'raw_content' => $sampleText,
            ]],
            options: ['name' => 'Nháp mới'],
        );
        app()->call([$statelessJob, 'handle']);

        $doneStateless = SystemTaskRun::findOrFail($statelessTask->id);
        $this->assertSame(SystemTaskRun::STATUS_COMPLETED, $doneStateless->status);
        $this->assertSame(0, WritingProfile::count());
        $this->assertIsArray($doneStateless->meta_json['dna_json'] ?? null);
        $this->assertNotEmpty($doneStateless->meta_json['compiled_system_prompt'] ?? '');

        // Mode 2: Bound to existing WritingProfile -> cập nhật hồ sơ + lưu samples.
        $profile = WritingProfile::create([
            'name'         => 'Xưởng In Thân Thiện',
            'content_type' => WritingContentType::SocialPost->value,
            'status'       => WritingProfileStatus::Draft->value,
            'is_active'    => true,
        ]);

        $boundTask = $tracker->create(new CreateTaskRunDto(
            dedupeKey: 'ws-bound-test',
            module: WritingProfileAnalyzeTaskCenterAdapter::MODULE,
            taskType: WritingProfileAnalyzeTaskCenterAdapter::TASK_TYPE,
            title: '',
            taskableType: WritingProfile::class,
            taskableId: (string) $profile->id,
            meta: ['name' => $profile->name],
        ));

        $boundJob = new AnalyzeWritingProfileJob(
            writingProfileId: $profile->id,
            taskRunId:        $boundTask->id,
            rawSamples:       [[
                'source_type' => SampleSourceType::Paste->value,
                'raw_content' => $sampleText,
            ]],
        );
        app()->call([$boundJob, 'handle']);

        $profile->refresh();
        $this->assertSame(WritingProfileStatus::Analyzed->value, $profile->status);
        $this->assertNotNull($profile->dna_json);
        $this->assertNotEmpty($profile->compiled_system_prompt);
        $this->assertCount(1, $profile->samples()->get());
        $this->assertSame($boundTask->id, $profile->analysis_meta_json['last_task_run_id'] ?? null);
    }

    public function test_analyzer_service_downgrades_observed_to_inferred_when_all_evidence_invalid(): void
    {
        $this->seedTextModel();

        DynamicStructuredStudioAgent::fake([
            $this->makeFakeDnaPayload('Đoạn trích hoàn toàn không xuất hiện trong bài mẫu gốc'),
        ]);

        /** @var WritingStyleAnalyzerService $analyzer */
        $analyzer = app(WritingStyleAnalyzerService::class);
        $out = $analyzer->analyzeSamples([
            [
                'source_type'  => SampleSourceType::Paste->value,
                'source_label' => 'Mẫu thực tế',
                'raw_content'  => 'Chào anh chị, hôm nay bên em giới thiệu bộ sưu tập thu đông mới nhất ạ.',
            ],
        ], ['name' => 'Test All Invalid Evidence']);

        $dnaArr = $out['dna']->toArray();
        $this->assertSame([], $dnaArr['evidence']);
        $this->assertSame([], $dnaArr['guardrails_anchors']['style_anchors']);
        $this->assertSame(DnaBlueprintService::STATE_INFERRED, $dnaArr['persona_stance']['author_role']['state']);
        $this->assertSame(DnaBlueprintService::STATE_INFERRED, $dnaArr['persona_stance']['self_pronouns']['state']);
        $this->assertSame([], $dnaArr['persona_stance']['self_pronouns']['evidence_ids']);
        $this->assertGreaterThanOrEqual(2, count($out['warnings']));
    }

    public function test_analyzer_service_uses_specialized_dna_schema_for_sales_consultation(): void
    {
        $this->seedTextModel();
        $sampleText = 'Dạ em chào anh chị ạ, mẫu áo thun này bên em đang có sẵn đủ size M đến XXL nhé!';

        $salesDna = app(DnaBlueprintService::class)->emptyDna(WritingContentType::SalesConsultation->value);
        $salesDna['sales_consultation_flow']['chat_opening_warmth'] = [
            'value'        => 'warm_polite_greeting',
            'state'        => 'observed',
            'scope'        => 'single_sample',
            'evidence_ids' => ['ev_01'],
        ];
        $salesDna['style_summary'] = 'Giọng tư vấn viên lễ phép, gần gũi với kính ngữ dạ/ạ.';
        $salesDna['confidence'] = 0.9;
        $salesDna['evidence'] = [
            ['id' => 'ev_01', 'sample_index' => 0, 'excerpt' => $sampleText],
        ];

        DynamicStructuredStudioAgent::fake([$salesDna]);

        /** @var WritingStyleAnalyzerService $analyzer */
        $analyzer = app(WritingStyleAnalyzerService::class);
        $out = $analyzer->analyzeSamples([
            [
                'source_type'  => SampleSourceType::Paste->value,
                'source_label' => 'Mẫu tư vấn bán hàng',
                'raw_content'  => $sampleText,
            ],
        ], [
            'name'         => 'Sale Shop Quần Áo',
            'content_type' => WritingContentType::SalesConsultation->value,
        ]);

        $dnaArr = $out['dna']->toArray();
        $this->assertArrayHasKey('sales_consultation_flow', $dnaArr);
        $this->assertArrayHasKey('objection_and_trust', $dnaArr);
        $this->assertArrayNotHasKey('discourse_structure', $dnaArr);
        $this->assertSame('warm_polite_greeting', $dnaArr['sales_consultation_flow']['chat_opening_warmth']['value']);
        $this->assertStringContainsString('Chào hỏi lễ phép', $out['compiled_system_prompt']);
    }
}
