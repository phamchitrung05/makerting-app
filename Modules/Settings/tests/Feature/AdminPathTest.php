<?php

namespace Modules\Settings\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Modules\Identity\Models\User;
use Modules\Settings\Services\AdminPathResolver;
use Modules\Settings\Services\ModularSettingsService;
use Modules\Settings\Settings\GeneralSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm chứng việc đổi đường dẫn quản trị trong Cài đặt.
 * =====================================================================
 * Gồm: đường dẫn mới mở được, `/admin` cũ trả 404, giữ nguyên query, API và trang
 * public không đổi, chặn tên sai hoặc trùng, link nội bộ đổi theo, lệnh khôi phục.
 * =====================================================================
 */
class AdminPathTest extends TestCase
{
    use RefreshDatabase;

    /** CHỨC NĂNG: Lưu đường dẫn mới như khi bấm Lưu. INPUT: string. SIDE EFFECT: ghi settings. */
    private function usePath(string $path): void
    {
        $result = app(ModularSettingsService::class)->update('site', ['admin_path' => $path], app(GeneralSettings::class)->version);
        $this->assertIsArray($result);
    }

    /** CHỨC NĂNG: Tạo header đăng nhập có quyền sửa cài đặt chung. OUTPUT: array header. */
    private function auth(): array
    {
        foreach (['settings.site.view', 'settings.site.manage'] as $permission) {
            Permission::findOrCreate($permission, 'admin');
        }
        $user = User::create(['name' => 'Admin', 'email' => 'path@test.local', 'password' => Hash::make('secret123')]);
        $user->givePermissionTo(['settings.site.view', 'settings.site.manage']);

        return ['Authorization' => 'Bearer '.$user->createToken('admin')->plainTextToken];
    }

    /** CHỨC NĂNG: Chưa đổi gì thì `/admin` chạy như cũ. */
    public function test_default_path_keeps_admin_working(): void
    {
        $this->get('/admin/login')->assertOk()->assertViewIs('application')->assertSee('window.__ADMIN_PATH__ = "admin"', false);
        $this->get('/quan-ly')->assertNotFound();
    }

    /** CHỨC NĂNG: Đổi xong thì địa chỉ mới mở được ngay, mọi dạng của `/admin` cũ trả 404. */
    public function test_new_path_serves_admin_and_hides_old_one(): void
    {
        $this->usePath('quan-ly');

        foreach (['/quan-ly', '/quan-ly/', '/quan-ly/login', '/quan-ly/order/list?page=2'] as $url) {
            $this->get($url)->assertOk()->assertViewIs('application')->assertSee('window.__ADMIN_PATH__ = "quan-ly"', false);
        }
        foreach (['/admin', '/admin/login', '/%61dmin', '/quan-ly-khac', '/quan'] as $url) {
            $this->get($url)->assertNotFound()->assertDontSee('quan-ly');
        }
    }

    /** CHỨC NĂNG: Đổi địa chỉ vẫn giữ nguyên query, kể cả ký tự đã mã hóa. */
    public function test_rewrite_keeps_query_string(): void
    {
        Route::getRoutes()->getByName('admin.spa')->setAction(['uses' => static fn () => response()->json([
            'path' => request()->path(), 'q' => request()->query('q'),
        ])] + Route::getRoutes()->getByName('admin.spa')->getAction());
        $this->usePath('quan-ly');

        $this->get('/quan-ly/order/list?q=a%26b')->assertExactJson(['path' => 'admin/order/list', 'q' => 'a&b']);
    }

    /** CHỨC NĂNG: API giữ `/api/v1/admin`, trang public không đổi và không để lộ đường dẫn mới. */
    public function test_api_and_public_pages_are_untouched(): void
    {
        $headers = $this->auth();
        $this->usePath('quan-ly');

        $this->getJson('/api/v1/admin/settings/site', $headers)->assertOk()->assertJsonPath('data.values.admin_path', 'quan-ly');
        $this->get('/')->assertOk()->assertDontSee('quan-ly');
        $this->get('/privacy-policy')->assertOk()->assertDontSee('quan-ly');

        $service = app(ModularSettingsService::class);
        $this->assertArrayNotHasKey('admin_path', $service->getPublicSiteInfo());
        $this->assertArrayNotHasKey('admin_path', $service->getAiReadableSettings('site'));
    }

    /** CHỨC NĂNG: API từ chối tên viết sai hoặc trùng trang khác, giữ nguyên giá trị cũ. */
    #[DataProvider('invalidPaths')]
    public function test_invalid_or_reserved_path_is_rejected(mixed $path): void
    {
        $this->putJson('/api/v1/admin/settings/site', ['expected_version' => 1, 'values' => ['admin_path' => $path]], $this->auth())
            ->assertStatus(422)
            ->assertJsonPath('errors', static fn (array $errors): bool => isset($errors['values.admin_path']));

        $this->assertSame('admin', app(AdminPathResolver::class)->current());
    }

    /** @return array<string, array{0: mixed}> */
    public static function invalidPaths(): array
    {
        return [
            'rỗng' => [''], 'không phải chuỗi' => [['a']], 'quá ngắn' => ['ab'], 'quá dài' => [str_repeat('a', 41)],
            'có dấu' => ['quản-lý'], 'chữ hoa' => ['QuanLy'], 'có gạch chéo' => ['quan/ly'], 'có dấu chấm' => ['..'],
            'gạch ở cuối' => ['quan-ly-'], 'xuống dòng' => ["quan-ly\nx"],
            'API' => ['api'], 'thư mục build' => ['build'], 'route public' => ['privacy-policy'], 'trang sẽ dựng' => ['san-pham'],
        ];
    }

    /** CHỨC NĂNG: Lưu qua API rồi mở ngay địa chỉ mới, sau đó đổi về `admin` được. */
    public function test_path_can_be_changed_through_api_and_back(): void
    {
        $headers = $this->auth();
        $this->putJson('/api/v1/admin/settings/site', ['expected_version' => 1, 'values' => ['admin_path' => 'xuong-in-2027']], $headers)->assertOk();
        $this->get('/xuong-in-2027')->assertOk()->assertViewIs('application');

        $this->putJson('/api/v1/admin/settings/site', ['expected_version' => 2, 'values' => ['admin_path' => 'admin']], $headers)->assertOk();
        $this->get('/admin')->assertOk();
        $this->get('/xuong-in-2027')->assertNotFound();
    }

    /** CHỨC NĂNG: Chỉ đổi link thuộc khu quản trị, giữ tham số phía sau. */
    public function test_external_converts_only_admin_links(): void
    {
        $this->usePath('quan-ly');
        $paths = app(AdminPathResolver::class);

        $this->assertSame('/quan-ly', $paths->external('/admin'));
        $this->assertSame('/quan-ly/omni-inbox/channels?x=/admin/y', $paths->external('/admin/omni-inbox/channels?x=/admin/y'));
        $this->assertSame('/quan-ly?tab=1', $paths->external('/admin?tab=1'));
        $this->assertSame('/administrator', $paths->external('/administrator'));
        $this->assertSame('/api/v1/admin/x', $paths->external('/api/v1/admin/x'));
    }

    /** CHỨC NĂNG: Không đọc được cài đặt hoặc giá trị trong CSDL hỏng thì vẫn vào được `/admin`. */
    public function test_falls_back_to_admin_when_setting_is_unusable(): void
    {
        $settings = app(GeneralSettings::class);
        $settings->admin_path = 'Hỏng/..';
        $settings->save();
        $this->get('/admin')->assertOk();

        $this->app->bind(GeneralSettings::class, static fn () => throw new RuntimeException('chưa migrate'));
        $this->get('/admin')->assertOk();
    }

    /** CHỨC NĂNG: Lệnh máy chủ xem được đường dẫn và đưa về mặc định khi bị quên. */
    public function test_command_shows_and_resets_path(): void
    {
        $this->usePath('quan-ly');

        $this->artisan('settings:admin-path')->expectsOutputToContain('/quan-ly')->assertSuccessful();
        $this->get('/quan-ly')->assertOk();
        $this->artisan('settings:admin-path', ['--reset' => true])->expectsOutputToContain('/admin')->assertSuccessful();
        $this->get('/admin')->assertOk();
        $this->get('/quan-ly')->assertNotFound();
    }
}
