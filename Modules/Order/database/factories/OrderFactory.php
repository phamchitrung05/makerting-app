<?php

namespace Modules\Order\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Customer\Models\Customer;
use Modules\Order\Enums\OrderPaymentMethod;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderSource;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Models\Order;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        $subtotal = (float) ($this->faker->numberBetween(2, 50) * 100000);
        $shipping = 30000.0;

        return [
            'order_code'       => 'ODR-' . now()->format('dmy') . '-' . str_pad((string) $this->faker->unique()->numberBetween(1, 999), 3, '0', STR_PAD_LEFT),
            'customer_id'      => Customer::factory(),
            'status'           => OrderStatus::Pending->value,
            'payment_status'   => OrderPaymentStatus::Unpaid->value,
            'payment_method'   => OrderPaymentMethod::BankTransfer->value,
            'source'           => OrderSource::Admin->value,
            'order_type'       => OrderType::OneTime->value,
            'subtotal'         => $subtotal,
            'discount_amount'  => 0,
            'shipping_fee'     => $shipping,
            'total_amount'     => $subtotal + $shipping,
            'paid_amount'      => 0,
            'note'             => $this->faker->optional()->sentence(),
        ];
    }
}
