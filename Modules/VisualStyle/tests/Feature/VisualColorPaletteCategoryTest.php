<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaBridge;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaPresenter;
use Modules\VisualStyle\Services\Dna\VisualStyleV2AnalyzerService;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingTextBuilder;
use Modules\VisualStyle\Services\Ingredients\DesignIngredientQueryBuilder;
use Modules\VisualStyle\Services\Ingredients\PinterestBoardSyncService;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientDescriptionBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra ngăn Bảng màu và khả năng đọc chất liệu nền cũ.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_categories(): kiểm tra thứ tự, nhãn và vai trò.
 * - test_dna_for_every_category(): kiểm tra phân tích, vector và hiển thị DNA.
 * - test_library_api(): kiểm tra đếm, lọc và chuyển ngăn.
 * - boardNames(), test_board_category(): kiểm tra ưu tiên từ khóa Pinterest.
 * - test_search_queries(): kiểm tra hậu tố tìm kiếm.
 * - test_palette_traits(): kiểm tra thay toàn bộ nhóm màu.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Chất liệu giả lập, DNA và tên board mẫu.
 * - OUTPUT: Kết quả PHPUnit trên SQLite trong bộ nhớ.
 * =====================================================================
 */
class VisualColorPaletteCategoryTest extends TestCase
{
    use RefreshDatabase;

    /** INPUT: Enum ngăn. OUTPUT: Xác nhận thứ tự và phạm vi học màu. */
    public function test_categories(): void
    {
        $this->assertSame([
            'full_design', 'typography', 'layout_frame', 'background_texture', 'color_palette', 'decoration_motif',
        ], VisualIngredientCategory::values());
        $this->assertSame('Chất liệu nền', VisualIngredientCategory::BackgroundTexture->label());
        $palette = VisualIngredientCategory::ColorPalette;
        $this->assertSame('Bảng màu', $palette->label());
        $this->assertSame(VisualReferenceRole::ColorOnly, $palette->defaultRole());
        $this->assertSame(['color_mood'], $palette->dnaSections());
    }

    /** INPUT: DNA có cả nền và màu. OUTPUT: Mọi ngăn xử lý được, bảng màu chỉ lấy nhóm màu. */
    public function test_dna_for_every_category(): void
    {
        $analyzer = app(VisualStyleV2AnalyzerService::class);
        $embedding = app(VisualStyleEmbeddingTextBuilder::class);
        $prompt = new ReflectionMethod($analyzer, 'buildAnalysisPromptPayload');
        $sections = new ReflectionMethod($embedding, 'primarySectionsForCategory');
        $presenter = app(VisualIngredientDnaPresenter::class);
        $builder = app(VisualIngredientDescriptionBuilder::class);
        $dna = [
            'environment' => ['background_type' => 'textured'],
            'color_mood' => ['temperature' => 'warm'],
        ];

        foreach (VisualIngredientCategory::cases() as $category) {
            $payload = $prompt->invoke($analyzer, $category, true, null, null, null);
            $primary = $sections->invoke($embedding, $category);
            $groups = $presenter->present($category->value, $dna, null)['groups'];
            $description = $builder->build($category->value, $dna);
            $this->assertSame($category->value, $payload['ingredient_category']);

            if ($category === VisualIngredientCategory::ColorPalette) {
                // Bảng màu được đo từ mã màu, không gửi hướng dẫn cho AI.
                $this->assertSame('', $payload['ingredient_focus']);
                $this->assertSame(['color_mood'], $primary);
                $this->assertSame(['color_mood'], array_column($groups, 'key'));
                $this->assertNotSame('', $description);
                $this->assertSame($builder->build('color_palette', ['color_mood' => $dna['color_mood']]), $description);
            } elseif ($category === VisualIngredientCategory::BackgroundTexture) {
                $this->assertSame(['environment', 'color_mood'], array_column($groups, 'key'));
            }
        }
    }

    /**
     * INPUT: Người dùng có quyền xem và tạo, hai mẫu dùng chung.
     * OUTPUT: Số lượng toàn kho, kết quả lọc và ngăn sau PATCH.
     * SIDE EFFECT: Ghi dữ liệu kiểm thử trong giao dịch, giả lập hàng đợi.
     */
    public function test_library_api(): void
    {
        Queue::fake();
        $user = User::query()->create([
            'name' => 'Quản lý kho', 'email' => 'palette@example.test', 'password' => bcrypt(uniqid()),
        ]);
        foreach (['visual.style.view', 'visual.style.create'] as $permission) {
            $user->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'admin']));
        }
        Sanctum::actingAs($user);
        foreach (['color_palette', 'background_texture'] as $category) {
            $refs[$category] = VisualReference::query()->create([
                'title' => $category,
                'ingredient_category' => $category,
                'usage_scope' => VisualReferenceUsageScope::LibraryShared->value,
                'allow_image_gen_ref' => false,
                'revision' => 1,
                'status' => VisualReference::STATUS_READY,
            ]);
        }

        $url = '/api/v1/admin/visual-style/ingredients';
        $response = $this->getJson($url.'?ingredient_category=color_palette')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $refs['color_palette']->id)
            ->assertJsonPath('data.category_counts.all', 2);
        foreach (VisualIngredientCategory::values() as $category) {
            $response->assertJsonPath("data.category_counts.$category", isset($refs[$category]) ? 1 : 0);
        }

        $background = $refs['background_texture'];
        $this->patchJson("$url/$background->id", ['ingredient_category' => 'khong_hop_le'])->assertUnprocessable();
        $this->assertSame('background_texture', $background->refresh()->ingredient_category);
        $this->patchJson("$url/$background->id", ['ingredient_category' => 'color_palette'])->assertOk();
        $this->assertSame('color_palette', $background->refresh()->ingredient_category);
    }

    /** INPUT: Không có. OUTPUT: Tên board và mã ngăn mong đợi, kể cả từ khóa chồng lấn. */
    public static function boardNames(): array
    {
        return [
            ['Bảng màu Tết', 'color_palette'],
            ['Nền màu pastel', 'background_texture'],
            ['Hoa màu nước', 'background_texture'],
            ['Màu pastel', 'color_palette'],
            ['Watercolor', 'background_texture'],
            ['Typo đẹp', 'typography'],
            ['Khung viền tem', 'layout_frame'],
            ['Hoa lá cute', 'decoration_motif'],
            ['Texture giấy kraft', 'background_texture'],
            ['Color palette', 'color_palette'],
            ['Typo khung palette', 'typography'],
            ['Khung phối màu', 'layout_frame'],
            ['Swatches giấy', 'background_texture'],
            ['Color scheme background', 'color_palette'],
            ['Colour scheme texture', 'background_texture'],
            ['Phối màu nền', 'color_palette'],
            ['Tông màu giấy', 'background_texture'],
            ['Hòa sắc', 'color_palette'],
            ['Hoà sắc pattern', 'color_palette'],
            ['Colors', 'color_palette'],
            ['Colour', 'color_palette'],
            ['Colours', 'color_palette'],
            ['Colorful', 'decoration_motif'],
        ];
    }

    /** INPUT: Tên và ngăn dự kiến. OUTPUT: Xác nhận ngăn mặc định cho board mới. */
    #[DataProvider('boardNames')]
    public function test_board_category(string $name, string $expected): void
    {
        $sync = app(PinterestBoardSyncService::class);
        $guess = new ReflectionMethod($sync, 'guessCategoryFromBoardName');
        $this->assertSame($expected, $guess->invoke($sync, $name)->value);
    }

    /** INPUT: Cùng từ khóa cho hai ngăn. OUTPUT: Hai truy vấn chuyên biệt. */
    public function test_search_queries(): void
    {
        $builder = app(DesignIngredientQueryBuilder::class);
        $this->assertSame('mint color palette swatches color scheme flat', $builder->build('mint', 'color_palette')['query']);
        $this->assertSame('mint flat seamless background texture', $builder->build('mint', 'background_texture')['query']);
    }

    /** INPUT: Nhóm màu cũ và đặc trưng mới. OUTPUT: Không giữ trường cũ khi thay toàn nhóm. */
    public function test_palette_traits(): void
    {
        $traits = ['temperature' => 'warm'];
        $this->assertSame($traits, app(VisualIngredientDnaBridge::class)->applyTraits(
            'color_palette', 'color_mood', ['contrast' => 'low'], $traits,
        ));
    }
}
