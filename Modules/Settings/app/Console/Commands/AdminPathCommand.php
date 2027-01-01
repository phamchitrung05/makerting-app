<?php

namespace Modules\Settings\Console\Commands;

use Illuminate\Console\Command;
use Modules\Settings\Services\AdminPathResolver;
use Modules\Settings\Services\ModularSettingsService;
use Modules\Settings\Settings\GeneralSettings;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lệnh `settings:admin-path` xem hoặc khôi phục đường dẫn quản trị.
 * =====================================================================
 * Dùng khi quên đường dẫn và không mở được trang Cài đặt.
 *
 * CÁC HÀM/METHOD TRONG FILE: handle().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): cờ `--reset` → in địa chỉ đang dùng, mã thoát 0 hoặc 1.
 * =====================================================================
 */
class AdminPathCommand extends Command
{
    protected $signature = 'settings:admin-path {--reset : Đưa đường dẫn quản trị về /admin}';

    protected $description = 'Xem đường dẫn trang quản trị, hoặc đưa về /admin khi bị quên';

    /**
     * CHỨC NĂNG: In địa chỉ quản trị, đưa về mặc định trước khi in nếu có `--reset`.
     * INPUT : hai service cài đặt. OUTPUT: int mã thoát.
     * SIDE EFFECT: có `--reset` thì ghi `site.admin_path` và tăng version nhóm `site`.
     */
    public function handle(AdminPathResolver $paths, ModularSettingsService $settings): int
    {
        if ($this->option('reset')) {
            $settings->syncMissingProperties('site');
            $result = $settings->update('site', ['admin_path' => AdminPathResolver::INTERNAL], app(GeneralSettings::class)->version);
            if (! is_array($result)) {
                $this->error('Cài đặt vừa được người khác sửa. Hãy chạy lại lệnh.');

                return self::FAILURE;
            }
            $this->info('Đã đưa đường dẫn quản trị về mặc định.');
        }

        $this->line('Trang quản trị: '.url('/'.$paths->current()));

        return self::SUCCESS;
    }
}
