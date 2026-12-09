<?php

namespace Modules\Customer\Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Seeder gốc của module Customer.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - run(): điểm vào chạy seeder cho module Customer.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : không.
 * - OUTPUT: void.
 * =====================================================================
 */
class CustomerDatabaseSeeder extends Seeder
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Thực thi seeder mặc định của module Customer.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: void. SIDE EFFECT: không ghi dữ liệu mẫu tự động.
     * =====================================================================
     */
    public function run(): void
    {
        // Giữ trống có chủ đích — dữ liệu khách hàng tạo qua UI/API hoặc test factory.
    }
}
