<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối chọn lô ký gửi & bảng hàng hóa xuất kho (`ShippingItemsCard`).
  =====================================================================

  Hiển thị công cụ thêm từng lô hoặc toàn bộ lô `CustomerStock` còn tồn ở chế độ
  `consignment_dispatch`, hoặc bảng thêm/sửa sản phẩm thủ công cho `direct_order`.

  CÁC HÀM/EMIT TRONG FILE:
  - pick-stock / add-all-stocks / add-manual-item / update-item / remove-item.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `items`, `customerId`, `unusedStocks`, `pickStockId`, `isConsignment`, `isStockLocked`.
  - OUTPUT: Emit thao tác cập nhật dòng hàng về `ShippingForm`.
  =====================================================================
-->
<script setup>
import { formatShippingQty } from '../data/shippingStaticData'

defineOptions({ name: 'ShippingItemsCard' })

const props = defineProps({
  items: { type: Array, default: () => [] },
  customerId: { type: [Number, String], default: null },
  unusedStocks: { type: Array, default: () => [] },
  pickStockId: { type: [Number, String], default: null },
  loadingStocks: { type: Boolean, default: false },
  isConsignment: { type: Boolean, default: true },
  isStockLocked: { type: Boolean, default: false },
  totalQty: { type: Number, default: 0 },
  saving: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
})

const emit = defineEmits([
  'update:pickStockId',
  'pick-stock',
  'add-all-stocks',
  'add-manual-item',
  'update-item',
  'remove-item',
])
</script>

<template>
  <VCard class="mb-6">
    <VCardItem>
      <VCardTitle>
        {{ props.isConsignment ? 'Các lô ký gửi xuất trong đợt này' : 'Danh sách hàng hóa giao đợt này' }}
      </VCardTitle>
      <VCardSubtitle>
        Tổng cộng: <span class="font-weight-medium">{{ props.items.length }}</span> dòng •
        <span class="font-weight-medium">{{ formatShippingQty(props.totalQty) }}</span> đơn vị sản phẩm
      </VCardSubtitle>

      <template #append>
        <VBtn
          v-if="props.isConsignment && props.unusedStocks.length > 0 && !props.isStockLocked"
          size="small"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-playlist-add"
          @click="emit('add-all-stocks')"
        >
          Nạp tất cả lô còn tồn ({{ props.unusedStocks.length }})
        </VBtn>

        <VBtn
          v-else-if="!props.isConsignment && !props.isStockLocked"
          size="small"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-plus"
          @click="emit('add-manual-item')"
        >
          Thêm dòng hàng
        </VBtn>
      </template>
    </VCardItem>

    <VDivider />

    <VCardText>
      <!-- Bộ chọn thêm lô ký gửi còn tồn -->
      <VRow
        v-if="props.isConsignment && !props.isStockLocked"
        class="mb-4"
      >
        <VCol cols="12">
          <AppSelect
            :model-value="props.pickStockId"
            label="Thêm lô từ Kho ký gửi của khách"
            :placeholder="props.customerId ? (props.loadingStocks ? 'Đang tải danh sách lô...' : (props.unusedStocks.length ? 'Chọn lô hàng còn tồn để thêm vào phiếu xuất' : 'Khách chưa có hoặc đã chọn hết lô còn tồn')) : 'Vui lòng chọn Khách hàng trước'"
            :items="props.unusedStocks"
            :item-title="s => `${s.order_code ? `${s.order_code} • ` : ''}${s.product_name} (Còn: ${formatShippingQty(s.remaining_qty)} ${s.unit})`"
            item-value="id"
            :loading="props.loadingStocks"
            :disabled="props.saving || !props.customerId || !props.unusedStocks.length"
            clearable
            @update:model-value="id => { emit('update:pickStockId', id); emit('pick-stock', id) }"
          />
        </VCol>
      </VRow>

      <VAlert
        v-if="props.errors.items"
        type="error"
        variant="tonal"
        class="mb-4"
      >
        {{ Array.isArray(props.errors.items) ? props.errors.items[0] : props.errors.items }}
      </VAlert>

      <div
        v-if="!props.items.length"
        class="text-center py-8 text-medium-emphasis border rounded border-dashed"
      >
        {{ props.isConsignment ? 'Chưa chọn lô hàng ký gửi nào cho đợt xuất này.' : 'Chưa có sản phẩm nào. Hãy chọn đơn hàng hoặc bấm "Thêm dòng hàng".' }}
      </div>

      <VTable
        v-else
        class="text-no-wrap"
      >
        <thead>
          <tr>
            <th>Sản phẩm / Lô nguồn</th>
            <th
              v-if="props.isConsignment"
              class="text-end"
            >
              Tồn khả dụng
            </th>
            <th class="shipping-qty-col">
              Số lượng xuất
            </th>
            <th class="shipping-note-col">
              Ghi chú dòng
            </th>
            <th
              v-if="!props.isStockLocked"
              class="text-end"
            >
              Xóa
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="(row, idx) in props.items"
            :key="row.customer_stock_id ? `stk-${row.customer_stock_id}` : `row-${idx}`"
          >
            <td>
              <template v-if="props.isConsignment">
                <div class="font-weight-medium">
                  {{ row.product_name }}
                </div>
                <div class="text-caption text-medium-emphasis">
                  <span v-if="row.variant_name">{{ row.variant_name }}</span>
                  <span v-if="row.order_code">{{ row.variant_name ? ' • ' : '' }}Đơn {{ row.order_code }}</span>
                </div>
              </template>
              <template v-else>
                <div class="d-flex flex-column gap-2 py-2">
                  <AppTextField
                    :model-value="row.product_name"
                    placeholder="Tên sản phẩm *"
                    :disabled="props.saving || props.isStockLocked"
                    :error-messages="props.errors[`items.${idx}.product_name`]"
                    @update:model-value="val => emit('update-item', idx, { product_name: val })"
                  />
                  <div class="d-flex gap-2">
                    <AppTextField
                      :model-value="row.variant_name"
                      placeholder="Biến thể / Quy cách"
                      :disabled="props.saving || props.isStockLocked"
                      @update:model-value="val => emit('update-item', idx, { variant_name: val })"
                    />
                    <AppTextField
                      :model-value="row.unit"
                      placeholder="Đơn vị"
                      class="shipping-unit-field"
                      :disabled="props.saving || props.isStockLocked"
                      @update:model-value="val => emit('update-item', idx, { unit: val })"
                    />
                  </div>
                </div>
              </template>
            </td>

            <td
              v-if="props.isConsignment"
              class="text-end"
            >
              <span class="font-weight-medium text-success">
                {{ formatShippingQty(row.stock_remaining_qty ?? 0) }} {{ row.unit }}
              </span>
            </td>

            <td>
              <AppTextField
                :model-value="row.quantity"
                type="number"
                min="1"
                :max="props.isConsignment && !props.isStockLocked && row.stock_remaining_qty ? row.stock_remaining_qty : undefined"
                :suffix="row.unit || 'cái'"
                :disabled="props.saving || props.isStockLocked"
                :error-messages="props.errors[`items.${idx}.quantity`]"
                @update:model-value="val => emit('update-item', idx, { quantity: Number(val) || 0 })"
              />
            </td>

            <td>
              <AppTextField
                :model-value="row.note"
                placeholder="Ghi chú..."
                :disabled="props.saving || props.isStockLocked"
                @update:model-value="val => emit('update-item', idx, { note: val })"
              />
            </td>

            <td
              v-if="!props.isStockLocked"
              class="text-end"
            >
              <IconBtn
                size="small"
                color="error"
                :disabled="props.saving"
                @click="emit('remove-item', idx)"
              >
                <VIcon icon="tabler-trash" />
              </IconBtn>
            </td>
          </tr>
        </tbody>
      </VTable>
    </VCardText>
  </VCard>
</template>

<style lang="scss" scoped>
.shipping-qty-col {
  inline-size: 145px;
}

.shipping-note-col {
  inline-size: 180px;
}

.shipping-unit-field {
  max-inline-size: 96px;
}
</style>
