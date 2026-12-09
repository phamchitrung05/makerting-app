<?php

namespace Modules\Customer\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Customer\Enums\CustomerSource;
use Modules\Customer\Enums\CustomerStatus;
use Modules\Customer\Enums\CustomerType;
use Modules\Customer\Models\Customer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Factory sinh dữ liệu mẫu cho model `Customer`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - definition(): sinh thông tin khách hàng hợp lệ phục vụ test và seeder.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Faker generator mặc định của Laravel Factory.
 * - OUTPUT: Mảng thuộc tính tạo bản ghi `Customer`.
 * =====================================================================
 */
class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    /**
     * =====================================================================
     * CHỨC NĂNG: Định nghĩa tập thuộc tính mặc định cho `Customer` giả lập.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     * =====================================================================
     */
    public function definition(): array
    {
        $type = $this->faker->randomElement(CustomerType::values());
        $isBusiness = $type === CustomerType::Business->value;

        return [
            'code'              => 'KH-' . strtoupper($this->faker->unique()->bothify('######')),
            'customer_type'     => $type,
            'name'              => $this->faker->name(),
            'company_name'      => $isBusiness ? $this->faker->company() : null,
            'tax_code'          => $isBusiness ? $this->faker->numerify('010#######') : null,
            'phone'             => $this->faker->numerify('09########'),
            'email'             => $this->faker->unique()->safeEmail(),
            'address'           => $this->faker->streetAddress(),
            'city'              => $this->faker->city(),
            'source'            => $this->faker->randomElement(CustomerSource::values()),
            'status'            => $this->faker->randomElement(CustomerStatus::values()),
            'gender'            => $this->faker->randomElement(['male', 'female', 'other']),
            'notes'             => $this->faker->optional()->sentence(),
            'last_contacted_at' => $this->faker->optional()->dateTimeBetween('-30 days', 'now'),
        ];
    }
}
