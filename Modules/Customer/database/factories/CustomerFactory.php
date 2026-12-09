<?php

namespace Modules\Customer\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Customer\Models\Customer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Factory sinh dữ liệu mẫu `Customer` cho test & seeder.
 * =====================================================================
 *
 * Sinh đầy đủ 7 cột dữ liệu đầu vào (`name`, `phone`, `address`, `note`,
 * `is_active`, `last_order`, `created_at`) khớp với bảng `customers` 8 cột.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - definition(): dữ liệu mặc định khách hàng đang hoạt động.
 * - inactive(): state khách hàng ngưng hoạt động (`is_active = false`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Factory state overrides.
 * - OUTPUT: Instance `Customer` hợp lệ.
 * =====================================================================
 */
class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    /**
     * =====================================================================
     * CHỨC NĂNG: Định nghĩa thuộc tính mặc định cho bản ghi `Customer`.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     * =====================================================================
     */
    public function definition(): array
    {
        return [
            'name'       => fake()->name(),
            'phone'      => '09' . fake()->numerify('########'),
            'address'    => fake()->optional(0.8)->address(),
            'note'       => fake()->optional(0.5)->sentence(),
            'is_active'  => true,
            'last_order' => fake()->optional(0.4)->dateTimeBetween('-60 days', 'now'),
            'created_at' => now(),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: State khách hàng đang tạm ngưng (`is_active = false`).
     * =====================================================================
     *
     * INPUT: không. OUTPUT: static. SIDE EFFECT: không.
     * =====================================================================
     */
    public function inactive(): static
    {
        return $this->state(fn () => [
            'is_active' => false,
        ]);
    }
}
