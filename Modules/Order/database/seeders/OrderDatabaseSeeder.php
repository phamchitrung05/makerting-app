<?php

namespace Modules\Order\Database\Seeders;

use Illuminate\Database\Seeder;

class OrderDatabaseSeeder extends Seeder
{
    /**
     * CHỨC NĂNG: Seeder mặc định của module Order.
     * INPUT: không. OUTPUT: void.
     */
    public function run(): void
    {
        $this->call(OrderSampleSeeder::class);
    }
}
