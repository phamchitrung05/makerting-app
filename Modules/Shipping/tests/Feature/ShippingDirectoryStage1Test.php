<?php

namespace Modules\Shipping\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Contracts\ShippingDirectoryContract;
use Modules\Shipping\Enums\ShippingMethod;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Models\ShippingDriver;
use Modules\Shipping\Models\ShippingMethodConfig;
use Modules\Shipping\Services\ShippingDirectoryService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test Giai đoạn 1 danh mục Phương thức & Tài xế (`Shipping`).
 * =====================================================================
 *
 * Kiểm chứng schema `shipping_methods`, `shipping_drivers`, các cột mở rộng
 * trên `orders` / `shipments`, dữ liệu seed mặc định 4 phương thức nền và
 * binding + các hàm tra cứu/snapshot của `ShippingDirectoryContract`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Cơ sở dữ liệu test (`RefreshDatabase`) và `ShippingDirectoryContract`.
 * - OUTPUT: Toàn bộ assertion schema, model relations và contract pass.
 * =====================================================================
 */
class ShippingDirectoryStage1Test extends TestCase
{
    use RefreshDatabase;

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra bảng mới, cột mở rộng trên `orders`/`shipments` và dữ liệu seed nền.
     * =====================================================================
     */
    public function test_shipping_directory_tables_columns_and_seed_data_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('shipping_methods', [
            'id',
            'code',
            'name',
            'group_type',
            'default_fee',
            'requires_driver',
            'note',
            'is_active',
            'sort_order',
            'created_by',
            'updated_by',
            'created_at',
            'updated_at',
            'deleted_at',
        ]));

        $this->assertTrue(Schema::hasColumns('shipping_drivers', [
            'id',
            'shipping_method_id',
            'name',
            'phone',
            'vehicle_plate',
            'vehicle_type',
            'note',
            'is_active',
            'created_by',
            'updated_by',
            'created_at',
            'updated_at',
            'deleted_at',
        ]));

        $snapshotColumns = [
            'shipping_method_id',
            'shipping_driver_id',
            'driver_name',
            'driver_phone',
            'driver_vehicle_plate',
        ];

        $this->assertTrue(Schema::hasColumns('orders', $snapshotColumns));
        $this->assertTrue(Schema::hasColumns('shipments', $snapshotColumns));

        $codes = ShippingMethodConfig::query()->orderBy('sort_order')->pluck('code')->all();
        $this->assertSame(
            array_map(static fn (ShippingMethod $case): string => $case->value, ShippingMethod::cases()),
            $codes,
        );

        $pickup = ShippingMethodConfig::query()->where('code', ShippingMethod::Pickup->value)->firstOrFail();
        $freight = ShippingMethodConfig::query()->where('code', ShippingMethod::Freight->value)->firstOrFail();

        $this->assertFalse($pickup->requires_driver);
        $this->assertTrue($freight->requires_driver);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra binding `ShippingDirectoryContract` và các hàm options/snapshot.
     * =====================================================================
     */
    public function test_shipping_directory_contract_resolves_options_and_snapshots(): void
    {
        $contract = app(ShippingDirectoryContract::class);
        $this->assertInstanceOf(ShippingDirectoryService::class, $contract);

        $freight = ShippingMethodConfig::query()->where('code', ShippingMethod::Freight->value)->firstOrFail();
        $customMethod = ShippingMethodConfig::query()->create([
            'code'            => 'chanh_xe_to_chau',
            'name'            => 'Chành xe Tô Châu',
            'group_type'      => ShippingMethod::Freight->value,
            'default_fee'     => 45000,
            'requires_driver' => true,
            'is_active'       => true,
            'sort_order'      => 10,
        ]);

        $inactiveMethod = ShippingMethodConfig::query()->create([
            'code'            => 'old_method',
            'name'            => 'Phương thức tạm ngừng',
            'group_type'      => ShippingMethod::LocalCourier->value,
            'default_fee'     => 0,
            'requires_driver' => false,
            'is_active'       => false,
            'sort_order'      => 99,
        ]);

        $activeMethods = $contract->methodOptions(true);
        $allMethods = $contract->methodOptions(false);

        $this->assertCount(5, $activeMethods);
        $this->assertCount(6, $allMethods);
        $this->assertContains('chanh_xe_to_chau', array_column($activeMethods, 'code'));
        $this->assertNotContains($inactiveMethod->code, array_column($activeMethods, 'code'));

        $driverActive = ShippingDriver::query()->create([
            'shipping_method_id' => $customMethod->id,
            'name'               => 'Nguyễn Văn Tài',
            'phone'              => '0909111222',
            'vehicle_plate'      => '77C-123.45',
            'vehicle_type'       => 'Xe tải 1.5T',
            'is_active'          => true,
        ]);

        $driverOtherMethod = ShippingDriver::query()->create([
            'shipping_method_id' => $freight->id,
            'name'               => 'Trần Văn B',
            'phone'              => '0909333444',
            'vehicle_plate'      => '51D-999.99',
            'vehicle_type'       => 'Xe tải 3.5T',
            'is_active'          => true,
        ]);

        ShippingDriver::query()->create([
            'shipping_method_id' => $customMethod->id,
            'name'               => 'Tài xế nghỉ việc',
            'phone'              => '0909555666',
            'is_active'          => false,
        ]);

        $filteredDrivers = $contract->driverOptions(true, $customMethod->id);
        $this->assertCount(1, $filteredDrivers);
        $this->assertSame($driverActive->id, $filteredDrivers[0]['id']);

        $allActiveDrivers = $contract->driverOptions(true);
        $this->assertCount(2, $allActiveDrivers);
        $this->assertContains($driverOtherMethod->id, array_column($allActiveDrivers, 'id'));

        $methodSnapshot = $contract->resolveMethodSnapshot($customMethod->id, null);
        $this->assertSame([
            'shipping_method_id' => $customMethod->id,
            'shipping_method'    => 'chanh_xe_to_chau',
            'name'               => 'Chành xe Tô Châu',
            'group_type'         => ShippingMethod::Freight->value,
            'default_fee'        => 45000.0,
            'requires_driver'    => true,
        ], $methodSnapshot);

        $methodSnapshotByCode = $contract->resolveMethodSnapshot(null, 'freight');
        $this->assertSame($freight->id, $methodSnapshotByCode['shipping_method_id']);
        $this->assertSame('freight', $methodSnapshotByCode['shipping_method']);

        $driverSnapshot = $contract->resolveDriverSnapshot($driverActive->id);
        $this->assertSame([
            'shipping_driver_id'   => $driverActive->id,
            'driver_name'          => 'Nguyễn Văn Tài',
            'driver_phone'         => '0909111222',
            'driver_vehicle_plate' => '77C-123.45',
        ], $driverSnapshot);

        $this->assertNull($contract->resolveDriverSnapshot(null));
        $this->assertNull($contract->resolveDriverSnapshot(999999));

        $shipment = Shipment::query()->create([
            'shipment_code'        => 'SHIP-STAGE1-001',
            'shipment_type'        => 'direct_order',
            'shipping_method'      => $customMethod->code,
            'shipping_method_id'   => $customMethod->id,
            'shipping_driver_id'   => $driverActive->id,
            'driver_name'          => $driverActive->name,
            'driver_phone'         => $driverActive->phone,
            'driver_vehicle_plate' => $driverActive->vehicle_plate,
            'status'               => 'pending',
        ]);

        $this->assertSame($customMethod->id, $shipment->shippingMethodConfig?->id);
        $this->assertSame($driverActive->id, $shipment->driver?->id);
        $this->assertSame($customMethod->id, $driverActive->shippingMethod?->id);
    }
}
