<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khởi tạo các bảng module Tồn kho (`inventory_items`,
 * `inventory_movements`, `order_inventory_reservations`) và nạp tồn ban đầu từ `Product`.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_items', function (Blueprint $table): void {
            $table->id();
            $table->string('item_key', 80)->unique('inventory_items_key_unique');
            $table->unsignedBigInteger('product_id')->index('inventory_items_product_id_index');
            $table->unsignedBigInteger('product_variant_id')->nullable()->index('inventory_items_variant_id_index');
            $table->string('sku', 80)->nullable()->index('inventory_items_sku_index');
            $table->string('product_name', 191);
            $table->string('variant_name', 191)->nullable();
            $table->string('unit', 50)->default('cái');
            $table->unsignedInteger('on_hand_qty')->default(0);
            $table->unsignedInteger('reserved_qty')->default(0);
            $table->integer('available_qty')->default(0)->index('inventory_items_available_index');
            $table->unsignedInteger('low_stock_threshold')->default(10);
            $table->text('note')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_item_id')
                ->constrained('inventory_items')
                ->cascadeOnDelete();
            $table->string('type', 30)->index('inventory_movements_type_index');
            $table->integer('qty_delta');
            $table->integer('on_hand_after');
            $table->integer('reserved_after');
            $table->integer('available_after');
            $table->string('reference_type', 100)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['inventory_item_id', 'id'], 'inventory_movements_item_id_index');
            $table->index(['reference_type', 'reference_id'], 'inventory_movements_ref_index');
        });

        Schema::create('order_inventory_reservations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->index('order_inv_res_order_id_index');
            $table->foreignId('inventory_item_id')
                ->constrained('inventory_items')
                ->cascadeOnDelete();
            $table->unsignedInteger('reserved_qty')->default(0);
            $table->timestamps();

            $table->unique(['order_id', 'inventory_item_id'], 'order_inv_res_unique');
        });

        $this->backfillExistingCatalog();
    }

    public function down(): void
    {
        Schema::dropIfExists('order_inventory_reservations');
        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('inventory_items');
    }

    /**
     * Nạp các sản phẩm/biến thể đã có sẵn trong CSDL vào `inventory_items` khi cài đặt module.
     */
    private function backfillExistingCatalog(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        $now = now();
        $products = DB::table('products')->whereNull('deleted_at')->orderBy('id')->get();
        $variantsByProduct = Schema::hasTable('product_variants')
            ? DB::table('product_variants')->orderBy('sort_order')->orderBy('id')->get()->groupBy('product_id')
            : collect();

        foreach ($products as $product) {
            $variants = $variantsByProduct->get($product->id, collect());
            $hasProductSku = $product->sku !== null && trim((string) $product->sku) !== '';

            if (! $product->has_variants || $hasProductSku || $variants->isEmpty()) {
                $qty = max(0, (int) ($product->stock_qty ?? 0));
                $this->insertBackfillItem([
                    'item_key'           => "P:{$product->id}",
                    'product_id'         => (int) $product->id,
                    'product_variant_id' => null,
                    'sku'                => $product->sku,
                    'product_name'       => (string) $product->name,
                    'variant_name'       => null,
                    'unit'               => (string) ($product->unit ?: 'cái'),
                    'qty'                => $qty,
                    'now'                => $now,
                ]);
            }

            foreach ($variants as $variant) {
                $qty = max(0, (int) ($variant->stock_qty ?? 0));
                $this->insertBackfillItem([
                    'item_key'           => "V:{$variant->id}",
                    'product_id'         => (int) $product->id,
                    'product_variant_id' => (int) $variant->id,
                    'sku'                => $variant->sku,
                    'product_name'       => (string) $product->name,
                    'variant_name'       => (string) $variant->name,
                    'unit'               => (string) ($variant->unit ?: ($product->unit ?: 'cái')),
                    'qty'                => $qty,
                    'now'                => $now,
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function insertBackfillItem(array $row): void
    {
        $qty = (int) $row['qty'];
        $now = $row['now'];

        $itemId = DB::table('inventory_items')->insertGetId([
            'item_key'            => $row['item_key'],
            'product_id'          => $row['product_id'],
            'product_variant_id'  => $row['product_variant_id'],
            'sku'                 => $row['sku'],
            'product_name'        => $row['product_name'],
            'variant_name'        => $row['variant_name'],
            'unit'                => $row['unit'],
            'on_hand_qty'         => $qty,
            'reserved_qty'        => 0,
            'available_qty'       => $qty,
            'low_stock_threshold' => 10,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);

        if ($qty > 0) {
            DB::table('inventory_movements')->insert([
                'inventory_item_id' => $itemId,
                'type'              => 'opening_stock',
                'qty_delta'         => $qty,
                'on_hand_after'     => $qty,
                'reserved_after'    => 0,
                'available_after'   => $qty,
                'reference_type'    => 'product',
                'reference_id'      => $row['product_id'],
                'note'              => 'Khởi tạo tồn đầu kỳ từ danh mục sản phẩm hiện có',
                'created_at'        => $now,
            ]);
        }
    }
};
