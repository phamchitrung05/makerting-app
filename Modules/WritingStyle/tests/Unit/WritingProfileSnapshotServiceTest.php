<?php

namespace Modules\WritingStyle\Tests\Unit;

use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\DnaBlueprintService;
use Modules\WritingStyle\Services\WritingProfileSnapshotService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Unit test WritingProfileSnapshotService (compile & snapshot).
 * =====================================================================
 */
class WritingProfileSnapshotServiceTest extends TestCase
{
    public function test_compile_prompt_skips_unknown_isolates_source_items_and_applies_overrides(): void
    {
        $blueprint = app(DnaBlueprintService::class);
        $snapshotService = app(WritingProfileSnapshotService::class);

        $dna = $blueprint->emptyDna();
        $dna['persona_stance']['self_pronouns'] = [
            'value'        => ['nhà em'],
            'state'        => DnaBlueprintService::STATE_OBSERVED,
            'scope'        => DnaBlueprintService::SCOPE_CROSS,
            'evidence_ids' => ['ev_01'],
        ];
        // emoji_usage cố tình để state=unknown -> không được biên dịch thành lệnh ép buộc.
        $dna['lexicon_mechanics']['emoji_usage'] = [
            'value'        => 'none_observed',
            'state'        => DnaBlueprintService::STATE_UNKNOWN,
            'scope'        => DnaBlueprintService::SCOPE_SINGLE,
            'evidence_ids' => [],
        ];
        $dna['guardrails_anchors']['source_specific_items'] = ['Thương hiệu ABC', 'Giá 199k'];
        $dna['guardrails_anchors']['style_anchors'] = [
            ['role' => 'Chốt hạ', 'excerpt' => 'Cố gắng hết mình thôi mà!'],
        ];

        $overrides = [
            'persona_stance' => [
                'audience_pronouns' => [
                    'value'        => ['dâu rể'],
                    'state'        => DnaBlueprintService::STATE_OBSERVED,
                    'scope'        => DnaBlueprintService::SCOPE_CROSS,
                    'evidence_ids' => [],
                ],
            ],
        ];

        $prompt = $snapshotService->compilePrompt($dna, [
            'total_words'             => 180,
            'avg_sentence_words'      => 12.5,
            'avg_paragraph_sentences' => 2.1,
            'question_ratio_pct'      => 10.0,
            'exclamation_ratio_pct'   => 15.0,
        ], $overrides);

        $this->assertStringContainsString('nhà em', $prompt);
        $this->assertStringContainsString('dâu rể', $prompt);
        $this->assertStringNotContainsString('Mật độ emoji', $prompt);
        $this->assertStringContainsString('12.5 từ/câu', $prompt);
        $this->assertStringContainsString('Cố gắng hết mình thôi mà!', $prompt);
        $this->assertStringContainsString('RANH GIỚI CHỐNG RÒ RỈ DỮ KIỆN MẪU', $prompt);
        $this->assertStringContainsString('Thương hiệu ABC, Giá 199k', $prompt);

        $profile = new WritingProfile([
            'name'               => 'Test Profile',
            'content_type'       => WritingContentType::SocialPost->value,
            'language'           => 'vi',
            'status'             => WritingProfileStatus::Active->value,
            'dna_schema_version' => 1,
            'dna_json'           => $dna,
            'overrides_json'     => $overrides,
            'metrics_json'       => ['total_words' => 180, 'avg_sentence_words' => 12.5],
        ]);
        $profile->id = 42;

        $dto = $snapshotService->snapshot($profile);
        $this->assertSame(42, $dto->id);
        $this->assertSame(['Thương hiệu ABC', 'Giá 199k'], $dto->sourceSpecificItems);
        $this->assertCount(1, $dto->styleAnchors);
        $this->assertStringContainsString('dâu rể', $dto->compiledSystemPrompt);
        $this->assertStringNotContainsString('Quy tắc ghép cặp xưng hô chuẩn tiếng Việt', $dto->compiledSystemPrompt);
    }

    public function test_sales_consultation_compiles_pronoun_pairing_rules_and_safeguard(): void
    {
        $blueprint = app(DnaBlueprintService::class);
        $snapshotService = app(WritingProfileSnapshotService::class);

        $salesType = WritingContentType::SalesConsultation->value;
        $dna = $blueprint->emptyDna($salesType);
        $dna['persona_stance']['self_pronouns'] = [
            'value'        => ['mình', 'em'],
            'state'        => DnaBlueprintService::STATE_OBSERVED,
            'scope'        => DnaBlueprintService::SCOPE_SINGLE,
            'evidence_ids' => [],
        ];
        $dna['persona_stance']['audience_pronouns'] = [
            'value'        => ['bạn', 'anh/chị'],
            'state'        => DnaBlueprintService::STATE_OBSERVED,
            'scope'        => DnaBlueprintService::SCOPE_SINGLE,
            'evidence_ids' => [],
        ];

        $overrides = [
            'persona_stance' => [
                'pronoun_pairing_rules' => [
                    [
                        'self_pronoun'     => 'mình',
                        'audience_pronoun' => 'bạn',
                        'context'          => 'Khách mới',
                    ],
                    [
                        'self_pronoun'     => 'em',
                        'audience_pronoun' => 'anh/chị',
                        'context'          => 'Khách xưng anh/chị trước',
                    ],
                ],
            ],
        ];

        $profile = new WritingProfile([
            'name'               => 'Tư Vấn Zalo OA',
            'content_type'       => $salesType,
            'language'           => 'vi',
            'status'             => WritingProfileStatus::Active->value,
            'dna_schema_version' => 1,
            'dna_json'           => $dna,
            'overrides_json'     => $overrides,
        ]);
        $profile->id = 77;

        $dto = $snapshotService->snapshot($profile);

        $this->assertStringContainsString('Cặp xưng hô bắt buộc (Khách mới): tự xưng "mình" ↔ gọi khách "bạn".', $dto->compiledSystemPrompt);
        $this->assertStringContainsString('Cặp xưng hô bắt buộc (Khách xưng anh/chị trước): tự xưng "em" ↔ gọi khách "anh/chị".', $dto->compiledSystemPrompt);
        $this->assertStringContainsString('Quy tắc ghép cặp xưng hô chuẩn tiếng Việt (BẮT BUỘC)', $dto->compiledSystemPrompt);
    }

    public function test_sales_consultation_omits_conflicting_avg_paragraph_sentences_and_adds_chat_rhythm_rule(): void
    {
        $blueprint = app(DnaBlueprintService::class);
        $snapshotService = app(WritingProfileSnapshotService::class);

        $salesType = WritingContentType::SalesConsultation->value;
        $dna = $blueprint->emptyDna($salesType);
        $dna['syntax_cadence']['paragraph_pacing'] = [
            'value'        => 'micro_1_2_lines',
            'state'        => DnaBlueprintService::STATE_OBSERVED,
            'scope'        => DnaBlueprintService::SCOPE_SINGLE,
            'evidence_ids' => [],
        ];

        $profile = new WritingProfile([
            'name'               => 'Tư Vấn Malibu 2',
            'content_type'       => $salesType,
            'language'           => 'vi',
            'status'             => WritingProfileStatus::Active->value,
            'dna_schema_version' => 1,
            'dna_json'           => $dna,
            'metrics_json'       => [
                'total_words'             => 1520,
                'avg_sentence_words'      => 13.8,
                'avg_paragraph_sentences' => 13.8,
                'question_ratio_pct'      => 0,
                'exclamation_ratio_pct'   => 0,
            ],
        ]);
        $profile->id = 2;

        $dto = $snapshotService->snapshot($profile);

        $this->assertStringContainsString('Xuống dòng rất thoáng (1–2 câu/đoạn, chuẩn mobile)', $dto->compiledSystemPrompt);
        $this->assertStringContainsString('Định hướng nhịp bong bóng chat tự nhiên', $dto->compiledSystemPrompt);
        $this->assertStringNotContainsString('(BẮT BUỘC): mỗi đoạn chỉ viết 1–2 câu', $dto->compiledSystemPrompt);
        $this->assertStringContainsString('~13.8 từ/câu', $dto->compiledSystemPrompt);
        $this->assertStringNotContainsString('Độ dài đoạn trung bình', $dto->compiledSystemPrompt);
    }

    public function test_sales_consultation_compiles_bubble_split_strategy_dna_field(): void
    {
        $blueprint = app(DnaBlueprintService::class);
        $snapshotService = app(WritingProfileSnapshotService::class);
        $salesType = WritingContentType::SalesConsultation->value;

        $sections = $blueprint->sections($salesType);
        $this->assertArrayHasKey('bubble_split_strategy', $sections['syntax_cadence']['fields']);

        $dnaSingle = $blueprint->emptyDna($salesType);
        $dnaSingle['syntax_cadence']['bubble_split_strategy'] = [
            'value'        => 'single_message',
            'state'        => DnaBlueprintService::STATE_OBSERVED,
            'scope'        => DnaBlueprintService::SCOPE_SINGLE,
            'evidence_ids' => [],
        ];

        $singlePrompt = $snapshotService->compilePrompt($dnaSingle, [], [], $salesType);
        $this->assertStringContainsString('Gọn 1 tin duy nhất', $singlePrompt);
        $this->assertStringContainsString('gom trọn câu trả lời mạch lạc trong 1 đoạn duy nhất', $singlePrompt);

        $quickPrompt = $snapshotService->compilePrompt($dnaSingle, [], [
            'syntax_cadence' => [
                'bubble_split_strategy' => 'quick_chat_bubbles',
            ],
        ], $salesType);
        $this->assertStringContainsString('Thoáng kiểu chat nhanh', $quickPrompt);
        $this->assertStringContainsString('giữ mỗi đoạn thật ngắn (1–2 câu)', $quickPrompt);
    }

    public function test_agent_content_type_compiles_icon_highlight_guardrails_and_chat_safeguards(): void
    {
        $blueprint = app(DnaBlueprintService::class);
        $snapshotService = app(WritingProfileSnapshotService::class);
        $agentType = WritingContentType::Agent->value;

        $dna = $blueprint->emptyDna($agentType);
        $dna['persona_stance']['author_role'] = [
            'value'        => 'executive_assistant',
            'state'        => DnaBlueprintService::STATE_OBSERVED,
            'scope'        => DnaBlueprintService::SCOPE_CROSS,
            'evidence_ids' => [],
        ];
        $dna['agent_communication_flow']['information_layout'] = [
            'value'        => 'icon_sections_highlight',
            'state'        => DnaBlueprintService::STATE_OBSERVED,
            'scope'        => DnaBlueprintService::SCOPE_CROSS,
            'evidence_ids' => [],
        ];
        $dna['agent_channel_guardrails']['chat_formatting_mode'] = [
            'value'        => 'structured_brackets_caps',
            'state'        => DnaBlueprintService::STATE_OBSERVED,
            'scope'        => DnaBlueprintService::SCOPE_CROSS,
            'evidence_ids' => [],
        ];
        $dna['agent_channel_guardrails']['preferred_section_icons'] = [
            'value'        => ['📌', '⚠️', '💰', '👉'],
            'state'        => DnaBlueprintService::STATE_OBSERVED,
            'scope'        => DnaBlueprintService::SCOPE_CROSS,
            'evidence_ids' => [],
        ];

        $profile = new WritingProfile([
            'name'               => 'Trợ lý Sếp Zalo Icon',
            'content_type'       => $agentType,
            'language'           => 'vi',
            'status'             => WritingProfileStatus::Active->value,
            'is_active'          => true,
            'dna_schema_version' => 1,
            'dna_json'           => $dna,
            'metrics_json'       => [
                'total_words'             => 620,
                'avg_sentence_words'      => 12.5,
                'avg_paragraph_sentences' => 10.0,
            ],
        ]);
        $profile->id = 9;

        $dto = $snapshotService->snapshot($profile);

        $this->assertStringContainsString('Trợ lý điều hành / Thư ký báo cáo trực tiếp cho Sếp', $dto->compiledSystemPrompt);
        $this->assertStringContainsString('Tách khối bằng Icon + dòng trống + highlight điểm nóng', $dto->compiledSystemPrompt);
        $this->assertStringContainsString('📌, ⚠️, 💰, 👉', $dto->compiledSystemPrompt);
        $this->assertStringContainsString('Quy tắc ghép cặp xưng hô chuẩn tiếng Việt', $dto->compiledSystemPrompt);
        $this->assertStringNotContainsString('Độ dài đoạn trung bình', $dto->compiledSystemPrompt);
    }

    public function test_compiler_skips_incomplete_pronoun_pairing_rules_rows_with_empty_pronouns(): void
    {
        $blueprint = app(DnaBlueprintService::class);
        $snapshotService = app(WritingProfileSnapshotService::class);
        $agentType = WritingContentType::Agent->value;

        $dna = $blueprint->emptyDna($agentType);
        $dna['persona_stance']['pronoun_pairing_rules'] = [
            'value' => [
                ['self_pronoun' => '', 'audience_pronoun' => '', 'context' => 'Báo cáo 1-1 với sếp'],
                ['self_pronoun' => 'em', 'audience_pronoun' => 'anh', 'context' => 'Trao đổi hằng ngày với sếp'],
            ],
            'state'        => DnaBlueprintService::STATE_INFERRED,
            'scope'        => DnaBlueprintService::SCOPE_SINGLE,
            'evidence_ids' => [],
        ];

        $compiled = $snapshotService->compilePrompt($dna, [], [], $agentType);

        $this->assertStringNotContainsString('tự xưng ""', $compiled);
        $this->assertStringNotContainsString('Báo cáo 1-1 với sếp', $compiled);
        $this->assertStringContainsString('tự xưng "em" ↔ gọi người nhận "anh"', $compiled);
    }
}
