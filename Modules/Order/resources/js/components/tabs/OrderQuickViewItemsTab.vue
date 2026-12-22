<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab danh sách Sản phẩm trong hộp thoại Xem nhanh đơn hàng (`OrderQuickViewItemsTab`).
  =====================================================================

  Hiển thị bảng chi tiết các dòng sản phẩm đã snapshot trong đơn hàng theo
  6 cột chuẩn: Sản phẩm, SKU, SL, Đơn giá, Dịch vụ và Thành tiền.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `items` (Array).
  - OUTPUT: Render bảng dòng sản phẩm đơn hàng.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { formatCompactMoney } from '../../utils/orderQuickViewHelpers'

const props = defineProps({
  items: { type: Array, default: () => [] },
})

defineOptions({ name: 'OrderQuickViewItemsTab' })

const rows = computed(() =>
  props.items.map((item, idx) => {
    const qty = Number(item.quantity || 0)
    const serviceUnitPrice = Number(item.service_unit_price || 0)
    const serviceTotal = Number(item.service_total ?? (serviceUnitPrice * qty))
    const hasService = Boolean(item.service_name) || serviceUnitPrice > 0 || serviceTotal > 0

    return {
      key: item.id || idx,
      productName: item.product_name,
      variantName: item.variant_name || '',
      specificationsNote: item.specifications_note || '',
      note: item.note || '',
      sku: item.sku || '-',
      quantityLabel: `${qty} ${item.unit || 'cái'}`,
      unitPriceLabel: formatCompactMoney(item.unit_price),
      hasService,
      serviceName: item.service_name || 'Dịch vụ kèm theo',
      serviceMeta: `${formatCompactMoney(serviceUnitPrice)} × ${qty}`,
      serviceTotalLabel: formatCompactMoney(serviceTotal),
      lineTotalLabel: formatCompactMoney(item.line_total),
      attachments: Array.isArray(item.attachments) ? item.attachments : [],
    }
  }),
)
</script>

<template>
  <div class="order-qv-box rounded-lg overflow-hidden">
    <VTable density="comfortable">
      <thead>
        <tr>
          <th class="order-qv-items-col-product">
            Sản phẩm
          </th>
          <th class="text-no-wrap">
            SKU
          </th>
          <th class="text-end text-no-wrap">
            SL
          </th>
          <th class="text-end text-no-wrap">
            Đơn giá
          </th>
          <th class="order-qv-items-col-service text-no-wrap">
            Dịch vụ
          </th>
          <th class="text-end text-no-wrap">
            Thành tiền
          </th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="row in rows"
          :key="row.key"
        >
          <td class="order-qv-items-col-product">
            <div class="font-weight-medium text-high-emphasis">
              {{ row.productName }}
            </div>
            <div
              v-if="row.variantName"
              class="text-caption text-medium-emphasis"
            >
              Biến thể: {{ row.variantName }}
            </div>
            <div
              v-if="row.specificationsNote"
              class="text-caption text-primary"
            >
              Quy cách: {{ row.specificationsNote }}
            </div>
            <div
              v-if="row.note"
              class="text-caption text-info"
            >
              Ghi chú: {{ row.note }}
            </div>
            <div
              v-if="row.attachments.length"
              class="d-flex flex-wrap gap-1 mt-1"
            >
              <VChip
                v-for="file in row.attachments"
                :key="file.id"
                :href="file.url"
                target="_blank"
                rel="noopener noreferrer"
                size="x-small"
                color="primary"
                variant="tonal"
                prepend-icon="tabler-paperclip"
                label
              >
                {{ file.title || `Tệp #${file.id}` }}
              </VChip>
            </div>
          </td>
          <td class="text-body-2 text-high-emphasis text-no-wrap">
            {{ row.sku }}
          </td>
          <td class="text-end text-no-wrap">
            {{ row.quantityLabel }}
          </td>
          <td class="text-end text-no-wrap">
            {{ row.unitPriceLabel }}
          </td>
          <td class="order-qv-items-col-service">
            <template v-if="row.hasService">
              <div class="text-body-2 font-weight-medium text-info">
                {{ row.serviceName }}
              </div>
              <div class="text-caption text-medium-emphasis text-no-wrap">
                {{ row.serviceMeta }} = {{ row.serviceTotalLabel }}
              </div>
            </template>
            <span
              v-else
              class="text-medium-emphasis"
            >
              -
            </span>
          </td>
          <td class="text-end font-weight-semibold text-no-wrap">
            {{ row.lineTotalLabel }}
          </td>
        </tr>
        <tr v-if="!rows.length">
          <td
            colspan="6"
            class="text-center py-6 text-medium-emphasis"
          >
            Chưa có sản phẩm trong đơn hàng.
          </td>
        </tr>
      </tbody>
    </VTable>
  </div>
</template>

<style scoped lang="scss">
.order-qv-items-col-product {
  min-inline-size: 220px;
}

.order-qv-items-col-service {
  min-inline-size: 180px;
}
</style>
