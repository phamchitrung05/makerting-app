<?php

namespace Modules\VisualStyle\Services\Benchmark;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Taxonomy\Models\Category;
use Modules\Taxonomy\Models\Tag;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Enums\VisualStyleVersionStatus;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleReference;
use Modules\VisualStyle\Models\VisualStyleVersion;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Matching\VisualBriefSignalParser;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;
use Modules\VisualStyle\Services\VisualStyleDnaDefinition;
use RuntimeException;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đọc, kiểm chuẩn & nạp idempotent kho dữ liệu Pilot
 * Giai đoạn 3 (Task 3.1): 6 nhóm phong cách × 5 ảnh (30 mẫu) và bộ
 * 30 brief kiểm thử độc lập (`10 text` + `10 image` + `10 hybrid`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - loadCorpus() / loadBriefs(): đọc JSON bộ kho mẫu & 30 brief độc lập.
 * - validateDataset(): ủy quyền kiểm chuẩn cho `VisualStylePilotDatasetValidator`.
 * - seedCorpus(): nạp idempotent 6 Style V2, 30 ảnh tham chiếu, taxonomy & embedding.
 * - materializeBriefReference(): dựng ảnh khách (`case_only`) cho brief `image`/`hybrid`.
 * =====================================================================
 */
class VisualStylePilotDatasetService
{
    public const CORPUS_RELATIVE_PATH = 'Modules/VisualStyle/resources/benchmarks/pilot_styles_corpus.json';

    public const BRIEFS_RELATIVE_PATH = 'Modules/VisualStyle/resources/benchmarks/pilot_briefs_30.json';

    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        protected readonly VisualBriefSignalParser $parser,
        protected readonly ?VisualStyleEmbeddingService $embeddingService = null,
        protected readonly ?VisualStylePilotDatasetValidator $validator = null,
    ) {}

    /** @return array<string, mixed> */
    public function loadCorpus(): array
    {
        return $this->readJsonFile(base_path(self::CORPUS_RELATIVE_PATH));
    }

    /** @return array<string, mixed> */
    public function loadBriefs(): array
    {
        return $this->readJsonFile(base_path(self::BRIEFS_RELATIVE_PATH));
    }

    /** @return array{valid: bool, errors: list<string>, summary: array<string, mixed>} */
    public function validateDataset(): array
    {
        $validator = $this->validator ?? new VisualStylePilotDatasetValidator;

        return $validator->validate($this->loadCorpus(), $this->loadBriefs());
    }

    /**
     * CHỨC NĂNG: Nạp idempotent 6 Style V2 × 5 ảnh tham chiếu (30 mẫu) kèm Taxonomy, Version & Embedding.
     *
     * @return array{styles: array<string, VisualStyle>, references_count: int, synced_embeddings: int}
     */
    public function seedCorpus(bool $syncEmbeddings = true, ?int $userId = null): array
    {
        $corpus = $this->loadCorpus();
        $stylesSpec = is_array($corpus['styles'] ?? null) ? $corpus['styles'] : [];

        $seededStyles = [];
        $refCount = 0;

        DB::transaction(function () use ($stylesSpec, $userId, &$seededStyles, &$refCount): void {
            foreach ($stylesSpec as $styleSpec) {
                $slug = (string) $styleSpec['slug'];
                $designType = (string) ($styleSpec['design_type'] ?? 'print_label');
                $dnaNormalized = VisualStyleDnaDefinition::normalizeDnaV2((array) ($styleSpec['dna_json'] ?? []), $designType);

                $style = VisualStyle::query()
                    ->whereHas('slug', static fn ($q) => $q->where('slug', $slug))
                    ->first();
                if ($style === null) {
                    $style = new VisualStyle;
                    $style->created_by = $userId;
                }

                $style->fill([
                    'name'                  => (string) $styleSpec['name'],
                    'description'           => (string) ($styleSpec['description'] ?? ''),
                    'schema_version'        => '2.0',
                    'design_type'           => $designType,
                    'dna_json'              => $dnaNormalized,
                    'draft_dna_json'        => null,
                    'negative_prompt'       => (string) ($styleSpec['negative_prompt'] ?? ''),
                    'status'                => VisualStyleStatus::Active->value,
                    'is_enabled'            => true,
                    'version'               => max(1, (int) ($style->version ?? 1)),
                    'active_version_number' => max(1, (int) ($style->active_version_number ?? 1)),
                    'updated_by'            => $userId,
                ]);
                $style->save();
                $style->syncSlugNow($slug);

                $this->syncTaxonomy($style, (array) ($styleSpec['taxonomy'] ?? []));

                $refIds = [];
                foreach ((array) ($styleSpec['references'] ?? []) as $index => $refSpec) {
                    $ref = $this->upsertCorpusReference($style, $slug, $dnaNormalized, $refSpec, $index, $userId);
                    $refIds[] = $ref->id;
                    $refCount++;
                }

                VisualStyleVersion::query()->updateOrCreate(
                    [
                        'visual_style_id' => $style->id,
                        'version_number'  => $style->active_version_number,
                    ],
                    [
                        'schema_version'            => '2.0',
                        'design_type'               => $designType,
                        'dna_json'                  => $dnaNormalized,
                        'subject_rules_json'        => $dnaNormalized['subject_rules'] ?? ['preserve' => [], 'forbidden' => []],
                        'field_locks_json'          => [],
                        'source_reference_ids_json' => $refIds,
                        'negative_prompt'           => $style->negative_prompt,
                        'status'                    => VisualStyleVersionStatus::Published->value,
                        'change_note'               => 'Phát hành chuẩn kho mẫu Pilot Giai đoạn 3 (Task 3.1).',
                        'published_by'              => $userId,
                        'published_at'              => now(),
                        'created_by'                => $userId,
                    ],
                );

                $seededStyles[$slug] = $style->fresh(['categories', 'tags', 'references']);
            }
        });

        $syncedEmbeddings = 0;
        if ($syncEmbeddings && $this->embeddingService !== null) {
            foreach ($seededStyles as $style) {
                try {
                    if ($this->embeddingService->syncStyle($style) !== null) {
                        $syncedEmbeddings++;
                    }
                } catch (Throwable) {
                    // Fail-safe khi không có embedding API trong môi trường offline.
                }
            }
        }

        return [
            'styles'            => $seededStyles,
            'references_count'  => $refCount,
            'synced_embeddings' => $syncedEmbeddings,
        ];
    }

    /** CHỨC NĂNG: Dựng `VisualReference` khách độc lập (`case_only`) cho brief `image`/`hybrid`. */
    public function materializeBriefReference(array $brief, ?int $userId = null): ?VisualReference
    {
        $qRef = is_array($brief['query_reference'] ?? null) ? $brief['query_reference'] : null;
        if ($qRef === null) {
            return null;
        }

        $id = (string) ($brief['id'] ?? 'brief');
        $code = (string) ($qRef['code'] ?? ('qref_' . Str::slug($id)));
        $sha256 = VisualStylePilotDatasetValidator::deterministicSha256('brief:' . $id . ':' . $code);
        $paletteHex = array_values((array) ($qRef['palette_hex'] ?? []));
        $metrics = $this->buildPythonMetrics($paletteHex);

        $reference = VisualReference::query()->updateOrCreate(
            ['sha256' => $sha256],
            [
                'source_type'          => VisualReferenceSource::Customer->value,
                'source_note'          => (string) ($qRef['source_note'] ?? "Ảnh khách kiểm thử {$id}"),
                'usage_scope'          => VisualReferenceUsageScope::CaseOnly->value,
                'allow_image_gen_ref'  => false,
                'revision'             => 1,
                'phash'                => substr($sha256, 0, 16),
                'dhash'                => substr($sha256, 16, 16),
                'duplicate_family_key' => 'brief_fam_' . $code,
                'python_metrics_json'  => $metrics,
                'status'               => VisualReference::STATUS_READY,
                'created_by'           => $userId,
            ],
        );

        $designType = (string) ($brief['design_type'] ?? 'print_label');
        $rawDna = VisualStyleDnaDefinition::normalizeDnaV2((array) ($qRef['dna_json'] ?? []), $designType);
        $exclusions = is_array($qRef['content_exclusions'] ?? null) ? $qRef['content_exclusions'] : [];

        VisualReferenceAnalysis::query()->updateOrCreate(
            [
                'visual_reference_id' => $reference->id,
                'reference_revision'  => 1,
            ],
            [
                'schema_version'          => '2.0',
                'raw_dna_json'            => $rawDna,
                'section_states_json'     => $this->buildSectionStates($rawDna),
                'normalized_traits_json'  => $rawDna,
                'content_exclusions_json' => $exclusions,
                'metrics_json'            => $metrics,
                'confidence'              => 0.92,
                'model_name'              => 'pilot-fixture-v1',
                'provider_key'            => 'benchmark',
                'prompt_version'          => 2,
                'is_stale'                => false,
            ],
        );

        return $reference->fresh(['latestAnalysis']);
    }

    /** @param array<string, mixed> $styleDna @param array<string, mixed> $refSpec */
    private function upsertCorpusReference(
        VisualStyle $style,
        string $styleSlug,
        array $styleDna,
        array $refSpec,
        int $index,
        ?int $userId,
    ): VisualReference {
        $code = (string) $refSpec['code'];
        $sha256 = VisualStylePilotDatasetValidator::deterministicSha256('corpus:' . $styleSlug . ':' . $code);
        $paletteHex = array_values((array) ($refSpec['palette_hex'] ?? ($styleDna['color_mood']['palette_hex'] ?? [])));
        $metrics = $this->buildPythonMetrics($paletteHex);

        $reference = VisualReference::query()->updateOrCreate(
            ['sha256' => $sha256],
            [
                'source_type'          => VisualReferenceSource::Upload->value,
                'source_note'          => (string) ($refSpec['source_note'] ?? $code),
                'usage_scope'          => VisualReferenceUsageScope::LibraryShared->value,
                'allow_image_gen_ref'  => true,
                'revision'             => 1,
                'phash'                => substr($sha256, 0, 16),
                'dhash'                => substr($sha256, 16, 16),
                'duplicate_family_key' => (string) ($refSpec['duplicate_family_key'] ?? ('fam_' . $code)),
                'python_metrics_json'  => $metrics,
                'status'               => VisualReference::STATUS_READY,
                'created_by'           => $userId,
            ],
        );

        VisualStyleReference::query()->updateOrCreate(
            [
                'visual_style_id'     => $style->id,
                'visual_reference_id' => $reference->id,
            ],
            [
                'role'                => (string) ($refSpec['role'] ?? 'core'),
                'is_negative_example' => false,
                'review_state'        => 'approved',
                'sort_order'          => $index,
                'note'                => (string) ($refSpec['source_note'] ?? ''),
                'added_by'            => $userId,
            ],
        );

        $refDna = $styleDna;
        if ($paletteHex !== []) {
            $refDna['color_mood']['palette_hex'] = $paletteHex;
        }

        VisualReferenceAnalysis::query()->updateOrCreate(
            [
                'visual_reference_id' => $reference->id,
                'reference_revision'  => 1,
            ],
            [
                'schema_version'          => '2.0',
                'raw_dna_json'            => $refDna,
                'section_states_json'     => $this->buildSectionStates($refDna),
                'normalized_traits_json'  => $refDna,
                'content_exclusions_json' => is_array($refSpec['content_exclusions'] ?? null) ? $refSpec['content_exclusions'] : [],
                'metrics_json'            => $metrics,
                'confidence'              => 0.95,
                'model_name'              => 'pilot-fixture-v1',
                'provider_key'            => 'benchmark',
                'prompt_version'          => 2,
                'is_stale'                => false,
            ],
        );

        return $reference;
    }

    /** @param array<string, mixed> $taxonomy */
    private function syncTaxonomy(VisualStyle $style, array $taxonomy): void
    {
        $catIds = [];
        foreach ((array) ($taxonomy['categories'] ?? []) as $name) {
            $trimmed = trim((string) $name);
            if ($trimmed === '') {
                continue;
            }
            $cat = Category::query()->firstOrCreate(
                ['slug' => Str::slug($trimmed), 'scope' => 'visual_style'],
                ['name' => $trimmed, 'status' => 'active'],
            );
            $catIds[] = $cat->id;
        }
        if ($catIds !== []) {
            $style->categories()->sync($catIds);
        }

        $tagIds = [];
        foreach ((array) ($taxonomy['tags'] ?? []) as $name) {
            $trimmed = trim((string) $name);
            if ($trimmed === '') {
                continue;
            }
            $tag = Tag::query()->firstOrCreate(
                ['slug' => Str::slug($trimmed), 'scope' => 'visual_style'],
                ['name' => $trimmed, 'status' => 'active'],
            );
            $tagIds[] = $tag->id;
        }
        if ($tagIds !== []) {
            $style->tags()->sync($tagIds);
        }
    }

    /** @param list<string> $paletteHex @return array<string, mixed> */
    private function buildPythonMetrics(array $paletteHex): array
    {
        $paletteLab = [];
        $count = max(1, count($paletteHex));
        $weights = match ($count) {
            1       => [1.0],
            2       => [0.65, 0.35],
            3       => [0.50, 0.30, 0.20],
            default => [0.45, 0.25, 0.18, 0.12],
        };

        foreach (array_slice($paletteHex, 0, 4) as $i => $hex) {
            $lab = $this->parser->hexToLab((string) $hex);
            if ($lab !== null) {
                $paletteLab[] = [
                    'hex'   => strtoupper((string) $hex),
                    'lab'   => $lab,
                    'ratio' => $weights[$i] ?? round(1.0 / $count, 2),
                ];
            }
        }

        return ['palette' => $paletteLab, 'palette_lab' => $paletteLab, 'source' => 'pilot_dataset_v1'];
    }

    /** @param array<string, mixed> $dna @return array<string, string> */
    private function buildSectionStates(array $dna): array
    {
        $states = [];
        foreach (VisualStyleDnaAdapter::allSections() as $section) {
            $group = $dna[$section] ?? null;
            $hasValue = is_array($group) && array_filter($group, static fn ($v) => $v !== null && $v !== '' && $v !== []) !== [];
            $states[$section] = $hasValue ? VisualStyleDnaAdapter::STATE_APPLICABLE : VisualStyleDnaAdapter::STATE_UNSET;
        }

        return $states;
    }

    /** @return array<string, mixed> */
    private function readJsonFile(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("Không tìm thấy tệp dữ liệu chuẩn VisualStyle tại: {$path}");
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (! is_array($decoded)) {
            throw new RuntimeException("Nội dung JSON không hợp lệ tại: {$path}");
        }

        return $decoded;
    }
}
