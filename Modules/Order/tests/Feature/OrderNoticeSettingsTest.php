<?php

namespace Modules\Order\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Models\User;
use Modules\Order\Enums\OrderNoticeMode;
use Modules\Order\Enums\OrderNoticeType;
use Modules\Order\Services\CustomerNotice\OrderNoticeConfig;
use Modules\Order\Settings\OrderNoticeSettings;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử nhóm cài đặt tin báo đơn hàng (`order_notices`)
 * qua API Settings và nơi đọc cài đặt `OrderNoticeConfig`.
 * =====================================================================
 */
class OrderNoticeSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/settings/order_notices';

    /** CHỨC NĂNG: Tạo quyền xem/sửa nhóm cài đặt trước mỗi test. INPUT: không. OUTPUT: void. */
    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['settings.order_notices.view', 'settings.order_notices.manage'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'admin']);
        }
    }

    /**
     * CHỨC NĂNG: Đăng nhập một tài khoản có các quyền chỉ định.
     *
     * @param  list<string>  $permissions
     */
    private function actingWith(array $permissions): void
    {
        $user = User::query()->create([
            'name'      => 'Nhân viên cài đặt',
            'email'     => 'notice-settings-' . uniqid() . '@example.test',
            'password'  => Hash::make('password123'),
            'is_active' => true,
        ]);
        $user->givePermissionTo($permissions);
        $this->actingAs($user, 'sanctum');
    }

    /** CHỨC NĂNG: Mặc định không loại tin nào tự gửi, và lưu qua API có hiệu lực ngay ở nơi đọc. */
    public function test_defaults_never_auto_send_and_saved_values_take_effect(): void
    {
        $config = app(OrderNoticeConfig::class);
        $this->assertSame(OrderNoticeMode::Manual, $config->mode(OrderNoticeType::Completed));
        $this->assertSame(OrderNoticeMode::Manual, $config->mode(OrderNoticeType::Delivered));

        $this->actingWith(['settings.order_notices.view', 'settings.order_notices.manage']);
        $version = $this->getJson(self::URL)->assertOk()->json('data.version');

        $this->putJson(self::URL, [
            'expected_version' => $version,
            'values'           => [
                'completed_mode'          => 'auto',
                'delay_minutes'           => 3,
                'template_delivered_paid' => 'Đã giao, cảm ơn mình.',
            ],
        ])->assertOk();

        app()->forgetScopedInstances();
        $this->assertSame(OrderNoticeMode::Auto, $config->mode(OrderNoticeType::Completed));
        $this->assertSame(OrderNoticeMode::Manual, $config->mode(OrderNoticeType::Delivered));
        $this->assertSame(3, $config->delayMinutes());
        $this->assertSame('Đã giao, cảm ơn mình.', $config->template('delivered_paid'));

        config(['order.customer_notices.enabled' => false]);
        $this->assertSame(OrderNoticeMode::Off, $config->mode(OrderNoticeType::Completed));
    }

    /** CHỨC NĂNG: Chặn giá trị sai, nhất là mẫu nhắc tiền thiếu chỗ điền số tiền. */
    public function test_rejects_invalid_values_and_missing_money_placeholder(): void
    {
        $this->actingWith(['settings.order_notices.view', 'settings.order_notices.manage']);
        $version = $this->getJson(self::URL)->json('data.version');

        foreach ([
            'template_delivered_unpaid'               => 'Mình thanh toán giúp em nha.',
            'template_delivered_unpaid_without_image' => 'Mình thanh toán giúp em nha.',
            'template_completed_pickup'               => '',
            'completed_mode'                          => 'luon_luon',
            'quiet_hours_start'                       => '25:00',
            'delay_minutes'                           => -1,
            'debt_alert_days'                         => 0,
        ] as $field => $value) {
            $this->putJson(self::URL, ['expected_version' => $version, 'values' => [$field => $value]])
                ->assertStatus(422)
                ->assertJsonValidationErrors(["values.{$field}"]);
        }
    }

    /** CHỨC NĂNG: Chỉ có quyền xem thì không sửa được; không có quyền thì không xem được. */
    public function test_requires_permissions(): void
    {
        $this->actingWith(['settings.order_notices.view']);
        $version = $this->getJson(self::URL)->assertOk()->json('data.version');
        $this->putJson(self::URL, ['expected_version' => $version, 'values' => ['completed_mode' => 'auto']])
            ->assertForbidden();

        $this->actingWith([]);
        $this->getJson(self::URL)->assertForbidden();
    }

    /** CHỨC NĂNG: Bảng settings chưa có dữ liệu thì dùng mặc định, không làm hỏng việc hoàn thành đơn. */
    public function test_falls_back_to_defaults_when_settings_are_missing(): void
    {
        DB::table('settings')->where('group', OrderNoticeSettings::group())->delete();
        app()->forgetScopedInstances();

        $config = app(OrderNoticeConfig::class);
        $this->assertSame(OrderNoticeMode::Manual, $config->mode(OrderNoticeType::Delivered));
        $this->assertSame(10, $config->delayMinutes());
        $this->assertSame(5, $config->debtAlertDays());
        $this->assertStringContainsString('{con_lai}', $config->template('delivered_unpaid'));
    }

    /** CHỨC NĂNG: Khung nghỉ 23:00–10:00 tính theo giờ Việt Nam dù hệ thống chạy UTC. */
    public function test_quiet_hours_use_vietnam_time(): void
    {
        $config = app(OrderNoticeConfig::class);
        $resolve = static fn (string $local): string => $config
            ->nextAllowedSendAt(Carbon::parse($local, 'Asia/Ho_Chi_Minh')->utc())
            ->copy()->setTimezone('Asia/Ho_Chi_Minh')->format('d/m H:i');

        $this->assertSame('05/01 22:59', $resolve('2027-01-05 22:59'));
        $this->assertSame('06/01 10:00', $resolve('2027-01-05 23:00'));
        $this->assertSame('06/01 10:00', $resolve('2027-01-06 09:59'));
        $this->assertSame('06/01 10:00', $resolve('2027-01-06 10:00'));
    }
}
