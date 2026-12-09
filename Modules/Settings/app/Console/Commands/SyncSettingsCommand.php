<?php

namespace Modules\Settings\Console\Commands;

use Illuminate\Console\Command;
use InvalidArgumentException;
use Modules\Settings\Services\ModularSettingsService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lệnh Artisan `settings:sync` đồng bộ tự động mọi key
 * còn thiếu của các nhóm Settings đã đăng ký trong `SettingsRegistry`
 * xuống bảng `settings`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(ModularSettingsService $service): gọi `syncMissingProperties`
 *   cho toàn bộ group hoặc 1 group chỉ định và in bảng tóm tắt kết quả.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : tham số tùy chọn `{group?}` (tên nhóm, vd: `site`, `omni_inbox`, `ai`).
 * - OUTPUT: mã thoát `SUCCESS` (0) hoặc `FAILURE` (1) kèm thông tin các key vừa thêm.
 * =====================================================================
 */
class SyncSettingsCommand extends Command
{
    protected $signature = 'settings:sync {group? : Nhóm cài đặt cần đồng bộ (bỏ trống = đồng bộ toàn bộ module đã đăng ký)}';

    protected $description = 'Đồng bộ các key cài đặt còn thiếu từ defaults() của mọi module đã đăng ký vào bảng settings';

    /**
     * CHỨC NĂNG: Thực thi đồng bộ key còn thiếu cho 1 hoặc toàn bộ group settings.
     * INPUT: ModularSettingsService $service. OUTPUT: int exit code.
     */
    public function handle(ModularSettingsService $service): int
    {
        $group = $this->argument('group');
        $group = is_string($group) && trim($group) !== '' ? trim($group) : null;

        try {
            $synced = $service->syncMissingProperties($group);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $totalAdded = 0;
        foreach ($synced as $groupName => $addedKeys) {
            $count = count($addedKeys);
            $totalAdded += $count;

            if ($count > 0) {
                $this->info(sprintf('[%s] Đã bổ sung %d key: %s', $groupName, $count, implode(', ', $addedKeys)));
            } else {
                $this->line(sprintf('[%s] Đã đầy đủ key.', $groupName));
            }
        }

        $this->newLine();
        $this->info("Hoàn tất đồng bộ Settings (tổng cộng {$totalAdded} key mới được thêm).");

        return self::SUCCESS;
    }
}
