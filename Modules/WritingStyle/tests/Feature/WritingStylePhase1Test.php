<?php

namespace Modules\WritingStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Registries\SlugRegistry;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use Modules\Taxonomy\Models\Category;
use Modules\Taxonomy\Models\Tag;
use Modules\Taxonomy\Registries\TaxonomyRegistry;
use Modules\WritingStyle\Adapters\WritingProfileAnalyzeTaskCenterAdapter;
use Modules\WritingStyle\Adapters\WritingProfileLabTaskCenterAdapter;
use Modules\WritingStyle\Enums\SampleSourceType;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Models\WritingProfileSample;
use Modules\WritingStyle\Services\DnaBlueprintService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test nền tảng Phase 1 của module WritingStyle.
 * =====================================================================
 *
 * Kiểm chứng:
 * - Đăng ký Registry vào Core (SlugRegistry), Taxonomy (TaxonomyRegistry),
 *   Identity (PermissionRegistry) và TaskCenter (2 Adapter + Timeline steps).
 * - Migrations bảng `writing_profiles` & `writing_profile_samples`.
 * - Traits `HasSlug`, `HasTaxonomy`, `SoftDeletes` và helper trạng thái model.
 * =====================================================================
 */
class WritingStylePhase1Test extends TestCase
{
    use RefreshDatabase;

    public function test_module_registrars_populate_core_taxonomy_identity_and_task_center(): void
    {
        $slugReg = app(SlugRegistry::class);
        $this->assertSame(WritingProfile::class, $slugReg->resolve('writing_profile'));

        $taxReg = app(TaxonomyRegistry::class);
        $this->assertSame(WritingProfile::class, $taxReg->resolve('writing_profile'));

        $permReg = app(PermissionRegistry::class);
        $allModules = $permReg->all();
        $this->assertArrayHasKey('writingstyle', $allModules);
        $this->assertArrayHasKey('writing.profile.view', $allModules['writingstyle']['permissions']);
        $this->assertArrayHasKey('writing.evaluate', $allModules['writingstyle']['permissions']);

        $taskReg = app(TaskRunAdapterRegistry::class);
        $this->assertTrue($taskReg->has(WritingProfileAnalyzeTaskCenterAdapter::MODULE, WritingProfileAnalyzeTaskCenterAdapter::TASK_TYPE));
        $this->assertTrue($taskReg->has(WritingProfileLabTaskCenterAdapter::MODULE, WritingProfileLabTaskCenterAdapter::TASK_TYPE));

        $tracker = app(TaskTrackerContract::class);
        $analyzeTask = $tracker->create(new CreateTaskRunDto(
            dedupeKey: 'ws-p1-analyze',
            module: WritingProfileAnalyzeTaskCenterAdapter::MODULE,
            taskType: WritingProfileAnalyzeTaskCenterAdapter::TASK_TYPE,
            title: '',
            meta: ['name' => 'Huệ thôi mà', 'sample_count' => 2, 'total_words' => 240],
        ));
        $this->assertSame('Giải mã DNA văn phong — Huệ thôi mà', $analyzeTask->title);
        $this->assertCount(4, $taskReg->steps($analyzeTask));
    }

    public function test_writing_profile_and_samples_crud_slug_taxonomy_and_lifecycle(): void
    {
        $blueprint = app(DnaBlueprintService::class);
        $dna = $blueprint->emptyDna();

        $profile = WritingProfile::create([
            'name'               => 'Giọng kể chuyện đời thường',
            'description'        => 'Phong cách ấm áp, dí dỏm nhẹ',
            'content_type'       => WritingContentType::SocialPost->value,
            'status'             => WritingProfileStatus::Draft->value,
            'is_active'          => true,
            'dna_schema_version' => $blueprint->schemaVersion(),
            'dna_json'           => $dna,
        ]);

        $this->assertNotEmpty($profile->slugText);

        $sample = WritingProfileSample::create([
            'writing_profile_id' => $profile->id,
            'source_type'        => SampleSourceType::Paste->value,
            'source_label'       => 'Bài mẫu số 1',
            'raw_content'        => 'Hôm nay chạy xưởng hơi bận nhưng mà vui nha!',
            'word_count'         => 11,
            'sort_order'         => 0,
        ]);

        $this->assertCount(1, $profile->samples()->get());
        $this->assertSame($profile->id, $sample->profile->id);

        $category = Category::create(['name' => 'Đời sống', 'scope' => 'writing_profile']);
        $tag = Tag::create(['name' => 'Gần gũi', 'scope' => 'writing_profile']);
        $profile->syncTaxonomyWithNew([
            'categories' => [$category->id],
            'tags'       => [$tag->id],
        ]);
        $this->assertCount(1, $profile->categories()->get());
        $this->assertCount(1, $profile->tags()->get());

        $this->assertFalse($profile->isUsable());
        $profile->markAnalyzing();
        $this->assertSame(WritingProfileStatus::Analyzing->value, $profile->status);
        $profile->markAnalyzed();
        $this->assertTrue($profile->isUsable());
        $profile->markActive();
        $this->assertTrue($profile->isActive());

        // Soft delete giữ bản ghi trong withTrashed; forceDelete dọn sạch slug.
        $profile->delete();
        $this->assertNull(WritingProfile::find($profile->id));
        $this->assertNotNull(WritingProfile::withTrashed()->find($profile->id));

        $profile->forceDelete();
        $this->assertNull(WritingProfile::withTrashed()->find($profile->id));
        $this->assertSame(0, $profile->slugs()->count());
    }
}
